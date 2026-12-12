<?php

declare(strict_types=1);

namespace App\Interfaces\Web\Live;

use App\Interfaces\Telegram\Support\SubscriptionQrPng;
use App\Modules\Billing\Application\ViewWallet;
use App\Modules\Billing\Application\WalletSnapshot;
use App\Modules\Identity\Application\ResolveSalesBuyer;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Provisioning\Application\GetMySubscription;
use App\Modules\Provisioning\Application\GetSubscriptionLink;
use App\Modules\Provisioning\Application\GetSubscriptionUsage;
use App\Modules\Provisioning\Application\ListMyServices;
use App\Modules\Provisioning\Application\ManageResellerSubscriptionRevoke;
use App\Modules\Provisioning\Application\ManageResellerSubscriptionStatus;
use App\Modules\Provisioning\Application\ReadResellerServiceHealth;
use App\Modules\Provisioning\Application\SubscriptionCursorPage;
use App\Modules\Provisioning\Jobs\ChangeResellerSubscriptionStatusJob;
use App\Modules\Provisioning\Jobs\RevokeResellerSubscriptionJob;
use App\Modules\Sales\Application\CalculatePlanQuote;
use App\Modules\Sales\Application\CreatePendingRenewalOrder;
use App\Modules\Sales\Application\ListQuotedPresets;
use App\Modules\Sales\Application\ListResellerBuilders;
use App\Modules\Sales\Application\ManageResellerServiceLabels;
use App\Modules\Sales\Application\OrderDetails;
use App\Modules\Sales\Application\OrderReader;
use App\Modules\Sales\Application\PlanPriceQuote;
use App\Modules\Sales\Application\PlanSummary;
use App\Modules\Sales\Application\PrepareRenewalDraft;
use App\Modules\Sales\Application\QuotedPreset;
use App\Modules\Sales\Application\QuoteSimilarResellerService;
use App\Modules\Sales\Application\ReadResellerSalesReport;
use App\Modules\Sales\Application\RegisterPendingResellerOrder;
use App\Modules\Sales\Application\SettleWalletOrder;
use App\Support\SubscriptionRenewalReminder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/** Reseller-only read presenter; existing Application Actions remain authoritative. */
#[Layout('live.layout')]
final class Dashboard extends Component
{
    public string $section = 'overview';

    public int $reportDays = 30;

    public ?int $serviceCursor = null;

    public string $serviceSearchInput = '';

    #[Locked]
    public string $serviceSearchTerm = '';

    public ?string $serviceSearchError = null;

    /** @var array{cursor:?int,term:string,orderIds:list<int>,count:int,unknown:int,remaining:array<int,string>,statuses:array<int,string>,checkedAt:string}|null */
    #[Locked]
    public ?array $serviceExpiry = null;

    public ?string $serviceExpiryError = null;

    #[Locked]
    public ?int $selectedServiceOrderId = null;

    /** @var array{status:string,expireAt:string,usedBytes:int,limitBytes:int}|null */
    #[Locked]
    public ?array $serviceLiveUsage = null;

    #[Locked]
    public ?string $serviceUsageCheckedAt = null;

    public ?string $serviceDetailError = null;

    public ?string $serviceUsageError = null;

    #[Locked]
    public ?string $serviceReminderText = null;

    #[Locked]
    public ?string $serviceStatusConfirmToken = null;

    #[Locked]
    public ?string $serviceStatusConfirmMode = null;

    public ?string $serviceStatusError = null;

    public ?string $serviceStatusNotice = null;

    /** Connection URL and QR are credentials, never in the list or automatic render. */
    #[Locked]
    public ?string $serviceSubscriptionUrl = null;

    #[Locked]
    public ?string $serviceQrDataUri = null;

    public ?string $serviceConnectionError = null;

    #[Locked]
    public ?string $serviceRevokeConfirmToken = null;

    #[Locked]
    public ?string $serviceRevokeReceipt = null;

    #[Locked]
    public ?int $serviceRevokeDeadline = null;

    public ?string $serviceRevokeNotice = null;

    public ?string $serviceRevokeError = null;

    #[Locked]
    public bool $editingServiceLabel = false;

    public string $serviceLabelInput = '';

    public ?string $serviceLabelError = null;

    public ?string $serviceLabelNotice = null;

    /** Non-payable owner-verified preview; the browser may not edit pricing. */
    #[Locked]
    public ?array $renewalPreview = null;

    #[Locked]
    public ?string $renewalConfirmToken = null;

    #[Locked]
    public ?int $renewalConfirmAmountRials = null;

    #[Locked]
    public ?int $renewalConfirmBalanceRials = null;

    public ?string $renewalError = null;

    public ?int $selectedPlanId = null;

    public string $daysInput = '';

    public string $gbInput = '';

    #[Locked]
    public string $builderStep = 'none';

    public ?string $builderError = null;

    public bool $quoteRequested = false;

    public bool $planUnavailable = false;

    public string $customerUsername = '';

    public ?string $orderError = null;

    #[Locked]
    public ?string $confirmedQuoteHash = null;

    #[Locked]
    public ?string $orderIntentKey = null;

    #[Locked]
    public ?int $createdOrderId = null;

    #[Locked]
    public ?int $recentOrdersCursor = null;

    /** @var list<int|null> */
    #[Locked]
    public array $recentOrdersHistory = [];

    #[Locked]
    public ?string $walletConfirmToken = null;

    #[Locked]
    public ?int $walletConfirmAmountRials = null;

    #[Locked]
    public ?int $walletConfirmBalanceRials = null;

    public ?string $walletError = null;

    #[Locked]
    public ?int $walletShortfallRials = null;

    #[Locked]
    public ?int $renewalShortfallRials = null;

    private const SECTIONS = ['overview', 'services', 'credit', 'reports', 'shop'];

    public function showSection(string $section): void
    {
        if (in_array($section, self::SECTIONS, true)) {
            $buyerId = $this->resellerId();

            if ($this->section !== $section) {
                $this->resetPlanSelection($buyerId);
                $this->resetRecentOrdersPagination();
            }
            $this->section = $section;
            $this->serviceCursor = null;
            $this->serviceExpiry = null;
            $this->serviceExpiryError = null;
            $this->resetServiceDetail($buyerId);
        }
    }

    public function selectReportDays(int $days): void
    {
        if (in_array($days, [0, 7, 30], true)) {
            $this->reportDays = $days;
        }
    }

    public function searchServices(): void
    {
        $buyerId = $this->resellerId();
        $this->serviceSearchError = null;
        $term = trim($this->serviceSearchInput);

        try {
            if ($term !== '') {
                app(ManageResellerServiceLabels::class)->search($buyerId, $term, 6);
            }
        } catch (ValidationException) {
            $this->serviceSearchError = 'نام مشتری را در یک خط و حداکثر ۶۰ نویسه وارد کنید.';

            return;
        }

        $this->resetServiceDetail($buyerId);
        $this->serviceSearchTerm = $term;
        $this->serviceSearchInput = $term;
        $this->serviceCursor = null;
        $this->serviceExpiry = null;
        $this->serviceExpiryError = null;
        $this->section = 'services';
    }

    public function clearServiceSearch(): void
    {
        $this->serviceSearchInput = '';
        $this->searchServices();
    }

    /** Same owner-scoped page for rendering and detail selection; no Provider GET. */
    private function servicePage(int $buyerId): SubscriptionCursorPage
    {
        $viewer = SubscriptionViewer::web();
        $cursor = $this->serviceCursor;
        if ($cursor !== null && ($cursor < 1 || $cursor > 999_999_999_999_999)) {
            $cursor = null;
        }
        if ($this->serviceSearchTerm === '') {
            return app(ListMyServices::class)->handle($viewer, 6, $cursor);
        }

        $result = app(ManageResellerServiceLabels::class)->search($buyerId, $this->serviceSearchTerm, 6, $cursor);
        $items = [];
        foreach ($result['items'] as $item) {
            $items[] = app(GetMySubscription::class)->handle($viewer, $item['orderId'])->summary;
        }

        return new SubscriptionCursorPage($items, $result['nextBeforeOrderId']);
    }

    public function nextServices(int $cursor): void
    {
        $buyerId = $this->resellerId();
        if ($cursor > 0 && $cursor <= 999_999_999_999_999) {
            $this->resetServiceDetail($buyerId);
            $this->serviceExpiry = null;
            $this->serviceExpiryError = null;
            $this->serviceCursor = $cursor;
        }
    }

