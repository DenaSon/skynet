<?php

declare(strict_types=1);

namespace App\Support;

use App\Interfaces\Telegram\Notifications\DispatchOperationalAlert;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteRejected;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteUncertain;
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

/** One privacy-safe diagnostic per failed critical operation. */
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
        'trial_monitoring' => 'پایش سرویس آزمایشی ناموفق',
        'subscription_status' => 'تغییر وضعیت اشتراک ناموفق',
        'ipv4_change' => 'تعویض آی‌پی ناموفق یا نامشخص',
        'node_replacement' => 'جایگزینی نود ناموفق',
        'cloud_purchase' => 'خرید سرور ابری ناموفق یا نامشخص',
        'cloud_operation' => 'عملیات سرور ابری ناموفق یا نامشخص',
        'node_installation' => 'نصب نود ناموفق یا نامشخص',
        'node_operation' => 'عملیات نود ناموفق',
        'host_operation' => 'عملیات هاست ناموفق',
        'dns_operation' => 'تغییر DNS ناموفق',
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
        'provider_read' => 'بررسی وضعیت اشتراک',
        'cloud_write' => 'درخواست آریاسرویس',
        'cloud_result' => 'نتیجه آریاسرویس',
        'continuation' => 'ادامه هماهنگی',
        'node_address' => 'تغییر آدرس نود',
        'host_address' => 'تغییر آدرس هاست',
        'dns_update' => 'تغییر رکورد DNS',
        'dns_create' => 'ساخت رکورد DNS',
        'queue_dispatch' => 'ارسال به صف',
        'key_generation' => 'دریافت کلید نصب',
        'ssh_start' => 'شروع نصب روی سرور',
        'install_result' => 'نتیجه نصب',
        'create' => 'ایجاد',
        'edit' => 'ویرایش',
        'delete' => 'حذف',
        'restart' => 'راه‌اندازی مجدد',
        'reset' => 'بازنشانی ترافیک',
        'batch' => 'عملیات گروهی',
        'remark' => 'تغییر عنوان هاست',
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
        'provider_outcome_uncertain' => 'نتیجه عملیات ارائه‌دهنده نامشخص است',
        'provider_action_failed' => 'عملیات در ارائه‌دهنده ناموفق اعلام شد',
        'coordination_write_gate_disabled' => 'مجوز هماهنگی غیرفعال است',
        'coordination_checkpoint_unavailable' => 'وضعیت هماهنگی در دسترس نیست',
        'cloud_ipv4_or_status_changed' => 'آدرس یا وضعیت سرور تغییر کرده است',
        'node_endpoint_changed' => 'آدرس مدیریتی نود تغییر کرده است',
        'node_address_unverified' => 'آدرس جدید نود تأیید نشد',
        'dns_record_unverified' => 'تغییر رکورد DNS تأیید نشد',
        'install_failed' => 'نصب روی سرور ناموفق اعلام شد',
        'coordination_targets_changed' => 'رکورد یا وابستگی هدف تغییر کرده است',
        'resource_busy' => 'عملیات دیگری روی مقصد در حال اجرا است',
        'cloud_ipv4_unverified' => 'آی‌پی جدید سرور هنوز تأیید نشده است',
        'trial_owner_unverified' => 'مالکیت حساب تأیید نشد',
        'trial_binding_unverified' => 'ارتباط تست با اشتراک تأیید نشد',
        'trial_provider_unverified' => 'مشخصات تست در ارائه‌دهنده تأیید نشد',
    ];

    public const IDS = ['order_id', 'user_id', 'topup_id', 'claim_id', 'trial_id', 'operation_id', 'server_id', 'purchase_id'];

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
    public static function failure(string $event, string $stage, array $ids, Throwable $exception, ?string $targetId = null): void
    {
        if (! isset(self::EVENTS[$event], self::STAGES[$stage]) || self::reported($exception)) {
            return;
        }

        $context = ['stage' => $stage, 'reason_code' => self::reason($exception)];
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            $status = self::providerHttpStatus($cause);
            if ($status !== null) {
                $context['http_status'] = $status;
                break;
            }
        }
        if ($exception instanceof ArianetCloudWriteRejected
            && preg_match('/\AArianet Cloud write was rejected \(HTTP ([45][0-9]{2})\)\.\z/D', $exception->getMessage(), $match) === 1) {
            $context['http_status'] = (int) $match[1];
        }
        if ($event === 'trial_monitoring' && $exception->getMessage() === 'Trial provider request failed.'
            && $exception->getCode() >= 400 && $exception->getCode() <= 599) {
            $context['http_status'] = $exception->getCode();
        }
        foreach (self::IDS as $key) {
            if (isset($ids[$key]) && $ids[$key] > 0) {
                $context[$key] = $ids[$key];
            }
        }

        if (self::validTarget($targetId)) {
            $context['target_id'] = $targetId;
        }

        try {
            if (config('telegram_notifications.operational_alerts_enabled', false) === true) {
                $context['error_id'] = 'ERR-'.strtoupper(bin2hex(random_bytes(8)));
            }
            Log::error('denagate.operation.'.$event, $context);
            self::$reported ??= new WeakMap;
            self::$reported[$exception] = true;
        } catch (Throwable) {
            // Diagnostics must never alter a financial result or provider checkpoint.
            return;
        }

        if (isset($context['error_id'])) {
            DispatchOperationalAlert::enqueue($event, $context);
        }
    }

    /** Return a verified HTTP status from existing provider transport exceptions only. */
    public static function providerHttpStatus(Throwable $exception): ?int
    {
        $status = null;
        if ($exception instanceof RequestException) {
            $status = $exception->response->status();
        } elseif ($exception instanceof RuntimeException && (
            in_array($exception->getMessage(), [
                'Cloudflare request failed or returned an invalid response.',
                'Arianet Cloud rate limit reached.',
            ], true)
            || preg_match('/\AArianet Cloud request failed \(HTTP [45][0-9]{2}\)\.\z/D', $exception->getMessage()) === 1
        )) {
            $status = $exception->getCode();
        }

        return is_int($status) && $status >= 400 && $status <= 599 ? $status : null;
    }

    /** Provider resource identifiers only; never pass confirmation or installation tokens. */
    public static function validTarget(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A(?:[a-f0-9]{32}|[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\z/D', $value) === 1;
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
            if ($cause instanceof ArianetCloudWriteRejected) {
                return 'provider_rejected';
            }
            if ($cause instanceof ArianetCloudWriteUncertain) {
                return $cause->getMessage() === 'Arianet Cloud write outcome is unknown (connection failure).'
                    ? 'provider_connection' : 'provider_outcome_uncertain';
            }
            if ($cause instanceof ConnectionException || $cause->getMessage() === 'Arianet Cloud connection failed.') {
                return 'provider_connection';
            }
            $status = self::providerHttpStatus($cause);
            if ($status !== null) {
                return match (true) {
                    $status === 429 => 'provider_rate_limit',
                    $status >= 500 => 'provider_unavailable',
                    default => 'provider_rejected',
                };
            }
            if ($cause instanceof LockTimeoutException) {
                return 'resource_busy';
            }
            if ($cause instanceof ValidationException && in_array('Node changed since replacement preview.', $cause->errors()['node'] ?? [], true)) {
                return 'node_endpoint_changed';
            }
            if ($cause instanceof ValidationException && in_array('The new IP is already assigned to another Node.', $cause->errors()['node'] ?? [], true)) {
                return 'coordination_targets_changed';
            }
            if ($cause instanceof QueryException) {
                return 'database_failure';
            }
            if ($cause->getMessage() === 'Trial provider request failed.') {
                return match (true) {
                    $cause->getCode() === 429 => 'provider_rate_limit',
                    $cause->getCode() >= 500 => 'provider_unavailable',
                    default => 'provider_rejected',
                };
            }
            $infrastructureReason = match ($cause->getMessage()) {
                'Trial owner verification failed.' => 'trial_owner_unverified',
                'Trial binding verification failed.' => 'trial_binding_unverified',
                'Trial provider verification failed.' => 'trial_provider_unverified',
                'Trial provider connection failed.' => 'provider_connection',
                'Cloud DNS/Node coordination writes are disabled.' => 'coordination_write_gate_disabled',
                'IPv4 coordination is unavailable or already registered.' => 'coordination_checkpoint_unavailable',
                'Cloud IPv4 or operation status changed.' => 'cloud_ipv4_or_status_changed',
                'New IPv4 is not independently verified.' => 'cloud_ipv4_unverified',
                'Selected Node or DNS ownership requires review.', 'Selected Node or DNS targets changed; refresh the preview.', 'A selected DNS record changed after preview.', 'DNS record changed since preview.', 'The hostname has multiple DNS records; manual review required.' => 'coordination_targets_changed',
                'Selected Node management endpoint changed.', 'Selected Node management endpoint changed before update.' => 'node_endpoint_changed',
                'Node address update has not been verified.', 'Node address update identity could not be verified.', 'Node address update changed protected configuration.' => 'node_address_unverified',
                'DNS update has not been verified.', 'DNS update outcome could not be verified.', 'Cloudflare DNS creation could not be verified.' => 'dns_record_unverified',
                'Provider outcome requires GET reconciliation; do not repeat.', 'Remote SSH operation failed or outcome uncertain.' => 'provider_outcome_uncertain',
                'Cloud action reported failure.' => 'provider_action_failed',
                'Node installation reported failure.' => 'install_failed',
                default => null,
            };
            if ($infrastructureReason !== null) {
                return $infrastructureReason;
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
