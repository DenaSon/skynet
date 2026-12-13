<?php

declare(strict_types=1);

namespace App\Support;

use App\Interfaces\Telegram\Notifications\DispatchOperationalAlert;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudActionFailed;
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
        'subscription_revoke' => 'تعویض لینک اشتراک ناموفق یا نامشخص',
        'ipv4_change' => 'تعویض آی‌پی ناموفق یا نامشخص',
        'floating_ip_duplicate' => 'آی‌پی تکراری دریافت شد',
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
        'replacement_install' => 'بررسی پیش از نصب',
        'replacement_preview' => 'بازبینی انتقال',
        'replacement_confirm' => 'بررسی نهایی انتقال',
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
        'guest_configure' => 'تنظیم شبکه لینوکس',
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
        'floating_ip_duplicate' => 'آی‌پی قبلاً در بانک ثبت شده است؛ تخصیص متوقف شد',
        'provider_outcome_uncertain' => 'نتیجه عملیات ارائه‌دهنده نامشخص است',
        'provider_action_failed' => 'عملیات در ارائه‌دهنده ناموفق اعلام شد',
        'provider_resource_unavailable' => 'موجودی آی‌پی شناور دیتاسنتر به پایان رسیده است.',
        'coordination_write_gate_disabled' => 'مجوز هماهنگی غیرفعال است',
        'coordination_checkpoint_unavailable' => 'وضعیت هماهنگی در دسترس نیست',
        'cloud_ipv4_or_status_changed' => 'آدرس یا وضعیت سرور تغییر کرده است',
        'node_endpoint_changed' => 'آدرس مدیریتی نود تغییر کرده است',
        'node_disabled' => 'نود انتخاب‌شده غیرفعال است',
        'node_incomplete' => 'آدرس یا اطلاعات اتصال نود کامل نیست',
        'dns_invalid_name' => 'نام دامنهٔ ثبت‌شده معتبر نیست',
        'node_port' => 'برای جایگزینی، پورت مدیریت نود باید ۲۲۲۲ باشد',
        'node_proxy' => 'پروکسی دامنه مدیریت نود باید خاموش باشد',
        'node_same_ip' => 'آی‌پی جدید با آی‌پی فعلی یکسان است',
        'node_old_ip_shared' => 'آی‌پی فعلی بین چند نود مشترک است',
        'node_new_ip_used' => 'آی‌پی جدید در اختیار نود دیگری است',
        'node_peer_unverified' => 'آدرس مدیریتی نود دیگر قابل تأیید نیست',
        'node_write_disabled' => 'مجوز تغییر آدرس نود غیرفعال است',
        'host_shared' => 'هاست یا دامنه با نود دیگری مشترک است',
        'host_incomplete' => 'اطلاعات اتصال هاست به نود کامل نیست',
        'host_ip_mismatch' => 'آی‌پی هاست با آی‌پی فعلی نود یکسان نیست',
        'host_limit' => 'تعداد دامنه‌ها یا هاست‌های مستقیم بیشتر از ۱۰ است',
        'source_unverified' => 'تعلق همهٔ آی‌پی‌های مبدأ به یک سرور تأیید نشد',
        'dns_ip_mismatch' => 'رکورد دامنه به آی‌پی فعلی نود اشاره نمی‌کند',
        'dns_not_allowed' => 'دامنه در فهرست مجاز کلادفلر نیست',
        'dns_zone_unverified' => 'مالکیت دامنه در کلادفلر قابل تأیید نیست',
        'dns_not_unique' => 'برای این دامنه باید دقیقاً یک رکورد A و هیچ رکورد دیگری وجود داشته باشد',
        'dns_not_editable' => 'رکورد دامنه برای انتقال قابل ویرایش نیست',
        'dns_write_disabled' => 'مجوز تغییر رکوردهای کلادفلر غیرفعال است',
        'dns_not_configured' => 'اتصال به کلادفلر تنظیم نشده است',
        'replacement_expired' => 'زمان پیگیری نصب تمام شده است',
        'node_address_unverified' => 'آدرس جدید نود تأیید نشد',
        'dns_record_unverified' => 'تغییر رکورد DNS تأیید نشد',
        'install_failed' => 'نصب روی سرور ناموفق اعلام شد',
        'cloud_init_timeout' => 'آماده‌سازی اولیه سرور هنوز تکمیل نشده است',
        'cloud_init_failed' => 'آماده‌سازی اولیه سرور با خطا پایان یافته است',
        'apt_lock_timeout' => 'مدیریت بسته‌های سرور مشغول است',
        'dpkg_incomplete' => 'پیکربندی بسته‌های سرور ناقص است',
        'apt_update_failed' => 'دریافت اطلاعات مخازن ناموفق بود',
        'docker_install_failed' => 'نصب یا راه‌اندازی داکر ناموفق بود',
        'node_start_failed' => 'راه‌اندازی نود ناموفق بود',
        'coordination_targets_changed' => 'رکورد یا وابستگی هدف تغییر کرده است',
        'resource_busy' => 'عملیات دیگری روی مقصد در حال اجرا است',
        'cloud_ipv4_unverified' => 'آی‌پی جدید سرور هنوز تأیید نشده است',
        'trial_owner_unverified' => 'مالکیت حساب تأیید نشد',
        'trial_binding_unverified' => 'ارتباط تست با اشتراک تأیید نشد',
        'trial_provider_unverified' => 'مشخصات تست در ارائه‌دهنده تأیید نشد',
    ];

    /** cURL handler codes accepted from the sanitized trial monitoring boundary. */
    public const TRIAL_CONNECTION_ERRORS = [
        6 => 'dns_resolution',
        7 => 'connection_failed',
        28 => 'timeout',
        35 => 'tls_handshake',
        56 => 'receive_failed',
        60 => 'certificate_verification',
    ];

    // Only fixed application-authored diagnostics; never store raw upstream
    // responses, exception payloads, SQL or stack arguments.
    public const INFRASTRUCTURE_DETAILS = [
        'Floating IPv4 support is unavailable or unverified.',
        'Floating IPv4 price cannot be verified.',
        'Floating IPv4 quota cannot be verified.',
        'Floating IPv4 quota is exhausted.',
        'Floating IPv4 price, support or quota cannot be verified.',
        'A smart rotation already requires attention.',
        'Smart rotation confirmation is invalid or consumed.',
        'Smart rotation confirmation expired or consumed.',
        'Smart rotation is not resumable.',
        'Smart rotation is not awaiting review.',
        'Old Floating IPv4 retirement is not eligible.',
        'Another smart rotation is pending.',
        'Only an unconfirmed rotation can be cancelled.',
        'Review the unresolved child operation before closing.',
        'Client acceptance is already consumed.',
        'A Node installation is active for this address.',
        'A Cloud server operation is awaiting review.',
        'A Cloud IPv4 change is awaiting review.',
        'Cloud operations migration is missing.',
        'Cloud address inventory exceeds the bounded switch view.',
        'Cloud address inventory changed during discovery.',
        'Duplicate Cloud address inventory ID.',
        'Provider jobs require an asynchronous database or Redis queue.',
        'This replacement flow supports Nodes using the current fixed management port 2222 only.',
        'The Node management hostname must remain DNS Only on port 2222.',
        'A peer Node management hostname cannot be verified; manual review required.',
        'Cloudflare request failed or returned an invalid response.',
        'Arianet Cloud connection failed.',
        'Arianet Cloud rate limit reached.',
        'Managed DNS record identity is invalid.',
        'Cloudflare zone identity is ambiguous.',
        'Malformed or out-of-zone DNS record.',
        'Invalid Cloud limit catalog.',
        'Duplicate Cloud Floating IP quota.',
        'Cloud Floating IP price cannot be verified.',
        'Dedicated Node SSH key is unavailable.',
        'SSH host identity unavailable.',
        'SSH preflight failed.',
        'Invalid SSH configuration.',
        'Approved Floating IPv4 price changed.',
        'Prepared Floating IPv4 entered the IP bank before cutover.',
        'Approved smart rotation identity changed.',
        'Smart rotation target assignment changed.',
        'Verified purchase has no Floating IPv4 identity.',
        'Purchased address is not an independent unassigned Floating IPv4.',
        'Old Floating IPv4 retirement receipt is unverified.',
        'Smart rotation cutover is not verified.',
        'Smart rotation Node endpoint is not verified.',
        'Verified Node allocation was not recorded in the IP bank.',
        'Approved old Floating IPv4 identity changed.',
        'New Node connection is not verified.',
        'A Node still references the old address.',
        'A Host still references the old address.',
        'An approved DNS target changed after cutover.',
        'Old Floating IPv4 configuration changed.',
        'Smart rotation server identity is unverified.',
        'A competing Floating IPv4 operation is pending.',
        'Smart rotation Node identity changed or is disabled.',
        'Cloudflare writes are disabled.',
        'Approved smart rotation targets or SSH identity changed.',
        'Smart rotation cutover targets changed after approval.',
        'Smart Floating IPv4 rotation is disabled.',
        'Smart rotation operation does not exist.',
        'Smart rotation checkpoint changed.',
        'Smart rotation snapshot is invalid.',
        'A primary IPv4 change is pending.',
        'Fresh regional reachability is not verified.',
        'Replacement Cloud assignment is no longer verified.',
        'Smart rotation polling budget exhausted; inspect saved operation.',
        'Current Node is not uniquely matched to a Cloud server.',
        'Selected rotation address is unverified.',
        'Selected rotation address has no verified Node or Host targets.',
        'A Host already references the replacement address.',
        'Verified ingress allocation was not recorded in the IP bank.',
        'Matched Cloud server is unavailable.',
        'Cloud Node link contradicts the selected address.',
        'Cloud Node link contradicts the shared endpoint.',
        'Selected Floating IPv4 is not ready on the same server.',
        'Floating IPv4 assignment changed.',
        'Floating IPv4 lacks a verified guest configuration.',
        'Floating IPv4 SSH identity or guest configuration is unverified.',
        'Node changed during Floating IPv4 preview.',
        'Old Floating IPv4 is protected or lacks an owned configuration.',
        'Old Floating IPv4 configuration identity changed.',
        'Old Floating IPv4 configuration is unverified.',
        'Floating IPv4 guest operations are disabled or invalid.',
        'Smart rotation requires an unassigned Floating IPv4.',
        'Cloud server list is unverified.',
        'A previous Floating IP operation requires review.',
        'Smart rotation assignment changed.',
        'Floating IP quote or assignment changed.',
        'Floating IP confirmation expired or consumed.',
        'Floating IPv4 activation is disabled.',
        'A previous Floating IPv4 activation requires review.',
        'Floating IPv4 activation confirmation expired or consumed.',
        'Old Node address is not the primary IPv4.',
        'Old Floating IPv4 assignment changed.',
        'Old Floating IPv4 has a pending operation.',
        'Node endpoint changed or is disabled.',
        'Floating IPv4 guest address or SSH identity is unverified.',
        'Smart rotation approval is unavailable.',
        'Floating IPv4 guest operations are disabled.',
        'Old Floating IPv4 is protected.',
        'Floating IPv4 guest confirmation expired or consumed.',
        'Floating IPv4 is not assigned.',
        'Assigned server or primary IPv4 is unverified.',
        'Floating IPv4 guest assignment changed.',
        'Floating IP action identity is unverified.',
        'Floating IP assignment or delete protection prevents this operation.',
        'Floating IP target server is not eligible.',
        'Floating IP action history is unverified.',
        'Floating IP has an active or unverified action.',
        'Floating IPv4 identity is unverified.',
        'Smart rotation child approval is invalid.',
        'Floating IPv4 already belongs to the IP bank.',
        'Floating IP operations are disabled.',
        'Floating IP operation does not exist.',
        'Floating IP confirmation is invalid or consumed.',
        'Floating IP journal snapshot is invalid.',
        'Node management DNS is not DNS Only.',
        'Shared Node management endpoint is unverified or disabled.',
        'The current Node IP is also assigned to another Node; manual review required.',
        'The replacement IP is already assigned to another Node; choose an unused public IP.',
        'Shared Node management addresses are ambiguous.',
        'Shared ingress Host membership is unverified.',
        'A Host with empty Node membership has incomplete association evidence; manual review required.',
        'A Host with empty Node membership does not match the current server IP; manual review required.',
        'A Host with empty Node membership does not resolve to the current server IP; manual review required.',
        'A Host is shared with another Node. Resolve shared Host membership before replacement.',
        'A direct-IP Host does not match the current Node IP; manual review required.',
        'The Node has too many Host addresses for a bounded replacement.',
        'A hostname being transferred is also used as another Node management address; manual review required.',
        'A Node/Host hostname is also used by another or unassigned Host; manual review required.',
        'Another Host uses the current server IP outside this Node; manual review required.',
        'A Node/Host DNS record does not point to the current server IP.',
        'Shared Node endpoint is not verified.',
        'Replacement inventory changed after confirmation; review it again.',
        'Required provider write gates are disabled.',
        'Enable the existing Node before replacing its server.',
        'The new server IP is the same as the current server IP.',
        'Cloudflare is not configured.',
        'Cloudflare zone identity is ambiguous.',
        'Invalid Node or Host hostname.',
        'Installation status expired.',
        'Host Node membership is unavailable; replacement stopped.',
        'Incomplete Host inbound identity.',
        'Malformed Host identity.',
        'Invalid peer Host address.',
        'Invalid Node management endpoint in replacement inventory.',
        'Node replacement snapshot is incomplete.',
        'Managed DNS scope or IPv4 is unverified.',
        'Managed DNS zone cannot be verified.',
        'An unrelated managed DNS record references this IPv4.',
        'A managed DNS record still refers to the server.',
        'Cloudflare DNS writes are disabled.',
        'DNS record changed since preview.',
        'DNS update outcome could not be verified.',
        'A Node or Host hostname is outside the Cloudflare allowlist.',
        'Hostname must have exactly one A record and no competing DNS records.',
        'Node/Host A record is not eligible for managed replacement.',
        'A smart Floating IPv4 rotation requires attention.',
        'Arianet Cloud API token is not configured.',
        'Remote SSH operation failed or outcome uncertain.',
        'Cloud action reported failure.',
        ...ArianetCloudActionFailed::DIAGNOSTICS,
    ];

    // Historical log display only; no new rotation events are emitted.
    public const ROTATION_CHECKPOINTS = ['queued', 'purchasing', 'purchased', 'assigning', 'assigned', 'configuring', 'ready', 'activating',
        'retire_ready', 'retiring_guest', 'guest_retired', 'retiring_assignment', 'assignment_retired', 'retiring_resource'];

    public const IDS = ['order_id', 'user_id', 'topup_id', 'claim_id', 'trial_id', 'operation_id', 'server_id', 'purchase_id', 'child_id'];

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
    public static function failure(string $event, string $stage, array $ids, Throwable $exception, ?string $targetId = null): ?string
    {
        if (! isset(self::EVENTS[$event], self::STAGES[$stage]) || self::reported($exception)) {
            return null;
        }

        $context = ['stage' => $stage, 'reason_code' => self::reason($exception)];
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            $status = self::diagnosticHttpStatus($cause);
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
        if ($event === 'trial_monitoring' && $exception->getMessage() === 'Trial provider connection failed.') {
            $code = $exception->getCode();
            $context['transport_error'] = self::TRIAL_CONNECTION_ERRORS[$code] ?? 'unknown';
            if (isset(self::TRIAL_CONNECTION_ERRORS[$code])) {
                $context['curl_errno'] = $code;
            }
        }
        foreach (self::IDS as $key) {
            if (isset($ids[$key]) && $ids[$key] > 0) {
                $context[$key] = $ids[$key];
            }
        }

        if (in_array($event, ['node_replacement', 'cloud_purchase', 'cloud_operation', 'node_installation', 'node_operation', 'host_operation', 'dns_operation'], true)) {
            $context += self::infrastructureDetails($exception);
        }
        if (self::validTarget($targetId)) {
            $context['target_id'] = $targetId;
        }

        try {
            $alerts = config('telegram_notifications.operational_alerts_enabled', false) === true;
            if ($alerts || $event === 'node_replacement') {
                $context['error_id'] = 'ERR-'.strtoupper(bin2hex(random_bytes(8)));
            }
            Log::error('denagate.operation.'.$event, $context);
            self::$reported ??= new WeakMap;
            self::$reported[$exception] = true;
        } catch (Throwable) {
            // Diagnostics must never alter a financial result or provider checkpoint.
            return null;
        }

        if ($alerts) {
            DispatchOperationalAlert::enqueue($event, $context);
        }

        return $context['error_id'] ?? null;
    }

    /** Safe diagnostic evidence for an existing private operation receipt.
     *
     * @return array<string,int|string>
     */
    public static function infrastructureFailureDetails(Throwable $exception): array
    {
        $details = ['reason_code' => self::reason($exception)] + self::infrastructureDetails($exception);
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            $status = self::diagnosticHttpStatus($cause);
            if ($status === null && $cause instanceof ArianetCloudWriteRejected
                && preg_match('/\AArianet Cloud write was rejected \(HTTP ([45][0-9]{2})\)\.\z/D', $cause->getMessage(), $match) === 1) {
                $status = (int) $match[1];
            }
            if ($status !== null) {
                $details['http_status'] = $status;
                break;
            }
        }

        return $details;
    }

    /** @return array<string,string> */
    public static function infrastructureDetails(Throwable $exception): array
    {
        $details = [];
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            $class = $cause::class;
            $file = str_replace('\\', '/', $cause->getFile());
            $prefix = str_replace('\\', '/', base_path()).'/';
            if (str_starts_with($file, $prefix)) {
                $file = substr($file, strlen($prefix));
            }
            if (self::validExceptionClass($class)) {
                $details['exception_type'] = $class;
            }
            if (self::validExceptionLocation($file.':'.$cause->getLine())) {
                $details['exception_location'] = $file.':'.$cause->getLine();
            }
            if ($cause instanceof ArianetCloudWriteRejected && $cause->providerCode === 'resource_unavailable') {
                $details['diagnostic'] = ArianetCloudActionFailed::DIAGNOSTICS['resource_unavailable'];
                break;
            }
            if (in_array($cause->getMessage(), self::INFRASTRUCTURE_DETAILS, true)) {
                $details['diagnostic'] = $cause->getMessage();
                break;
            }
        }

        return $details;
    }

    public static function validExceptionClass(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 180
            && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/D', $value) === 1;
    }

    public static function validExceptionLocation(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= 240
            && preg_match('~\\A(?:app|vendor|tests)/[A-Za-z0-9_/-]+\\.php:[1-9][0-9]{0,6}\\z~D', $value) === 1;
    }

    /** Unknown write status is diagnostic evidence, never a read retry signal. */
    private static function diagnosticHttpStatus(Throwable $exception): ?int
    {
        if ($exception instanceof ArianetCloudWriteUncertain) {
            $status = $exception->getCode();

            return $status >= 400 && $status <= 599 ? $status : null;
        }

        return self::providerHttpStatus($exception);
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
            if ($cause instanceof ArianetCloudActionFailed) {
                return $cause->providerCode === 'resource_unavailable' ? 'provider_resource_unavailable' : 'provider_action_failed';
            }
            if ($cause instanceof ArianetCloudWriteRejected) {
                return $cause->providerCode === 'resource_unavailable' ? 'provider_resource_unavailable' : 'provider_rejected';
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
                'Enable the existing Node before replacing its server.', 'Disabled Node cannot be replaced.' => 'node_disabled',
                'Replacement source ownership is unverified.', 'Cloud Node link contradicts the selected address.' => 'source_unverified',
                'Floating IP has an active or unverified action.', 'Floating IP action history is unverified.' => 'resource_busy',
                'Invalid Node or Host hostname.' => 'dns_invalid_name',
                'Invalid Node management endpoint in replacement inventory.', 'Node replacement snapshot is incomplete.' => 'node_incomplete',
                'Invalid peer Host address.' => 'host_incomplete',
                'This replacement flow supports Nodes using the current fixed management port 2222 only.' => 'node_port',
                'The Node management hostname must remain DNS Only on port 2222.' => 'node_proxy',
                'The new server IP is the same as the current server IP.' => 'node_same_ip',
                'The current Node IP is also assigned to another Node; manual review required.' => 'node_old_ip_shared',
                'The replacement IP is already assigned to another Node; choose an unused public IP.' => 'node_new_ip_used',
                'A peer Node management hostname cannot be verified; manual review required.' => 'node_peer_unverified',
                'Required provider write gates are disabled.' => 'node_write_disabled',
                'Cloudflare DNS writes are disabled.' => 'dns_write_disabled',
                'Cloudflare is not configured.' => 'dns_not_configured',
                'A Node or Host hostname is outside the Cloudflare allowlist.' => 'dns_not_allowed',
                'Cloudflare zone identity is ambiguous.' => 'dns_zone_unverified',
                'Hostname must have exactly one A record and no competing DNS records.' => 'dns_not_unique',
                'Node/Host A record is not eligible for managed replacement.' => 'dns_not_editable',
                'A Node/Host DNS record does not point to the current server IP.',
                'A Host with empty Node membership does not resolve to the current server IP; manual review required.' => 'dns_ip_mismatch',
                'A Host with empty Node membership does not match the current server IP; manual review required.',
                'A direct-IP Host does not match the current Node IP; manual review required.' => 'host_ip_mismatch',
                'A Host with empty Node membership has incomplete association evidence; manual review required.',
                'Host Node membership is unavailable; replacement stopped.', 'Incomplete Host inbound identity.', 'Malformed Host identity.' => 'host_incomplete',
                'A Host is shared with another Node. Resolve shared Host membership before replacement.',
                'Another Host uses the current server IP outside this Node; manual review required.',
                'A hostname being transferred is also used as another Node management address; manual review required.',
                'A Node/Host hostname is also used by another or unassigned Host; manual review required.' => 'host_shared',
                'The Node has too many Host addresses for a bounded replacement.' => 'host_limit',
                'Replacement inventory changed after confirmation; review it again.' => 'coordination_targets_changed',
                'Installation status expired.' => 'replacement_expired',
                'A Node installation is active for this address.', 'A Cloud server operation is awaiting review.' => 'resource_busy',
                'Trial owner verification failed.' => 'trial_owner_unverified',
                'Trial binding verification failed.' => 'trial_binding_unverified',
                'Trial provider verification failed.' => 'trial_provider_unverified',
                'Trial provider connection failed.' => 'provider_connection',
                'Remnawave revoke outcome is uncertain; reconciliation required.' => 'provider_outcome_uncertain',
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
                'Node installation failed: cloud_init_timeout' => 'cloud_init_timeout',
                'Node installation failed: cloud_init_failed' => 'cloud_init_failed',
                'Node installation failed: apt_lock_timeout' => 'apt_lock_timeout',
                'Node installation failed: dpkg_incomplete' => 'dpkg_incomplete',
                'Node installation failed: apt_update_failed' => 'apt_update_failed',
                'Node installation failed: docker_install_failed' => 'docker_install_failed',
                'Node installation failed: node_start_failed' => 'node_start_failed',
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
