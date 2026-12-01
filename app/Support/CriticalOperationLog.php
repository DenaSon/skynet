<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;
use WeakMap;

/** One privacy-safe diagnostic per failed financial or service operation. */
final class CriticalOperationLog
{
    public const EVENTS = [
        'wallet_purchase' => 'خرید با کیف پول ناموفق',
        'bank_purchase' => 'تأیید پرداخت خرید ناموفق',
        'wallet_topup' => 'شارژ کیف پول ناموفق',
        'admin_credit' => 'افزایش اعتبار ناموفق',
        'wallet_reversal' => 'اصلاح اعتبار ناموفق',
        'bank_reversal' => 'اصلاح رسید بانکی ناموفق',
        'activation' => 'فعال‌سازی اشتراک ناموفق',
        'renewal' => 'تمدید اشتراک ناموفق',
        'recovery' => 'بازیابی اشتراک ناموفق',
        'trial_activation' => 'فعال‌سازی سرویس آزمایشی ناموفق',
        'trial_end' => 'ثبت پایان سرویس آزمایشی ناموفق',
        'subscription_status' => 'تغییر وضعیت اشتراک ناموفق',
    ];

    public const STAGES = [
        'settlement' => 'تسویه',
        'credit' => 'افزایش اعتبار',
        'reversal' => 'اصلاح تراکنش',
        'preflight' => 'آماده‌سازی',
        'provider_create' => 'ساخت اشتراک',
        'provider_update' => 'به‌روزرسانی اشتراک',
        'local_completion' => 'ثبت نتیجه',
        'reconcile' => 'بررسی نتیجه',
        'recovery' => 'بازیابی سرویس',
        'enable' => 'فعال‌سازی',
        'disable' => 'غیرفعال‌سازی',
        'terminal_update' => 'ثبت پایان سرویس',
    ];

    public const REASONS = [
        'database_failure' => 'خطای پایگاه داده',
        'provider_connection' => 'اختلال ارتباط با ارائه‌دهنده',
        'provider_rejected' => 'درخواست ارائه‌دهنده رد شد',
        'provider_unavailable' => 'ارائه‌دهنده در دسترس نیست',
        'provider_rate_limit' => 'محدودیت درخواست ارائه‌دهنده',
        'plan_not_ready' => 'آمادگی پلن تأیید نشد',
        'integrity_failure' => 'مغایرت نیازمند بررسی',
        'unexpected_failure' => 'خطای غیرمنتظره',
    ];

    public const IDS = ['order_id', 'user_id', 'topup_id', 'claim_id', 'trial_id'];

    /** @var WeakMap<Throwable, true>|null */
    private static ?WeakMap $reported = null;

    private static int $financialDepth = 0;

    /**
     * Keep the original result, transaction retries and exception type.
     * Nested credit/review calls report only at the outermost boundary.
     *
     * @template T
     *
     * @param  array<string,int>  $ids
     * @param  callable(): T  $operation
     * @return T
     */
    public static function financial(string $event, string $stage, array $ids, callable $operation): mixed
    {
        self::$financialDepth++;
        try {
            return $operation();
        } catch (Throwable $exception) {
            if (self::$financialDepth === 1 && ! self::bankCollision($event, $exception)
                && (! self::expected($exception) || self::integrityFailure($exception))) {
                self::failure($event, $stage, $ids, $exception);
            }

            throw $exception;
        } finally {
            self::$financialDepth--;
        }
    }

    public static function expected(Throwable $exception): bool
    {
        return $exception instanceof AuthorizationException
            || $exception instanceof ValidationException
            || $exception instanceof LockTimeoutException
            || self::expectedFulfillmentNoop($exception);
    }