    public function firstServices(): void
    {
        $buyerId = $this->resellerId();
        $this->resetServiceDetail($buyerId);
        $this->serviceCursor = null;
        $this->serviceExpiry = null;
        $this->serviceExpiryError = null;
    }

    /** Explicit, page-bounded provider GET; never run during ordinary Livewire rendering. */
    public function checkServiceExpiries(): void
    {
        $buyerId = $this->resellerId();
        $this->serviceExpiry = null;
        $this->serviceExpiryError = null;
        if ($this->section !== 'services' || $this->selectedServiceOrderId !== null) {
            return;
        }

        try {
            $page = $this->servicePage($buyerId);
            $result = app(ReadResellerServiceHealth::class)->handle(
                SubscriptionViewer::web(), $this->serviceCursor, $page,
            );
            $remaining = [];
            $statuses = [];
            foreach ($result['rows'] as $row) {
                $statuses[$row['orderId']] = $row['status'].($row['action'] === '' ? '' : ' · '.$row['action']);
                if ($row['remainingSeconds'] !== null) {
                    $remaining[$row['orderId']] = self::expiryRemainingLabel($row['remainingSeconds']);
                }
            }
            $this->serviceExpiry = [
                'cursor' => $this->serviceCursor,
                'term' => $this->serviceSearchTerm,
                'orderIds' => array_map(static fn ($service): int => $service->orderId, $page->items),
                'count' => $result['expiringSoon'],
                'unknown' => $result['unknown'],
                'remaining' => $remaining,
                'statuses' => $statuses,
                'checkedAt' => now()->toIso8601String(),
            ];
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->serviceExpiryError = 'بررسی انقضا فعلاً امکان‌پذیر نیست.';
        }
    }

    private static function expiryRemainingLabel(int $seconds): string
    {
        if ($seconds < 60) {
            return 'کمتر از ۱ دقیقه';
        }

        $roundedMinutes = intdiv($seconds + 59, 60);
        $days = intdiv($roundedMinutes, 1440);
        $hours = intdiv($roundedMinutes % 1440, 60);
        $minutes = $roundedMinutes % 60;
        if ($days > 0) {
            return $days.' روز'.($hours > 0 ? ' و '.$hours.' ساعت' : '');
        }
        if ($hours > 0) {
            return $hours.' ساعت'.($minutes > 0 ? ' و '.$minutes.' دقیقه' : '');
        }

        return $minutes.' دقیقه';
    }

    /** Only a subscription visible on the current owned service page may be selected. */
    public function openService(int $orderId): void
    {
        $buyerId = $this->resellerId();
        $this->resetServiceDetail($buyerId);
        if ($this->section !== 'services' || $orderId < 1) {
            $this->serviceDetailError = 'این سرویس در دسترس نیست.';

            return;
        }

        $page = $this->servicePage($buyerId);
        $visible = false;
        foreach ($page->items as $service) {
            if ($service->orderId === $orderId) {
                $visible = true;
                break;
            }
        }

        if (! $visible) {
            $this->serviceDetailError = 'این سرویس در دسترس نیست.';

            return;
        }

        // The current page is already owner-scoped; the detail render performs
        // the authoritative owner check before exposing any service information.
        $this->selectedServiceOrderId = $orderId;
    }

    public function backToServices(): void
    {
        $buyerId = $this->resellerId();
        $this->resetServiceDetail($buyerId);
    }

    /** One owner-verified Provider GET per explicit request; no background polling. */
    public function refreshServiceUsage(): void
    {
        $buyerId = $this->resellerId();
        $this->serviceLiveUsage = null;
        $this->serviceReminderText = null;
        $this->serviceUsageCheckedAt = null;
        $this->serviceUsageError = null;
        $this->forgetServiceStatusConfirmation($buyerId);

        if ($this->section !== 'services' || $this->selectedServiceOrderId === null) {
            $this->serviceUsageError = 'ابتدا سرویس خود را انتخاب کنید.';

            return;
        }

        $viewer = SubscriptionViewer::web();
        $detail = app(GetMySubscription::class)->handle($viewer, $this->selectedServiceOrderId);
        if (! $detail->canRequestLink) {
            $this->serviceUsageError = 'دریافت وضعیت فعلی این سرویس امکان‌پذیر نیست.';

            return;
        }

        try {
            $usage = app(GetSubscriptionUsage::class)->handle($viewer, $this->selectedServiceOrderId);
            $expired = (new \DateTimeImmutable($usage->expireAt))->getTimestamp() <= time();
            $exhausted = $usage->limitBytes > 0 && $usage->usedBytes >= $usage->limitBytes;
            $status = match (true) {
                $expired, $usage->status === 'EXPIRED' => 'expired',
                $usage->status === 'DISABLED' => 'disabled',
                $exhausted => 'exhausted',
                $usage->status === 'LIMITED' => 'limited',
                $usage->status === 'ACTIVE' => 'active',
                default => 'unknown',
            };
            $this->serviceLiveUsage = [
                'status' => $status,
                'expireAt' => $usage->expireAt,
                'usedBytes' => $usage->usedBytes,
                'limitBytes' => $usage->limitBytes,
            ];
            $this->serviceUsageCheckedAt = now()->toIso8601String();
            $this->serviceReminderText = SubscriptionRenewalReminder::text(
                app(ManageResellerServiceLabels::class)->get($this->resellerId(), $this->selectedServiceOrderId), $usage,
            );
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Provider exceptions are not rendered or serialized to the browser.
            self::logSafeFailure('service_usage', $exception);
            $this->serviceUsageError = 'اطلاعات به‌روز سرویس در دسترس نیست. لطفاً دوباره بررسی کنید.';
        }
    }

    /** Prepare a fresh owner-scoped, three-minute, one-use confirmation. */
    public function prepareServiceStatus(string $mode): void
    {
        $buyerId = $this->resellerId();
        $this->forgetServiceStatusConfirmation($buyerId);
        $this->serviceStatusNotice = null;
        $this->serviceStatusError = null;

        if ($this->section !== 'services' || $this->selectedServiceOrderId === null
            || ! in_array($mode, ['enable', 'disable'], true)) {
            $this->serviceStatusError = 'ابتدا سرویس و وضعیت فعلی آن را بررسی کنید.';

            return;
        }

        try {
            app(ManageResellerSubscriptionStatus::class)->authorizeChange(
                $buyerId, $this->selectedServiceOrderId, $mode,
            );
            $token = bin2hex(random_bytes(16));
            Cache::put(self::serviceStatusKey($buyerId, $this->selectedServiceOrderId, $token), [
                'mode' => $mode,
            ], now()->addMinutes(3));
            $this->serviceStatusConfirmToken = $token;
            $this->serviceStatusConfirmMode = $mode;
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->serviceStatusError = 'تغییر وضعیت این سرویس امکان‌پذیر نیست. وضعیت را دوباره بررسی کنید.';
        }
    }

    /** Queue exactly one attempt, never call the Provider inside a Livewire request. */
    public function confirmServiceStatus(): void
    {
        $buyerId = $this->resellerId();
        $orderId = $this->selectedServiceOrderId;
        $token = $this->serviceStatusConfirmToken;
        $mode = $this->serviceStatusConfirmMode;
        $this->serviceStatusError = null;
        $this->serviceStatusNotice = null;
        $this->serviceStatusConfirmToken = null;
        $this->serviceStatusConfirmMode = null;

        if ($this->section !== 'services' || $orderId === null || $token === null
            || ! in_array($mode, ['enable', 'disable'], true)
            || ! app(ManageResellerSubscriptionStatus::class)->enabled()) {
            $this->serviceStatusError = 'درخواست منقضی شده است. دوباره وضعیت سرویس را بررسی کنید.';

            return;
        }

        $key = self::serviceStatusKey($buyerId, $orderId, $token);
        $snapshot = Cache::pull($key);
        if (! is_array($snapshot) || ($snapshot['mode'] ?? null) !== $mode) {
            $this->serviceStatusError = 'این تأیید قبلاً استفاده شده یا منقضی شده است.';

            return;
        }

        try {
            app(ManageResellerSubscriptionStatus::class)->authorizeChange($buyerId, $orderId, $mode);
            ChangeResellerSubscriptionStatusJob::dispatch(
                $buyerId, $orderId, $mode, 'live:status:'.$orderId.':'.$buyerId.':'.$token,
            );
            $this->serviceStatusNotice = 'درخواست ثبت شد. برای مشاهده نتیجه، کمی بعد «بررسی وضعیت» را بزنید.';
            $this->serviceLiveUsage = null;
            $this->serviceReminderText = null;
            $this->serviceUsageCheckedAt = null;
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->serviceStatusError = 'ثبت درخواست ممکن نشد. وضعیت سرویس را بررسی کنید و در صورت نیاز با پشتیبانی تماس بگیرید.';
        }
    }

    public function cancelServiceStatus(): void
    {
        $this->forgetServiceStatusConfirmation($this->resellerId());
        $this->serviceStatusNotice = null;
    }

    private static function serviceStatusKey(int $buyerId, int $orderId, string $token): string
    {
        return 'denagate-live:reseller-status:'.$buyerId.':'.$orderId.':'.$token;
    }

    private function forgetServiceStatusConfirmation(int $buyerId): void
    {
        if ($this->selectedServiceOrderId !== null && $this->serviceStatusConfirmToken !== null) {
            Cache::forget(self::serviceStatusKey(
                $buyerId, $this->selectedServiceOrderId, $this->serviceStatusConfirmToken,
            ));
        }
        $this->serviceStatusConfirmToken = null;
        $this->serviceStatusConfirmMode = null;
        $this->serviceStatusError = null;
    }

    /** Start a one-use, session-bound confirmation for the currently revealed connection. */
    public function prepareServiceRevoke(): void
    {
        $buyerId = $this->resellerId();
        $this->forgetServiceRevokeConfirmation($buyerId);
        $this->serviceRevokeNotice = null;
        $this->serviceRevokeError = null;
        $orderId = $this->selectedServiceOrderId;
        if ($this->section !== 'services' || $orderId === null || $this->serviceSubscriptionUrl === null
            || $this->serviceRevokeReceipt !== null) {
            $this->serviceRevokeError = 'ابتدا اطلاعات اتصال سرویس را دریافت کنید.';

            return;
        }

        try {
            $version = app(ManageResellerSubscriptionRevoke::class)->authorizeChange(
                SubscriptionViewer::web(), $orderId, hash('sha256', $this->serviceSubscriptionUrl),
            );
            $token = bin2hex(random_bytes(16));
            Cache::put($this->serviceRevokeKey($buyerId, $orderId, $token), [
                'version' => $version, 'expires' => now()->addMinutes(3)->timestamp,
            ], now()->addMinutes(3));
            $this->serviceRevokeConfirmToken = $token;
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->serviceRevokeError = 'تعویض لینک فعلاً ممکن نیست. اطلاعات اتصال را دوباره بررسی کنید.';
        } finally {
            $this->serviceSubscriptionUrl = null;
            $this->serviceQrDataUri = null;
        }
    }