    /** A concurrent duplicate bank reference is a routine, rejected operation. */
    private static function bankCollision(string $event, Throwable $exception): bool
    {
        if (! $exception instanceof UniqueConstraintViolationException
            || ! in_array($event, ['bank_purchase', 'wallet_topup', 'admin_credit'], true)) {
            return false;
        }

        // Inspect only the fixed table name; SQL and bindings are never logged.
        $table = $event === 'admin_credit'
            ? 'billing_bank_reference_claims|billing_verified_receipts|billing_topups'
            : 'billing_bank_reference_claims|billing_verified_receipts';

        return preg_match('/\Ainsert\s+into\s+[\x60"]?(?:'.$table.')[\x60"]?\s/i', $exception->getSql()) === 1;
    }

    private static function expectedFulfillmentNoop(Throwable $exception): bool
    {
        if (! $exception instanceof RuntimeException) {
            return false;
        }

        if (in_array($exception->getMessage(), [
            'Order is unpaid, already claimed, or lacks its immutable fulfillment intent.',
            'Renewal already claimed, unpaid or unlinked.',
        ], true)) {
            return true;
        }

        $cause = $exception->getPrevious();

        return ($exception->getMessage() === 'Provider read temporarily unavailable; no renewal write attempted.'
                && $cause instanceof ConnectionException)
            || ($exception->getMessage() === 'Provider preflight failed; no renewal write attempted.'
                && $cause instanceof RequestException
                && ($cause->response->serverError() || $cause->response->status() === 429));
    }

    public static function reported(Throwable $exception): bool
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if (isset(self::$reported[$cause])) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string,int> $ids */
    public static function failure(string $event, string $stage, array $ids, Throwable $exception): void
    {
        if (! isset(self::EVENTS[$event], self::STAGES[$stage]) || self::reported($exception)) {
            return;
        }

        $context = ['stage' => $stage, 'reason_code' => self::reason($exception)];
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RequestException) {
                $status = $cause->response->status();
                if ($status >= 400 && $status <= 599) {
                    $context['http_status'] = $status;
                }
                break;
            }
        }
        foreach (self::IDS as $key) {
            if (isset($ids[$key]) && $ids[$key] > 0) {
                $context[$key] = $ids[$key];
            }
        }

        try {
            Log::error('denagate.operation.'.$event, $context);
            self::$reported ??= new WeakMap;
            self::$reported[$exception] = true;
        } catch (Throwable) {
            // Diagnostics must never alter a financial result or provider checkpoint.
        }
    }

    private static function integrityFailure(Throwable $exception): bool
    {
        return $exception instanceof ValidationException
            && (in_array('Paid order requires reconciliation.', $exception->errors()['order'] ?? [], true)
                || in_array('Order debit already exists; reconcile the settlement.', $exception->errors()['payment'] ?? [], true));
    }

    private static function reason(Throwable $exception): string
    {
        if (self::integrityFailure($exception)) {
            return 'integrity_failure';
        }
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ValidationException && in_array('Managed plan or Squad changed; payment requires review.', $cause->errors()['plan'] ?? [], true)) {
                return 'plan_not_ready';
            }
            if ($cause instanceof ConnectionException) {
                return 'provider_connection';
            }
            if ($cause instanceof RequestException) {
                return match (true) {
                    $cause->response->status() === 429 => 'provider_rate_limit',
                    $cause->response->serverError() => 'provider_unavailable',
                    default => 'provider_rejected',
                };
            }
            if ($cause instanceof QueryException) {
                return 'database_failure';
            }
            if (in_array($cause->getMessage(), [
                'Managed-plan snapshot or verified Squad binding is not ready; operator review required.',
                'Paid-order provisioning is disabled.',
                'Renewal fulfillment is disabled.',
            ], true)) {
                return 'plan_not_ready';
            }
            if (in_array($cause->getMessage(), [
                'Wallet settlement integrity check failed.',
                'Bank settlement integrity check failed.',
                'Trial linkage requires review.',
                'Provider identity check needs operator review.',
                'Order is unpaid, already claimed, or lacks its immutable fulfillment intent.',
                'Renewal already claimed, unpaid or unlinked.',
                'Order has no unique verified settlement.',
                'Original service or immutable renewal terms changed.',
                'Remote renewal target differs; manual inspection required.',
            ], true)) {
                return 'integrity_failure';
            }
        }

        return 'unexpected_failure';
    }
}