    public function confirmServiceRevoke(): void
    {
        $buyerId = $this->resellerId();
        $orderId = $this->selectedServiceOrderId;
        $token = $this->serviceRevokeConfirmToken;
        $this->serviceRevokeConfirmToken = null;
        $this->serviceRevokeError = null;
        if ($this->serviceRevokeReceipt !== null) {
            return;
        }
        if ($this->section !== 'services' || $orderId === null || $token === null
            || session()->get('denagate_live.user_id') !== $buyerId) {
            $this->serviceRevokeError = 'این تأیید معتبر نیست.';

            return;
        }

        try {
            $key = $this->serviceRevokeKey($buyerId, $orderId, $token);
            $draft = Cache::lock($key.':lock', 10)->block(2, static fn () => Cache::pull($key));
        } catch (Throwable) {
            $draft = null;
        }
        if (! is_array($draft) || ! is_string($draft['version'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $draft['version']) !== 1
            || ! is_int($draft['expires'] ?? null) || $draft['expires'] <= now()->timestamp
            || ! app(ManageResellerSubscriptionRevoke::class)->liveEnabled()) {
            $this->serviceRevokeError = 'این تأیید منقضی شده یا قبلاً استفاده شده است.';

            return;
        }

        $this->serviceSubscriptionUrl = null;
        $this->serviceQrDataUri = null;
        $this->serviceRevokeReceipt = $token;
        $this->serviceRevokeDeadline = now()->addMinutes(3)->timestamp;
        try {
            RevokeResellerSubscriptionJob::dispatch(
                $buyerId, null, $orderId, $this->serviceRevokeOperationKey($buyerId, $orderId, $token),
                $draft['version'], $this->serviceRevokeDeadline, fromLive: true,
            );
            $this->serviceRevokeNotice = 'درخواست ثبت شد. برای دریافت لینک جدید، نتیجه را بررسی کنید.';
        } catch (Throwable) {
            // Queue transport may fail after admission. Never dispatch again.
            $this->serviceRevokeNotice = 'نتیجه ثبت درخواست نامشخص است. فقط نتیجه را بررسی کنید.';
        }
    }

    public function cancelServiceRevoke(): void
    {
        $this->forgetServiceRevokeConfirmation($this->resellerId());
        $this->serviceRevokeError = null;
    }

    /** Read-only journal result, followed by the same fresh, owner-verified connection card. */
    public function checkServiceRevoke(): void
    {
        $buyerId = $this->resellerId();
        $orderId = $this->selectedServiceOrderId;
        $token = $this->serviceRevokeReceipt;
        $this->serviceRevokeError = null;
        if ($this->section !== 'services' || $orderId === null || $token === null) {
            return;
        }
        try {
            $action = app(ManageResellerSubscriptionRevoke::class);
            $viewer = SubscriptionViewer::web();
            $key = $this->serviceRevokeOperationKey($buyerId, $orderId, $token);
            $status = $action->status($viewer, $orderId, $key);
            if ($status === 'completed') {
                $link = $action->result($viewer, $orderId, $key);
                $this->displayServiceConnection($link->subscriptionUrl);
                $this->serviceRevokeReceipt = null;
                $this->serviceRevokeDeadline = null;
                $this->serviceRevokeNotice = 'لینک اشتراک با موفقیت تعویض شد. لینک جدید را برای مشتری ارسال کنید.';

                return;
            }

            $late = $this->serviceRevokeDeadline !== null && now()->timestamp >= $this->serviceRevokeDeadline + 60;
            $this->serviceRevokeNotice = match ($status) {
                'review' => 'نتیجه تعویض لینک نامشخص است و نیازمند بررسی پشتیبانی است. درخواست جدید ثبت نکنید.',
                'processing' => $late
                    ? 'نتیجه هنوز قطعی نیست و نیازمند بررسی است. درخواست جدید ثبت نکنید.'
                    : 'درخواست در حال پردازش است. کمی بعد نتیجه را بررسی کنید.',
                'superseded' => 'وضعیت سرویس تغییر کرده است. اطلاعات اتصال فعلی را دریافت کنید.',
                default => $late
                    ? 'نتیجه‌ای برای این درخواست ثبت نشده است. وضعیت سرویس را بررسی کنید.'
                    : 'نتیجه هنوز ثبت نشده است. کمی بعد دوباره بررسی کنید.',
            };
            if ($status === 'superseded' || ($status === 'not_started' && $late)) {
                $this->serviceRevokeReceipt = null;
                $this->serviceRevokeDeadline = null;
            }
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->serviceRevokeError = 'دریافت نتیجه یا لینک جدید فعلاً ممکن نیست. نتیجه را دوباره بررسی کنید.';
        }
    }

    private function serviceRevokeKey(int $buyerId, int $orderId, string $token): string
    {
        return 'denagate-live:revoke:'.$buyerId.':'.$orderId.':'.hash('sha256', session()->getId()).':'.$token;
    }

    private function serviceRevokeOperationKey(int $buyerId, int $orderId, string $token): string
    {
        return 'live:revoke:'.$orderId.':'.$buyerId.':'.$token;
    }

    private function forgetServiceRevokeConfirmation(int $buyerId): void
    {
        if ($this->selectedServiceOrderId !== null && $this->serviceRevokeConfirmToken !== null) {
            $key = $this->serviceRevokeKey($buyerId, $this->selectedServiceOrderId, $this->serviceRevokeConfirmToken);
            Cache::lock($key.':lock', 10)->block(2, static fn () => Cache::forget($key));
        }
        $this->serviceRevokeConfirmToken = null;
    }

    /** Explicitly disclose this one currently usable subscription, never in lists. */
    public function revealServiceConnection(): void
    {
        $this->resellerId();
        if ($this->serviceRevokeConfirmToken !== null || $this->serviceRevokeReceipt !== null) {
            return;
        }
        $this->hideServiceConnection();
        $this->serviceRevokeNotice = null;
        $this->serviceRevokeError = null;

        if ($this->section !== 'services' || $this->selectedServiceOrderId === null) {
            $this->serviceDetailError = 'ابتدا سرویس خود را انتخاب کنید.';

            return;
        }

        $viewer = SubscriptionViewer::web();
        $detail = app(GetMySubscription::class)->handle($viewer, $this->selectedServiceOrderId);
        if (! $detail->canRequestLink) {
            $this->serviceConnectionError = 'اطلاعات اتصال این سرویس فعلاً در دسترس نیست.';

            return;
        }

        try {
            // Existing Action validates owner, exact remote identity and usable status,
            // before and after one GET. Do not log credential-bearing exceptions.
            $link = app(GetSubscriptionLink::class)->handle($viewer, $this->selectedServiceOrderId);
            $this->displayServiceConnection($link->subscriptionUrl);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->serviceConnectionError = 'دریافت اطلاعات اتصال امکان‌پذیر نیست. لطفاً دوباره تلاش کنید.';
        }
    }

    private function displayServiceConnection(string $url): void
    {
        $png = app(SubscriptionQrPng::class)->render($url);
        $this->serviceSubscriptionUrl = $url;
        $this->serviceQrDataUri = 'data:image/png;base64,'.base64_encode($png);
    }

    /** Clear secrets from the next browser snapshot as well as the view. */
    public function hideServiceConnection(): void
    {
        $this->forgetServiceRevokeConfirmation($this->resellerId());
        $this->serviceSubscriptionUrl = null;
        $this->serviceQrDataUri = null;
        $this->serviceConnectionError = null;
    }

    /** Load only the current owner's optional customer name. */
    public function editServiceLabel(): void
    {
        $buyerId = $this->resellerId();
        $this->serviceLabelError = null;
        $this->serviceLabelNotice = null;
        if ($this->section !== 'services' || $this->selectedServiceOrderId === null) {
            $this->serviceDetailError = 'ابتدا سرویس خود را انتخاب کنید.';

            return;
        }

        $detail = app(GetMySubscription::class)->handle(
            SubscriptionViewer::web(), $this->selectedServiceOrderId,
        );
        if (! in_array($detail->summary->status, ['active', 'provisioning', 'needs_review'], true)) {
            $this->serviceLabelError = 'ویرایش نام برای این سرویس امکان‌پذیر نیست.';

            return;
        }

        $this->serviceLabelInput = app(ManageResellerServiceLabels::class)
            ->get($buyerId, $this->selectedServiceOrderId) ?? '';
        $this->editingServiceLabel = true;
    }

    /** Saves through the existing transaction-locked owner-scoped Action. */
    public function saveServiceLabel(): void
    {
        $this->serviceReminderText = null;
        $buyerId = $this->resellerId();
        $this->serviceLabelError = null;
        $this->serviceLabelNotice = null;

        if ($this->section !== 'services' || $this->selectedServiceOrderId === null
            || ! $this->editingServiceLabel) {
            $this->serviceLabelError = 'ابتدا نام مشتری را برای ویرایش باز کنید.';

            return;
        }

        try {
            $label = trim($this->serviceLabelInput);
            app(ManageResellerServiceLabels::class)->save(
                $buyerId, $this->selectedServiceOrderId, $label === '' ? null : $label,
            );
            $this->serviceLabelInput = '';
            $this->editingServiceLabel = false;
            $this->serviceLabelNotice = 'نام مشتری ذخیره شد.';
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (ValidationException) {
            $this->serviceLabelError = 'نام مشتری باید حداکثر ۶۰ نویسه و بدون نویسه‌های نامعتبر باشد.';
        }
    }

    public function cancelServiceLabel(): void
    {
        $this->resellerId();
        $this->editingServiceLabel = false;
        $this->serviceLabelInput = '';
        $this->serviceLabelError = null;
        $this->serviceLabelNotice = null;
    }

    /** Read-only draft: fresh published price and owner/provider eligibility. */
    public function previewServiceRenewal(): void
    {
        $buyerId = $this->resellerId();
        $this->renewalError = null;
        $this->renewalShortfallRials = null;
        $this->renewalPreview = null;
        $this->forgetRenewalConfirmation($buyerId);

        if ($this->section !== 'services' || $this->selectedServiceOrderId === null) {
            $this->serviceDetailError = 'ابتدا سرویس خود را انتخاب کنید.';

            return;
        }

        try {
            $existing = app(OrderReader::class)->latestRenewalForSource($buyerId, $this->selectedServiceOrderId);
            if ($existing !== null && in_array($existing->status, ['pending_payment', 'paid'], true)) {
                $this->renewalError = 'ابتدا وضعیت سفارش تمدید قبلی را بررسی کنید.';

                return;
            }

            $draft = app(PrepareRenewalDraft::class)->handle(
                SubscriptionViewer::web(), $this->selectedServiceOrderId,
            );
            $this->renewalPreview = [
                'source' => $draft->sourceOrderId,
                'name' => $draft->planName,
                'days' => $draft->durationDays,
                'gb' => $draft->trafficGb,
                'amount' => $draft->priceRials,
            ];
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->renewalError = 'قیمت تمدید در دسترس نیست. دوباره تلاش کنید.';
        }
    }

    /** Recheck fresh price and ownership before converting preview to an order. */
    public function createServiceRenewal(): void
    {
        $buyerId = $this->resellerId();
        $this->renewalError = null;
        $this->renewalShortfallRials = null;
        $this->forgetRenewalConfirmation($buyerId);
        $source = $this->selectedServiceOrderId;
        $previous = $this->renewalPreview;
        if ($this->section !== 'services' || $source === null || $previous === null
            || ($previous['source'] ?? null) !== $source || config('sales.renewal_enabled', false) !== true) {
            $this->renewalError = 'ابتدا جزئیات و مبلغ تمدید را بررسی کنید.';

            return;
        }

        try {
            $draft = app(PrepareRenewalDraft::class)->handle(SubscriptionViewer::web(), $source);
            if ($draft->priceRials !== ($previous['amount'] ?? null)
                || $draft->durationDays !== ($previous['days'] ?? null)
                || $draft->trafficGb !== ($previous['gb'] ?? null)
                || $draft->planName !== ($previous['name'] ?? null)) {
                $this->renewalPreview = null;
                $this->renewalError = 'قیمت یا مشخصات تمدید تغییر کرده است. دوباره قیمت را بررسی کنید.';

                return;
            }

            // Existing locked Action rechecks eligibility, price and prior order,
            // and binds this purchase to the original subscription (no CREATE).
            $order = app(CreatePendingRenewalOrder::class)->handle(SubscriptionViewer::web(), $source);
            $this->renewalPreview = null;
            if ($order->totalPriceRials !== $draft->priceRials) {
                // A changed/pending order is not paid; show canonical amount before confirmation.
                $this->renewalError = 'مبلغ سفارش تغییر کرده است. پیش از پرداخت آن را بررسی کنید.';
            }
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable) {
            $this->renewalPreview = null;
            $this->renewalError = 'ثبت تمدید امکان‌پذیر نیست. مشخصات سرویس را دوباره بررسی کنید.';
        }
    }

    /** Five-minute single-use snapshot, backed by same wallet ledger as LIVE-3C. */
    public function prepareRenewalPayment(): void
    {
        $buyerId = $this->resellerId();
        $this->forgetRenewalConfirmation($buyerId);
        $this->renewalError = null;
        $this->renewalShortfallRials = null;

        if ($this->section !== 'services' || $this->selectedServiceOrderId === null
            || config('sales.renewal_enabled', false) !== true
            || config('sales.wallet_settlement_enabled') !== true) {
            $this->renewalError = 'پرداخت تمدید فعلاً در دسترس نیست.';

            return;
        }

        $order = app(OrderReader::class)->latestRenewalForSource($buyerId, $this->selectedServiceOrderId);
        if ($order === null || $order->status !== 'pending_payment') {
            $this->renewalError = 'سفارش تمدید در انتظار پرداخت پیدا نشد.';

            return;
        }

        $balance = app(ViewWallet::class)->handle($buyerId)->balanceRials;
        if ($balance < $order->totalPriceRials) {
            $this->renewalShortfallRials = $order->totalPriceRials - $balance;
            $this->renewalError = 'اعتبار شما کافی نیست. ابتدا اعتبار خود را افزایش دهید.';

            return;
        }

        $token = bin2hex(random_bytes(16));
        Cache::put(self::walletConfirmationKey($buyerId, $order->id, $token), [
            'amount' => $order->totalPriceRials,
            'balance' => $balance,
        ], now()->addMinutes(5));
        $this->renewalConfirmToken = $token;
        $this->renewalConfirmAmountRials = $order->totalPriceRials;
        $this->renewalConfirmBalanceRials = $balance;
    }

    public function confirmRenewalPayment(): void
    {
        $buyerId = $this->resellerId();
        $this->renewalError = null;
        $this->renewalShortfallRials = null;
        $source = $this->selectedServiceOrderId;
        $token = $this->renewalConfirmToken;

        if ($this->section !== 'services' || $source === null || $token === null) {
            $this->renewalError = 'ابتدا مبلغ و اعتبار را برای پرداخت بررسی کنید.';

            return;
        }

        $order = app(OrderReader::class)->latestRenewalForSource($buyerId, $source);
        $key = $order === null ? null : self::walletConfirmationKey($buyerId, $order->id, $token);
        $snapshot = $key === null ? null : Cache::pull($key);
        $this->renewalConfirmToken = null;
        $this->renewalConfirmAmountRials = null;
        $this->renewalConfirmBalanceRials = null;

        if ($order === null || ! is_array($snapshot)
            || ! isset($snapshot['amount'], $snapshot['balance'])
            || ! is_int($snapshot['amount']) || ! is_int($snapshot['balance'])) {
            $this->renewalError = 'تأیید پرداخت منقضی شده است. مبلغ را دوباره بررسی کنید.';

            return;
        }

        if ($order->status !== 'pending_payment'
            || $order->totalPriceRials !== $snapshot['amount']
            || app(ViewWallet::class)->handle($buyerId)->balanceRials !== $snapshot['balance']) {
            $this->renewalError = 'مبلغ، اعتبار یا وضعیت سفارش تغییر کرده است. دوباره بررسی کنید.';

            return;
        }

        try {
            // Only existing transactional debit and unique :renew fulfillment outbox.
            app(SettleWalletOrder::class)->handle(SubscriptionViewer::web(), $order->id);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (ValidationException $exception) {
            $this->renewalError = match (true) {
                isset($exception->errors()['activation']) => 'پرداخت فعلاً آماده نیست؛ مبلغی برداشت نشد.',
                isset($exception->errors()['plan']) => 'مشخصات سرویس تغییر کرده است؛ مبلغی برداشت نشد.',
                default => 'پرداخت انجام نشد. وضعیت سفارش و اعتبار را دوباره بررسی کنید.',
            };
        } catch (Throwable $exception) {
            self::logSafeFailure('renewal_payment', $exception);
            $this->renewalError = 'وضعیت پرداخت مشخص نیست. ابتدا وضعیت سفارش و اعتبارتان را بررسی کنید.';
        }
    }

    public function cancelRenewal(): void
    {
        $this->forgetRenewalConfirmation($this->resellerId());
        $this->forgetServiceStatusConfirmation($this->resellerId());
        $this->serviceStatusNotice = null;
        $this->renewalPreview = null;
        $this->renewalError = null;
        $this->renewalShortfallRials = null;
    }

    private function forgetRenewalConfirmation(int $buyerId): void
    {
        if ($this->selectedServiceOrderId !== null && $this->renewalConfirmToken !== null) {
            $order = app(OrderReader::class)->latestRenewalForSource($buyerId, $this->selectedServiceOrderId);
            if ($order !== null) {
                Cache::forget(self::walletConfirmationKey($buyerId, $order->id, $this->renewalConfirmToken));
            }
        }

        $this->renewalConfirmToken = null;
        $this->renewalConfirmAmountRials = null;
        $this->renewalConfirmBalanceRials = null;
    }

    private function resetServiceDetail(int $buyerId): void
    {
        $this->forgetServiceRevokeConfirmation($buyerId);
        $this->serviceRevokeReceipt = null;
        $this->serviceRevokeDeadline = null;
        $this->serviceRevokeNotice = null;
        $this->serviceRevokeError = null;
        $this->forgetRenewalConfirmation($buyerId);
        $this->forgetServiceStatusConfirmation($buyerId);
        $this->serviceStatusNotice = null;
        $this->renewalPreview = null;
        $this->renewalError = null;
        $this->renewalShortfallRials = null;
        $this->selectedServiceOrderId = null;
        $this->serviceDetailError = null;
        $this->serviceLiveUsage = null;
        $this->serviceReminderText = null;
        $this->serviceUsageCheckedAt = null;
        $this->serviceUsageError = null;
        $this->serviceSubscriptionUrl = null;
        $this->serviceQrDataUri = null;
        $this->serviceConnectionError = null;
        $this->editingServiceLabel = false;
        $this->serviceLabelInput = '';
        $this->serviceLabelError = null;
        $this->serviceLabelNotice = null;
    }

    /** Advance only when the owner-scoped current page has a next cursor. */
    public function nextRecentOrders(): void
    {
        $buyerId = $this->resellerId();
        if ($this->section !== 'shop' || $this->selectedPlanId !== null || $this->createdOrderId !== null) {
            return;
        }

        $page = app(OrderReader::class)->pageNewPlans($buyerId, 9, $this->recentOrdersCursor);
        if ($page->nextBeforeOrderId === null) {
            return;
        }

        $this->recentOrdersHistory[] = $this->recentOrdersCursor;
        $this->recentOrdersCursor = $page->nextBeforeOrderId;
    }

    public function previousRecentOrders(): void
    {
        $this->resellerId();
        if ($this->section !== 'shop' || $this->selectedPlanId !== null || $this->createdOrderId !== null
            || $this->recentOrdersHistory === []) {
            return;
        }

        $this->recentOrdersCursor = array_pop($this->recentOrdersHistory);
    }

    private function resetRecentOrdersPagination(): void
    {
        $this->recentOrdersCursor = null;
        $this->recentOrdersHistory = [];
    }

    /** A read-only shortcut into the existing new-customer quote/checkout. */
    public function buySimilarService(): void
    {
        $buyerId = $this->resellerId();
        $this->serviceDetailError = null;
        if ($this->section !== 'services' || $this->selectedServiceOrderId === null) {
            return;
        }
        try {
            $quote = app(QuoteSimilarResellerService::class)->handle(
                SubscriptionViewer::web(), $this->selectedServiceOrderId,
            );
        } catch (ValidationException) {
            $this->serviceDetailError = 'این ترکیب دیگر قابل خرید نیست. از بخش خرید، پلن دیگری انتخاب کنید.';

            return;
        }
        $this->resetServiceDetail($buyerId);
        $this->selectPlan($quote->planId);
        $this->daysInput = (string) $quote->durationDays;
        $this->gbInput = $quote->trafficGb === null ? '' : (string) $quote->trafficGb;
        $this->customerUsername = '';
        $this->previewQuote();
    }

    /** Select only a currently quoted preset or a published reseller builder. */
    public function selectPlan(int $planId): void
    {
        $userId = $this->resellerId();
        $this->resetPlanSelection($userId);

        if ($planId < 1) {
            $this->planUnavailable = true;

            return;
        }

        try {
            $plan = app(ListQuotedPresets::class)->find($userId, $planId)->plan;
        } catch (ValidationException) {
            try {
                $plan = app(ListResellerBuilders::class)->find($userId, $planId);
            } catch (ValidationException) {
                $this->planUnavailable = true;

                return;
            }
        }

        $this->section = 'shop';
        $this->selectedPlanId = $plan->id;
        $this->daysInput = (string) ($plan->durationDays ?? $plan->minDays);
        $this->gbInput = $plan->kind === 'time' ? '' : (string) ($plan->trafficGb ?? $plan->minGb);
        $this->builderStep = $plan->mode === 'builder'
            ? ($plan->kind === 'time' ? 'days' : 'volume')
            : 'none';
        if ($plan->mode === 'preset') {
            $this->previewQuote();
        }
    }

    /** Commit the locally adjusted GB slider only when the buyer advances. */
    public function chooseBuilderVolume(int $gb): void
    {
        $buyerId = $this->resellerId();
        if ($this->section !== 'shop' || $this->selectedPlanId === null
            || $this->createdOrderId !== null || $this->builderStep !== 'volume') {
            return;
        }

        try {
            $plan = app(ListResellerBuilders::class)->find($buyerId, $this->selectedPlanId);
        } catch (ValidationException) {
            $this->builderError = 'این پلن دیگر در دسترس نیست. پلن دیگری انتخاب کنید.';

            return;
        }

        if ($plan->kind === 'time' || $plan->minGb === null || $plan->maxGb === null
            || $gb < $plan->minGb || $gb > $plan->maxGb) {
            $this->builderError = 'حجم انتخابی خارج از محدوده مجاز پلن است.';

            return;
        }

        $this->gbInput = (string) $gb;
        $this->resetBuilderQuote();
        $this->builderStep = 'days';
    }

    /** Commit duration and reuse the canonical published quote/owner checks. */
    public function chooseBuilderDays(int $days): void
    {
        $buyerId = $this->resellerId();
        if ($this->section !== 'shop' || $this->selectedPlanId === null
            || $this->createdOrderId !== null || $this->builderStep !== 'days') {
            return;
        }

        try {
            $plan = app(ListResellerBuilders::class)->find($buyerId, $this->selectedPlanId);
        } catch (ValidationException) {
            $this->builderError = 'این پلن دیگر در دسترس نیست. پلن دیگری انتخاب کنید.';

            return;
        }

        if ($days < $plan->minDays || $days > $plan->maxDays) {
            $this->builderError = 'مدت انتخابی خارج از محدوده مجاز پلن است.';

            return;
        }

        $this->daysInput = (string) $days;
        $this->builderError = null;
        $this->previewQuote();
    }

    public function backToBuilderVolume(): void
    {
        $buyerId = $this->resellerId();
        if ($this->section !== 'shop' || $this->selectedPlanId === null
            || $this->createdOrderId !== null || ! in_array($this->builderStep, ['days', 'review'], true)) {
            return;
        }

        try {
            $plan = app(ListResellerBuilders::class)->find($buyerId, $this->selectedPlanId);
        } catch (ValidationException) {
            $this->builderError = 'این پلن دیگر در دسترس نیست. پلن دیگری انتخاب کنید.';

            return;
        }

        if ($plan->kind !== 'time') {
            $this->resetBuilderQuote();
            $this->builderStep = 'volume';
        }
    }

    public function backToBuilderDays(): void
    {
        $buyerId = $this->resellerId();
        if ($this->section !== 'shop' || $this->selectedPlanId === null
            || $this->createdOrderId !== null || $this->builderStep !== 'review') {
            return;
        }

        try {
            app(ListResellerBuilders::class)->find($buyerId, $this->selectedPlanId);
        } catch (ValidationException) {
            $this->builderError = 'این پلن دیگر در دسترس نیست. پلن دیگری انتخاب کنید.';

            return;
        }

        $this->resetBuilderQuote();
        $this->builderStep = 'days';
    }

    private function resetBuilderQuote(): void
    {
        $this->quoteRequested = false;
        $this->confirmedQuoteHash = null;
        $this->orderIntentKey = null;
        $this->orderError = null;
        $this->customerUsername = '';
        $this->builderError = null;
    }

    public function previewQuote(): void
    {
        $buyerId = $this->resellerId();
        if ($this->createdOrderId !== null) {
            return;
        }

        $this->quoteRequested = true;
        $this->confirmedQuoteHash = null;
        $this->orderIntentKey = null;
        $this->orderError = null;

        if ($this->selectedPlanId === null) {
            return;
        }

        try {
            $quote = $this->selectedQuote($buyerId);
            $this->confirmedQuoteHash = self::quoteHash($quote);
            $this->orderIntentKey = bin2hex(random_bytes(16));
        } catch (ValidationException) {
            // The current read-only render displays the contextual quote error.
        }

        if ($this->builderStep !== 'none') {
            $this->builderStep = $this->confirmedQuoteHash === null ? 'days' : 'review';
        }
    }

    /** Explicit customer-confirmed order creation; payment is always separate. */
    public function confirmOrder(): void
    {
        $buyerId = $this->resellerId();
        if ($this->createdOrderId !== null) {
            return;
        }

        $this->orderError = null;
        if ($this->section !== 'shop' || $this->confirmedQuoteHash === null
            || $this->orderIntentKey === null || $this->selectedPlanId === null) {
            $this->orderError = 'ابتدا قیمت نهایی را بررسی کنید.';

            return;
        }

        try {
            $quote = $this->selectedQuote($buyerId);
            if (! hash_equals($this->confirmedQuoteHash, self::quoteHash($quote))) {
                throw ValidationException::withMessages(['quote' => 'Quote changed.']);
            }

            $order = app(RegisterPendingResellerOrder::class)->handle(
                $buyerId, $quote, $this->orderIntentKey, $this->customerUsername,
            );
            $this->createdOrderId = $order->id;
            $this->resetRecentOrdersPagination();
        } catch (ValidationException $exception) {
            if (isset($exception->errors()['label'])) {
                $this->orderError = 'نام کاربری مشتری را در یک خط و حداکثر ۶۰ نویسه وارد کنید.';
            } else {
                $this->orderError = 'ثبت سفارش امکان‌پذیر نیست. مشخصات و قیمت را دوباره بررسی کنید.';
                $this->confirmedQuoteHash = null;
                $this->orderIntentKey = null;
                $this->quoteRequested = false;
            }
        }
    }

    /** Open only a currently owned managed-plan order, including after app reload. */
    public function openOrder(int $orderId): void
    {
        $buyerId = $this->resellerId();
        $this->resetPlanSelection($buyerId);
        $this->section = 'shop';

        try {
            $order = app(OrderReader::class)->findNewPlan($buyerId, $orderId);
            $this->createdOrderId = $order->id;
        } catch (ValidationException) {
            $this->orderError = 'سفارش در دسترس نیست.';
        }
    }

    /** Refresh local owned order state only; never retry payment or provisioning. */
    public function refreshOrderStatus(): void
    {
        $buyerId = $this->resellerId();
        $this->forgetWalletConfirmation($buyerId);
        $this->orderError = null;
        if ($this->section !== 'shop' || $this->createdOrderId === null) {
            return;
        }

        try {
            app(OrderReader::class)->findNewPlan($buyerId, $this->createdOrderId);
        } catch (ValidationException) {
            $this->orderError = 'سفارش در دسترس نیست.';
            $this->createdOrderId = null;
        }
    }

    /** Five-minute, server-backed wallet confirmation; this never debits. */
    public function prepareWalletPayment(): void
    {
        $buyerId = $this->resellerId();
        $this->forgetWalletConfirmation($buyerId);
        $this->walletError = null;
        $this->walletShortfallRials = null;

        if ($this->section !== 'shop' || $this->createdOrderId === null
            || config('sales.wallet_settlement_enabled') !== true) {
            $this->walletError = 'پرداخت از اعتبار فعلاً در دسترس نیست.';

            return;
        }

        try {
            $order = app(OrderReader::class)->findNewPlan($buyerId, $this->createdOrderId);
            if ($order->status !== 'pending_payment') {
                $this->walletError = 'این سفارش دیگر در انتظار پرداخت نیست.';

                return;
            }

            app(ManageResellerServiceLabels::class)->assertPendingDetails($buyerId, $order->id);
            $balance = app(ViewWallet::class)->handle($buyerId)->balanceRials;
            if ($balance < $order->totalPriceRials) {
                $this->walletShortfallRials = $order->totalPriceRials - $balance;
                $this->walletError = 'اعتبار شما کافی نیست. ابتدا اعتبار خود را افزایش دهید.';

                return;
            }

            $token = bin2hex(random_bytes(16));
            Cache::put(self::walletConfirmationKey($buyerId, $order->id, $token), [
                'amount' => $order->totalPriceRials,
                'balance' => $balance,
            ], now()->addMinutes(5));
            $this->walletConfirmToken = $token;
            $this->walletConfirmAmountRials = $order->totalPriceRials;
            $this->walletConfirmBalanceRials = $balance;
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (ValidationException) {
            $this->walletError = 'اطلاعات سفارش کامل نیست یا وضعیت آن تغییر کرده است.';
        }
    }

    /** Only an explicit fresh confirmation may invoke the existing settlement Action. */
    public function confirmWalletPayment(): void
    {
        $buyerId = $this->resellerId();
        $orderId = $this->createdOrderId;
        $token = $this->walletConfirmToken;
        $this->walletError = null;
        $this->walletShortfallRials = null;

        if ($this->section !== 'shop' || $orderId === null || $token === null) {
            $this->walletError = 'ابتدا مبلغ و اعتبار خود را برای پرداخت بررسی کنید.';

            return;
        }

        $key = self::walletConfirmationKey($buyerId, $orderId, $token);
        $expected = Cache::pull($key);
        $this->walletConfirmToken = null;
        $this->walletConfirmAmountRials = null;
        $this->walletConfirmBalanceRials = null;

        if (! is_array($expected)
            || ! isset($expected['amount'], $expected['balance'])
            || ! is_int($expected['amount']) || ! is_int($expected['balance'])) {
            $this->walletError = 'تأیید پرداخت منقضی شده است. مبلغ را دوباره بررسی کنید.';

            return;
        }

        try {
            $order = app(OrderReader::class)->findNewPlan($buyerId, $orderId);
            if ($order->status !== 'pending_payment'
                || $order->totalPriceRials !== $expected['amount']
                || app(ViewWallet::class)->handle($buyerId)->balanceRials !== $expected['balance']) {
                $this->walletError = 'مبلغ، اعتبار یا وضعیت سفارش تغییر کرده است. دوباره بررسی کنید.';

                return;
            }

            app(SettleWalletOrder::class)->handle(SubscriptionViewer::web(), $orderId);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (ValidationException $exception) {
            $this->walletError = match (true) {
                isset($exception->errors()['activation']) => 'پرداخت فعلاً آماده نیست؛ مبلغی برداشت نشد.',
                isset($exception->errors()['customer']) => 'نام کاربری مشتری را در سفارش تکمیل کنید.',
                isset($exception->errors()['plan']) => 'مشخصات سرویس تغییر کرده است. مبلغی برداشت نشد.',
                default => 'پرداخت انجام نشد. وضعیت سفارش و اعتبار را دوباره بررسی کنید.',
            };
        } catch (Throwable $exception) {
            self::logSafeFailure('wallet_payment', $exception);
            $this->walletError = 'وضعیت پرداخت مشخص نیست. پیش از اقدام دوباره، وضعیت سفارش و اعتبارتان را بررسی کنید.';
        }
    }

    public function cancelWalletPayment(): void
    {
        $this->forgetWalletConfirmation($this->resellerId());
    }

    private static function walletConfirmationKey(int $buyerId, int $orderId, string $token): string
    {
        return 'denagate-live:wallet:'.$buyerId.':'.$orderId.':'.$token;
    }

    private function forgetWalletConfirmation(int $buyerId): void
    {
        if ($this->createdOrderId !== null && $this->walletConfirmToken !== null) {
            Cache::forget(self::walletConfirmationKey($buyerId, $this->createdOrderId, $this->walletConfirmToken));
        }

        $this->walletConfirmToken = null;
        $this->walletConfirmAmountRials = null;
        $this->walletConfirmBalanceRials = null;
        $this->walletError = null;
        $this->walletShortfallRials = null;
    }

    public function backToPlans(): void
    {
        $buyerId = $this->resellerId();
        $this->resetPlanSelection($buyerId);
    }

    private function resetPlanSelection(int $buyerId): void
    {
        $this->forgetWalletConfirmation($buyerId);
        $this->selectedPlanId = null;
        $this->daysInput = '';
        $this->gbInput = '';
        $this->builderStep = 'none';
        $this->builderError = null;
        $this->quoteRequested = false;
        $this->planUnavailable = false;
        $this->customerUsername = '';
        $this->orderError = null;
        $this->confirmedQuoteHash = null;
        $this->orderIntentKey = null;
        $this->createdOrderId = null;
    }

    private function resellerId(): int
    {
        $userId = Auth::id();
        if (! is_int($userId) || ! app(ResolveSalesBuyer::class)->isReseller($userId)) {
            throw new AuthorizationException;
        }

        return $userId;
    }

    private static function positiveNumber(string $value): ?int
    {
        return preg_match('/\\A[1-9][0-9]{0,3}\\z/D', $value) === 1 ? (int) $value : null;
    }

    /** Recheck catalog visibility and the actual published price on every confirmation. */
    private function selectedQuote(int $buyerId): PlanPriceQuote
    {
        if ($this->selectedPlanId === null || $this->selectedPlanId < 1) {
            throw ValidationException::withMessages(['plan' => 'No selected plan.']);
        }

        try {
            $plan = app(ListQuotedPresets::class)->find($buyerId, $this->selectedPlanId)->plan;
        } catch (ValidationException) {
            $plan = app(ListResellerBuilders::class)->find($buyerId, $this->selectedPlanId);
        }

        $days = self::positiveNumber($this->daysInput);
        $gb = $plan->kind === 'time' ? null : self::positiveNumber($this->gbInput);

        if ($days === null || ($plan->kind === 'time' && $this->gbInput !== '')
            || ($plan->kind !== 'time' && $gb === null)) {
            throw ValidationException::withMessages(['quantity' => 'Invalid duration or traffic.']);
        }

        return app(CalculatePlanQuote::class)->handle($buyerId, $plan->id, $days, $gb);
    }

    private static function quoteHash(PlanPriceQuote $quote): string
    {
        return hash('sha256', json_encode(get_object_vars($quote), JSON_THROW_ON_ERROR));
    }

    /**
     * Provider exceptions may include a secret URL or upstream response body.
     * Log only fixed operation keys and the class; never serialize the
     * exception, stack trace, user input, order ID or credentials.
     */
    private static function logSafeFailure(string $operation, Throwable $exception): void
    {
        Log::warning('denagate_live.operation_failed', [
            'operation' => $operation,
            'exception_type' => $exception::class,
        ]);
    }

    /**
     * Load reseller sales data only when the overview/report UI actually needs it.
     * Livewire memoizes this result for the current request, never across requests.
     *
     * @return array{days:int,from:string,to:string,services:int,namedServices:int,pending:int,sales:int,renewals:int,transactions:int,revenueRials:int,generatedAt:string}|null
     */
    #[Computed]
    public function report(): ?array
    {
        $buyerId = $this->resellerId();
        $days = $this->section === 'overview'
            ? 30
            : (in_array($this->reportDays, [0, 7, 30], true) ? $this->reportDays : 30);

        try {
            return app(ReadResellerSalesReport::class)->handle($buyerId, $days);
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            self::logSafeFailure('sales_report_read', $exception);

            return null;
        }
    }

    /**
     * Read only the current owner-scoped service directory when its Island renders.
     *
     * @return array{counts:array{total:int,activeRecorded:int,needsReview:int},page:SubscriptionCursorPage,labels:array<int,string>,checkedExpiry:array{cursor:?int,term:string,orderIds:list<int>,count:int,unknown:int,remaining:array<int,string>,statuses:array<int,string>,checkedAt:string}|null}|null
     */
    #[Computed]
    public function serviceDirectory(): ?array
    {
        $buyerId = $this->resellerId();
        if ($this->section !== 'services' || $this->selectedServiceOrderId !== null) {
            return null;
        }

        try {
            $counts = app(ListMyServices::class)->counts(SubscriptionViewer::web());
            $page = $this->servicePage($buyerId);
            $pageIds = array_map(static fn ($service): int => $service->orderId, $page->items);
            $checkedExpiry = null;
            if ($this->serviceExpiry !== null
                && $this->serviceExpiry['cursor'] === $this->serviceCursor
                && $this->serviceExpiry['term'] === $this->serviceSearchTerm
                && $this->serviceExpiry['orderIds'] === $pageIds) {
                $checkedExpiry = $this->serviceExpiry;
            }

            return [
                'counts' => $counts,
                'page' => $page,
                'labels' => app(ManageResellerServiceLabels::class)->forOrders($buyerId, $pageIds),
                'checkedExpiry' => $checkedExpiry,
            ];
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            self::logSafeFailure('service_directory_read', $exception);

            return null;
        }
    }

    /**
     * Read the current reseller's wallet only when the credit Island renders.
     *
     * @return array{wallet:WalletSnapshot,topupBotUrl:?string}|null
     */
    #[Computed]
    public function credit(): ?array
    {
        $buyerId = $this->resellerId();
        if ($this->section !== 'credit') {
            return null;
        }

        try {
            return [
                'wallet' => app(ViewWallet::class)->handle($buyerId),
                'topupBotUrl' => $this->topupBotUrl($this->salesBotUrl()),
            ];
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            self::logSafeFailure('credit_read', $exception);

            return null;
        }
    }

    private function salesBotUrl(): ?string
    {
        // Resolve the existing Sales Bot's configured public username only.
        // A malformed/missing value must never become a dynamic external link.
        $configuredBot = config('telegram.sales.bot_username');
        $botUsername = is_string($configuredBot) ? ltrim(trim($configuredBot), '@') : '';

        return config('telegram.sales.enabled') === true
            && preg_match('/\\A[A-Za-z][A-Za-z0-9_]{4,31}\\z/D', $botUsername) === 1
                ? 'https://t.me/'.$botUsername
                : null;
    }

    private function topupBotUrl(?string $salesBotUrl): ?string
    {
        return $salesBotUrl !== null && config('billing.topups_enabled') === true
            ? $salesBotUrl.'?start=live_topup'
            : null;
    }

    /**
     * Read-only shop catalog and selected-plan presentation; checkout stays on the root.
     *
     * @return array{catalogPresets:list<QuotedPreset>,catalogBuilders:list<PlanSummary>,selectedPlan:?PlanSummary,planQuote:?PlanPriceQuote,quoteError:?string,recentOrders:list<OrderDetails>,recentOrderLabels:array<int,string>,recentOrdersNextCursor:?int,recentOrdersHasPrevious:bool}|null
     */
    #[Computed]
    public function shopCatalog(): ?array
    {
        $userId = $this->resellerId();
        if ($this->section !== 'shop' || $this->createdOrderId !== null) {
            return null;
        }

        $data = [
            'catalogPresets' => [],
            'catalogBuilders' => [],
            'selectedPlan' => null,
            'planQuote' => null,
            'quoteError' => null,
            'recentOrders' => [],
            'recentOrderLabels' => [],
            'recentOrdersNextCursor' => null,
            'recentOrdersHasPrevious' => false,
        ];

        try {
            if ($this->selectedPlanId === null) {
                $orderPage = app(OrderReader::class)->pageNewPlans($userId, 9, $this->recentOrdersCursor);
                $data['recentOrders'] = $orderPage->orders;
                $data['recentOrdersNextCursor'] = $orderPage->nextBeforeOrderId;
                $data['recentOrdersHasPrevious'] = $this->recentOrdersHistory !== [];
                $data['recentOrderLabels'] = app(ManageResellerServiceLabels::class)
                    ->forRecentNewPlanOrders($userId, array_map(
                        static fn ($order): int => $order->id, $orderPage->orders,
                    ));
            }
            if ($this->selectedPlanId !== null) {
                try {
                    $selected = app(ListQuotedPresets::class)->find($userId, $this->selectedPlanId)->plan;
                } catch (ValidationException) {
                    try {
                        $selected = app(ListResellerBuilders::class)->find($userId, $this->selectedPlanId);
                    } catch (ValidationException) {
                        $selected = null;
                    }
                }

                if ($selected === null) {
                    $data['quoteError'] = 'این پلن دیگر قابل ارائه نیست. لطفاً پلن دیگری انتخاب کنید.';
                } else {
                    $data['selectedPlan'] = $selected;

                    if ($this->quoteRequested) {
                        $days = self::positiveNumber($this->daysInput);
                        $gb = $selected->kind === 'time' ? null : self::positiveNumber($this->gbInput);

                        if ($days === null || ($selected->kind === 'time' && $this->gbInput !== '')
                            || ($selected->kind !== 'time' && $gb === null)) {
                            $data['quoteError'] = 'مقدار روز یا حجم معتبر نیست. لطفاً دوباره بررسی کنید.';
                        } else {
                            try {
                                $quote = app(CalculatePlanQuote::class)->handle(
                                    $userId, $selected->id, $days, $gb,
                                );
                                if ($this->confirmedQuoteHash !== null
                                    && ! hash_equals($this->confirmedQuoteHash, self::quoteHash($quote))) {
                                    $data['quoteError'] = 'مبلغ یا مشخصات تغییر کرده است. دوباره قیمت نهایی را بررسی کنید.';
                                } else {
                                    $data['planQuote'] = $quote;
                                }
                            } catch (ValidationException) {
                                $data['quoteError'] = 'برای این انتخاب قیمت قابل ارائه نیست. مقادیر را تغییر دهید یا پلن دیگری انتخاب کنید.';
                            }
                        }
                    }
                }
            }

            // The full catalog is needed only for the list or an unavailable selection.
            if ($data['selectedPlan'] === null) {
                $data['catalogPresets'] = app(ListQuotedPresets::class)->handle($userId);
                $data['catalogBuilders'] = app(ListResellerBuilders::class)->handle($userId);
            }

            return $data;
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            self::logSafeFailure('shop_catalog_read', $exception);

            return null;
        }
    }

    public function render(): View
    {
        $userId = $this->resellerId();

        $salesBotUrl = $this->salesBotUrl();
        $topupBotUrl = $this->topupBotUrl($salesBotUrl);

        $data = [
            'name' => Auth::user()->name,
            'wallet' => null,
            'topupBotUrl' => $topupBotUrl,
            'salesBotUrl' => $salesBotUrl,
            'counts' => null,
            'labels' => [],
            'selectedService' => null,
            'serviceStatusCanResume' => false,
            'serviceRevokeAvailable' => false,
            'resellerServiceStatusEnabled' => false,
            'renewalAvailable' => false,
            'renewalOrder' => null,
            'readError' => false,
            'createdOrder' => null,
            'createdCustomerName' => null,
        ];

        try {
            if ($this->section === 'shop' && $this->createdOrderId !== null) {
                $data['createdOrder'] = app(OrderReader::class)->findNewPlan($userId, $this->createdOrderId);
                $data['createdCustomerName'] = app(ManageResellerServiceLabels::class)
                    ->forRecentNewPlanOrders($userId, [$this->createdOrderId])[$this->createdOrderId] ?? null;
            }

            if ($this->section === 'overview') {
                $data['wallet'] = app(ViewWallet::class)->handle($userId);
            }

            if ($this->section === 'overview') {
                $data['counts'] = app(ListMyServices::class)->counts(SubscriptionViewer::web());
            }

            if ($this->section === 'services' && $this->selectedServiceOrderId !== null) {
                $detail = app(GetMySubscription::class)->handle(
                    SubscriptionViewer::web(), $this->selectedServiceOrderId,
                );
                $data['selectedService'] = $detail;
                if ($this->serviceSubscriptionUrl !== null && $this->serviceRevokeConfirmToken === null
                    && $this->serviceRevokeReceipt === null) {
                    $data['serviceRevokeAvailable'] = app(ManageResellerSubscriptionRevoke::class)
                        ->canOffer(SubscriptionViewer::web(), $detail->summary->orderId);
                }
                $data['resellerServiceStatusEnabled'] = app(ManageResellerSubscriptionStatus::class)->enabled();
                if ($data['resellerServiceStatusEnabled'] === true
                    && ($this->serviceLiveUsage['status'] ?? null) === 'disabled') {
                    try {
                        $data['serviceStatusCanResume'] = app(ManageResellerSubscriptionStatus::class)
                            ->canResume($userId, $detail->summary->orderId);
                    } catch (Throwable) {
                        $data['serviceStatusCanResume'] = false;
                    }
                }
                $data['renewalAvailable'] = app(PrepareRenewalDraft::class)->available(
                    SubscriptionViewer::web(), $detail->summary->orderId,
                );
                $data['renewalOrder'] = app(OrderReader::class)->latestRenewalForSource(
                    $userId, $detail->summary->orderId,
                );
                $data['labels'] = app(ManageResellerServiceLabels::class)->forOrders(
                    $userId, [$detail->summary->orderId],
                );
            }
        } catch (AuthorizationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            self::logSafeFailure('dashboard_read', $exception);
            $data['readError'] = true;
        }

        return view('live.dashboard', $data);
    }
}
