<?php

declare(strict_types=1);

namespace App\Interfaces\Web\CRM;

use App\Interfaces\Telegram\Notifications\CampaignMessage;
use App\Interfaces\Telegram\Notifications\CrmCampaign;
use App\Interfaces\Telegram\Notifications\CrmPrivateCampaignPilot;
use App\Interfaces\Telegram\Notifications\NotificationUnavailable;
use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Identity\Application\ExportCrmDirectory;
use App\Modules\Identity\Application\ManageCrmSavedFilters;
use App\Modules\Identity\Application\PreviewCrmCampaignAudience;
use App\Modules\Identity\Application\ReadCrmDirectory;
use App\Modules\Identity\Application\SimulateCrmCampaignSchedule;
use App\Modules\Identity\Application\SummarizeCrmCampaignAttribution;
use App\Support\PersianCalendar;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Layout('layouts.crm')]
final class Shell extends Component
{
    use WithPagination;

    #[Locked]
    public string $section = 'dashboard';

    /** @var array<string, mixed> */
    #[Locked]
    public array $salesChart = [];

    /** @var array<string, mixed> */
    #[Locked]
    public array $registrationsChart = [];

    public string $period = '30';

    public string $from = '';

    public string $until = '';

    public string $registeredFrom = '';

    public string $registeredUntil = '';

    public string $search = '';

    public string $status = 'all';

    public string $telegram = 'all';

    public string $purchase = 'all';

    public string $phone = 'all';

    public bool $groupContacts = false;

    public string $reseller = '';

    public string $product = '';

    public string $orderStatus = 'all';

    public bool $advancedFiltersOpen = false;

    public bool $opportunitiesOpen = false;

    public bool $savedFiltersOpen = false;

    public bool $campaignPreviewOpen = false;

    public string $campaignAudience = 'filtered';

    public string $campaignText = '';

    public string $campaignAction = 'none';

    public string $campaignTemplate = '';

    public string $campaignColor = 'auto';

    public string $campaignSchedule = 'none';

    public string $campaignCooldownDays = '3';

    /** @var array{total:int,eligible:int,inactive:int,unreachable:int,audience:string,nonce:string,expires:int,text:string,actionLabel:?string,style:?string,schedule:array{delayHours:int,cooldownDays:int,stopped:bool}|null,signature:string}|null */
    #[Locked]
    public ?array $campaignPreview = null;

    #[Locked]
    public bool $campaignSimulated = false;

    #[Locked]
    public string $campaignPilotNotice = '';

    #[Locked]
    public string $pilotRequestId = '';

    #[Locked]
    public ?int $pilotDeliveryId = null;

    #[Locked]
    public bool $pilotPending = false;

    public string $savedFilterId = '';

    public string $savedFilterName = '';

    #[Locked]
    public string $savedFilterMessage = '';

    public string $segment = 'off';

    public string $advancedMode = 'and';

    /** @var list<array{field:string,operator:string,value:string,valueTo?:string}> */
    public array $advancedConditions = [];

    public function addAdvancedCondition(): void
    {
        if (in_array($this->section, ['customers', 'resellers'], true) && count($this->advancedConditions) < 5) {
            $this->advancedConditions[] = ['field' => 'orders', 'operator' => 'gte', 'value' => '1'];
            $this->resetPage();
        }
    }

    public function removeAdvancedCondition(int $index): void
    {
        if (in_array($this->section, ['customers', 'resellers'], true) && isset($this->advancedConditions[$index])) {
            array_splice($this->advancedConditions, $index, 1);
            $this->resetPage();
        }
    }

    public function updatedAdvancedConditions(mixed $value, ?string $key = null): void
    {
        if ($key === null || ! preg_match('/^(\\d+)\\.(field|operator)$/', $key, $matches)) {
            return;
        }
        $index = (int) $matches[1];
        if (! isset($this->advancedConditions[$index])) {
            return;
        }
        if ($matches[2] === 'operator') {
            if ($value === 'between') {
                $this->advancedConditions[$index]['valueTo'] = $this->advancedConditions[$index]['value'];
            } else {
                unset($this->advancedConditions[$index]['valueTo']);
            }

            return;
        }

        unset($this->advancedConditions[$index]['valueTo']);
        $this->advancedConditions[$index]['operator'] = 'eq';
        $this->advancedConditions[$index]['value'] = match ($value) {
            'last_seen', 'first_purchase', 'last_purchase', 'registered_date', 'trial_activated_date', 'trial_ended_date' => '',
            'trial_state' => 'ended',
            'trial_end_reason' => 'traffic',
            'sales_bot_status' => 'reachable',
            'performance_tier' => 'gold',
            'performance_state' => 'ranked',
            'rw_status' => 'ACTIVE',
            default => '1',
        };
    }

    /** @var array<string, string> */
    public array $sortBy = ['column' => 'id', 'direction' => 'desc'];

    public function mount(): void
    {
        $this->section = match (request()->route()?->getName()) {
            'crm.customers' => 'customers',
            'crm.resellers' => 'resellers',
            'crm.contacts' => 'contacts',
            default => 'dashboard',
        };
        if ($this->section !== 'dashboard') {
            $this->period = 'all';
        }
        if ($this->section === 'resellers') {
            $this->sortBy = ['column' => 'revenue_rials', 'direction' => 'desc'];
        } elseif ($this->section === 'contacts') {
            $this->sortBy = ['column' => 'order_id', 'direction' => 'desc'];
        }
        $this->pilotRequestId = Str::random(32);
        $this->restoreDirectory();
    }

    public function openProfile(int $id): void
    {
        abort_unless(in_array($this->section, ['customers', 'resellers'], true) && $id > 0, 404);
        $actorId = (int) Auth::guard('web')->id();
        $route = $this->section === 'resellers' ? 'crm.resellers.show' : 'crm.customers.show';
        $parameters = ['id' => $id];

        try {
            $filters = app(ReadCrmDirectory::class)->validateFilters($actorId, $this->section, $this->directoryFilters());
            $token = Str::random(32);
            session()->put('crm.directory_return.'.$this->section, [
                'actorId' => $actorId,
                'token' => $token,
                'filters' => $filters,
                'opportunitiesOpen' => $this->opportunitiesOpen,
            ]);
            $parameters['return'] = $token;
        } catch (ValidationException) {
            // An incomplete filter must not prevent opening a valid profile.
        }

        $this->redirectRoute($route, $parameters);
    }

    private function restoreDirectory(): void
    {
        if (! in_array($this->section, ['customers', 'resellers'], true)) {
            return;
        }
        $token = request()->query('return');
        $saved = session()->get('crm.directory_return.'.$this->section);
        $actorId = (int) Auth::guard('web')->id();
        if (! is_string($token) || ! is_array($saved) || ($saved['actorId'] ?? null) !== $actorId
            || ! is_string($saved['token'] ?? null) || ! hash_equals($saved['token'], $token)
            || ! is_array($saved['filters'] ?? null)) {
            return;
        }

        try {
            $criteria = app(ReadCrmDirectory::class)->validateFilters($actorId, $this->section, $saved['filters']);
        } catch (ValidationException) {
            return;
        }

        $this->period = (string) $criteria['period'];
        $this->from = (string) ($criteria['from'] ?? '');
        $this->until = (string) ($criteria['until'] ?? '');
        $this->registeredFrom = (string) ($criteria['registeredFrom'] ?? '');
        $this->registeredUntil = (string) ($criteria['registeredUntil'] ?? '');
        $this->search = (string) ($criteria['search'] ?? '');
        $this->status = (string) $criteria['status'];
        $this->telegram = (string) $criteria['telegram'];
        $this->purchase = (string) $criteria['purchase'];
        $this->segment = (string) ($criteria['segment'] ?? 'off');
        $this->advancedMode = (string) ($criteria['advancedMode'] ?? 'and');
        $this->advancedConditions = $criteria['advancedConditions'] ?? [];
        $this->sortBy = ['column' => (string) $criteria['sort'], 'direction' => (string) $criteria['direction']];
        $this->opportunitiesOpen = ($saved['opportunitiesOpen'] ?? false) === true;
        $this->setPage((int) $criteria['page']);
    }

    public function hydrate(AssertCatalogManagementAccess $access): void
    {
        abort_unless(request()->getHost() === config('denagate_crm.host'), 404);
        $access->handle((int) Auth::guard('web')->id());
    }

    public function updating(string $property, mixed $value = null): void
    {
        if (in_array($property, ['campaignAudience', 'campaignText', 'campaignAction', 'campaignColor', 'campaignSchedule', 'campaignCooldownDays'], true)
            && $value !== $this->{$property}) {
            $this->campaignPreview = null;
            $this->campaignSimulated = false;
        }

        if (! str_starts_with($property, 'paginators') && ! in_array($property, ['advancedFiltersOpen', 'savedFiltersOpen', 'opportunitiesOpen', 'campaignPreviewOpen', 'campaignAudience', 'campaignColor', 'campaignTemplate', 'campaignText', 'campaignAction', 'campaignSchedule', 'campaignCooldownDays'], true)) {
            $this->resetPage();
        }
    }

    public function applyCampaignTemplate(): void
    {
        abort_unless($this->section === 'customers', 404);
        $template = CampaignMessage::TEMPLATES[$this->campaignTemplate] ?? null;
        if ($template === null) {
            $this->addError('campaignTemplate', 'یک قالب انتخاب کنید.');

            return;
        }

        [, $this->campaignAction, $this->campaignText] = $template;
        $this->campaignColor = 'auto';
        $this->campaignPreview = null;
        $this->campaignSimulated = false;
        $this->resetErrorBag(['campaignTemplate', 'campaignText', 'campaignAction', 'campaignColor', 'campaignPreview']);
    }

    public function previewCampaign(): void
    {
        $this->prepareCampaign(simulate: false);
    }

    public function simulateCampaignPreview(): void
    {
        $this->prepareCampaign(simulate: true);
    }

    /** @return array{total:int,delivered:int,queued:int,failed:int,unknown:int,clicked:int,converted:int}|null */
    #[Computed]
    public function campaignAttributionSample(): ?array
    {
        return $this->campaignSimulated && ($this->campaignPreview['actionLabel'] ?? null) !== null
            ? app(SummarizeCrmCampaignAttribution::class)->sample()
            : null;
    }

    /** @return array{state:'due'|'not_due'|'stopped',eligible:int,coolingDown:int}|null */
    #[Computed]
    public function campaignScheduleSample(): ?array
    {
        $schedule = $this->campaignPreview['schedule'] ?? null;

        return $this->campaignSimulated && $schedule !== null
            ? app(SimulateCrmCampaignSchedule::class)->sample($schedule['delayHours'], $schedule['cooldownDays'], $schedule['stopped'])
            : null;
    }

    public function sendPrivateCampaignPilot(CrmPrivateCampaignPilot $pilot): void
    {
        abort_unless($this->section === 'customers' && request()->getHost() === config('denagate_crm.host'), 404);
        if ($this->pilotPending) {
            $this->refreshPilotStatus($pilot);

            return;
        }

        $this->campaignPilotNotice = '';
        $this->validateCampaignMessage();

        try {
            $this->pilotDeliveryId = $pilot->enqueue((int) Auth::guard('web')->id(), $this->pilotRequestId, $this->campaignText, $this->campaignAction, $this->campaignColor);
            $this->pilotRequestId = Str::random(32);
            $this->refreshPilotStatus($pilot);
        } catch (NotificationUnavailable $exception) {
            $this->campaignPilotNotice = match ($exception->category) {
                'not_started' => 'اول بات فروش را در گفت‌وگوی خصوصی با حساب متصل خودت باز کن و استارت بزن.',
                'sales_disabled' => 'ارسال آزمایشی بات فروش فعال نیست.',
                default => 'ثبت پیام آزمایشی ممکن نشد. دوباره تلاش کنید.',
            };
        }
    }

    public function refreshPilotStatus(CrmPrivateCampaignPilot $pilot): void
    {
        if ($this->pilotDeliveryId === null) {
            return;
        }

        $row = $pilot->status((int) Auth::guard('web')->id(), $this->pilotDeliveryId);
        $this->pilotPending = $row !== null && in_array($row->state, ['pending', 'processing', 'sending'], true)
            && $row->created_at > now()->subMinutes(2)->toDateTimeString();
        $this->campaignPilotNotice = match (true) {
            $this->pilotPending => 'پیام آزمایشی در حال ارسال است؛ هنوز تحویل تأیید نشده است.',
            $row?->state === 'sent' => 'تلگرام ارسال پیام آزمایشی را تأیید کرد.',
            $row?->state === 'unavailable' => match ($row->last_failure) {
                'telegram_429' => 'تلگرام موقتاً ارسال را محدود کرده است. کمی بعد تلاش کنید.',
                'telegram_400' => 'تلگرام پیام را نپذیرفت. متن و دکمه را بررسی کنید.',
                'missing_credentials', 'telegram_401', 'telegram_404', 'sales_disabled' => 'تنظیمات بات فروش را بررسی کنید.',
                'blocked', 'not_started' => 'بات فروش را از مسدودی خارج و دوباره شروع کنید.',
                'preview_expired' => 'زمان ارسال این پیام گذشته است. دوباره ارسال کنید.',
                'invalid_recipient', 'not_authorized', 'inactive' => 'دسترسی یا اتصال حساب تغییر کرده است.',
                default => 'ارسال پیام آزمایشی انجام نشد.',
            },
            $row?->last_failure === 'connection_uncertain' => 'ارتباط با تلگرام قطع شد. پیش از ارسال دوباره، گفت‌وگو را بررسی کنید.',
            default => 'نتیجه ارسال نامشخص است. پیش از ارسال دوباره، گفت‌وگو را بررسی کنید.',
        };
    }

    private function validateCampaignMessage(): void
    {
        $this->campaignText = trim($this->campaignText);
        $this->validate([
            'campaignText' => 'required|string|max:4096',
            'campaignAction' => 'required|in:none,'.implode(',', array_keys(CampaignMessage::BUTTONS)),
            'campaignColor' => 'required|in:'.implode(',', array_keys(CampaignMessage::COLORS)),
        ], [
            'campaignText.required' => 'متن پیام را وارد کنید.',
            'campaignText.max' => 'متن پیام نباید بیش از ۴۰۹۶ نویسه باشد.',
            'campaignColor.required' => 'رنگ دکمه را انتخاب کنید.',
            'campaignColor.in' => 'رنگ دکمه معتبر نیست.',
            'campaignAction.required' => 'یک گزینه معتبر برای دکمه پیام انتخاب کنید.',
            'campaignAction.in' => 'یک گزینه معتبر برای دکمه پیام انتخاب کنید.',
        ]);
    }

    public function confirmCampaign(): void
    {
        $this->prepareCampaign(simulate: false, send: true);
    }

    /** @return array<string,int|bool>|null */
    #[Computed]
    public function lastCampaign(): ?array
    {
        return $this->section === 'customers' && $this->campaignPreviewOpen
            ? app(CrmCampaign::class)->latest((int) Auth::guard('web')->id())
            : null;
    }

    public function stopCampaign(int $id, CrmCampaign $campaign): void
    {
        abort_unless($this->section === 'customers' && request()->getHost() === config('denagate_crm.host'), 404);
        $campaign->stop((int) Auth::guard('web')->id(), $id);
        unset($this->lastCampaign);
    }

    private function prepareCampaign(bool $simulate, bool $send = false): void
    {
        abort_unless($this->section === 'customers' && request()->getHost() === config('denagate_crm.host'), 404);
        $actorId = (int) Auth::guard('web')->id();
        app(AssertCatalogManagementAccess::class)->handle($actorId);
        $previous = $this->campaignPreview;
        $this->campaignPreview = null;
        $this->campaignSimulated = false;
        $this->resetErrorBag(['campaignPreview', 'campaignText', 'campaignAction', 'campaignSchedule', 'campaignCooldownDays']);
        $this->validateCampaignMessage();
        $this->validate([
            'campaignAudience' => 'required|in:filtered,all,resellers',
            'campaignSchedule' => 'required|in:none,now,in_24h,stopped',
            'campaignCooldownDays' => 'required|in:1,3,7',
        ], [
            'campaignSchedule.required' => 'یک حالت معتبر برای زمان‌بندی آزمایشی انتخاب کنید.',
            'campaignSchedule.in' => 'یک حالت معتبر برای زمان‌بندی آزمایشی انتخاب کنید.',
            'campaignCooldownDays.required' => 'فاصلهٔ معتبر بین پیام‌ها را انتخاب کنید.',
            'campaignCooldownDays.in' => 'فاصلهٔ معتبر بین پیام‌ها را انتخاب کنید.',
        ]);

        try {
            $filters = $this->directoryFilters();
            unset($filters['page']);
            $audience = app(PreviewCrmCampaignAudience::class)->handle($actorId, $filters, all: $this->campaignAudience === 'all', resellersOnly: $this->campaignAudience === 'resellers');
        } catch (ValidationException $exception) {
            $this->addError('campaignPreview', $exception->errors()['export'][0] ?? $exception->errors()['provider'][0] ?? 'فیلترهای مخاطبان معتبر نیستند.');

            return;
        } catch (QueryException) {
            $this->addError('campaignPreview', 'پیش‌نمایش مخاطبان در دسترس نیست؛ دوباره تلاش کنید.');

            return;
        }

        $action = CampaignMessage::button($this->campaignAction, $this->campaignColor);
        $schedule = $this->campaignSchedule === 'none' ? null : [
            'delayHours' => $this->campaignSchedule === 'in_24h' ? 24 : 0,
            'cooldownDays' => (int) $this->campaignCooldownDays,
            'stopped' => $this->campaignSchedule === 'stopped',
        ];
        $contacts = $audience['contacts'];
        unset($audience['contacts']);
        $signature = hash_hmac('sha256', serialize([$actorId, $this->campaignAudience, $filters, $audience, $this->campaignText, $action, $schedule]), (string) config('app.key'));
        unset($audience['fingerprint']);
        if (($simulate || $send) && ($previous === null || ! hash_equals($previous['signature'], $signature))) {
            $this->addError('campaignPreview', 'متن، دکمه، زمان‌بندی یا مخاطبان تغییر کرده‌اند؛ دوباره پیش‌نمایش بگیرید.');

            return;
        }

        if ($send) {
            if ($schedule !== null || $contacts === [] || ($previous['expires'] ?? 0) <= now()->timestamp) {
                $this->addError('campaignPreview', 'برای ارسال فوری، زمان‌بندی آزمایشی را بردارید و پیش‌نمایش تازه با گیرنده معتبر بگیرید.');

                return;
            }

            app(CrmCampaign::class)->start($actorId, hash('sha256', $previous['nonce'].$signature),
                $this->campaignAudience, $this->campaignText, $this->campaignAction, $contacts, $this->campaignColor);
            unset($this->lastCampaign);

            return;
        }

        $this->campaignPreview = [
            ...$audience, 'text' => $this->campaignText, 'actionLabel' => $action['text'] ?? null, 'style' => $action['style'] ?? null,
            'schedule' => $schedule, 'signature' => $signature, 'audience' => $this->campaignAudience,
            'nonce' => $simulate ? $previous['nonce'] : Str::random(32),
            'expires' => $simulate ? $previous['expires'] : now()->addMinutes(10)->timestamp,
        ];
        $this->campaignSimulated = $simulate;
    }

    public function resetFilters(): void
    {
        $this->reset(['from', 'until', 'registeredFrom', 'registeredUntil', 'search', 'status', 'telegram', 'purchase', 'phone', 'groupContacts', 'reseller', 'product', 'orderStatus', 'advancedMode', 'advancedConditions', 'segment']);
        $this->period = $this->section === 'dashboard' ? '30' : 'all';
        $this->sortBy = match ($this->section) {
            'resellers' => ['column' => 'revenue_rials', 'direction' => 'desc'],
            'contacts' => ['column' => 'order_id', 'direction' => 'desc'],
            default => ['column' => 'id', 'direction' => 'desc'],
        };
        $this->reset(['savedFilterId', 'savedFilterName', 'savedFilterMessage']);
        $this->resetErrorBag('savedFilter');
        $this->resetPage();
    }

    public function applyOpportunity(string $key): void
    {
        abort_unless(in_array($this->section, ['customers', 'resellers'], true), 404);
        $criteria = app(ReadCrmDirectory::class)->opportunityCriteria((int) Auth::guard('web')->id(), $key, $this->section);
        $this->resetFilters();
        $this->status = 'active';
        $this->period = $criteria['period'];
        $this->purchase = $criteria['purchase'];
        $this->registeredFrom = $criteria['registeredFrom'] ?? '';
        $this->registeredUntil = $criteria['registeredUntil'] ?? '';
        $this->advancedConditions = $criteria['advancedConditions'];
    }

    public function exportDirectory(string $format): ?StreamedResponse
    {
        abort_unless(in_array($this->section, ['customers', 'resellers', 'contacts'], true), 404);
        $this->resetErrorBag('export');
        try {
            $file = app(ExportCrmDirectory::class)->handle((int) Auth::guard('web')->id(), $this->section, $this->directoryFilters(), $format);
        } catch (ValidationException $exception) {
            $this->addError('export', $exception->errors()['export'][0] ?? $exception->errors()['provider'][0] ?? 'نوع خروجی یا معیارهای گزارش معتبر نیست.');

            return null;
        } catch (QueryException|\JsonException) {
            Log::warning('CRM export unavailable', ['section' => $this->section]);
            $this->addError('export', 'دریافت خروجی ممکن نشد؛ دوباره تلاش کنید.');

            return null;
        }

        return response()->streamDownload(static function () use ($file): void {
            echo $file['content'];
        }, $file['filename'], [
            'Content-Type' => $file['mime'],
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function createSavedFilter(): void
    {
        $this->savePreset(false);
    }

    public function updateSavedFilter(): void
    {
        $this->savePreset(true);
    }

    public function updatedSavedFilterId(string $value): void
    {
        $this->savedFilterMessage = '';
        $this->savedFilterName = '';
        $this->resetErrorBag('savedFilter');

        if ($value === '') {
            return;
        }

        try {
            $preset = app(ManageCrmSavedFilters::class)->load(
                (int) Auth::guard('web')->id(),
                $this->selectedPresetId(),
                $this->section,
            );
            // Selecting a preset loads its name only; applying its criteria is explicit.
            $this->savedFilterName = $preset['name'];
        } catch (ValidationException $exception) {
            $this->savedFilterId = '';
            $this->addError('savedFilter', $exception->errors()['preset'][0] ?? 'فیلتر انتخاب‌شده معتبر نیست.');
        } catch (QueryException|\JsonException) {
            $this->savedFilterId = '';
            Log::warning('CRM saved filter selection unavailable');
            $this->addError('savedFilter', 'بارگذاری فیلتر انتخاب‌شده ممکن نشد؛ دوباره تلاش کنید.');
        }
    }

    private function savePreset(bool $update): void
    {
        $this->runPresetAction(function (ManageCrmSavedFilters $manager, int $actorId) use ($update): void {
            $id = $manager->save($actorId, $this->savedFilterName, $this->directoryFilters(), $update ? $this->selectedPresetId() : null, $this->section);
            $this->savedFilterId = (string) $id;
            $this->savedFilterName = trim($this->savedFilterName);
            $this->savedFilterMessage = 'فیلتر ذخیره شد.';
        });
    }

    public function applySavedFilter(): void
    {
        $this->runPresetAction(function (ManageCrmSavedFilters $manager, int $actorId): void {
            $preset = $manager->load($actorId, $this->selectedPresetId(), $this->section);
            $criteria = $preset['criteria'];
            $this->period = (string) $criteria['period'];
            $this->from = (string) ($criteria['from'] ?? '');
            $this->until = (string) ($criteria['until'] ?? '');
            $this->registeredFrom = (string) ($criteria['registeredFrom'] ?? '');
            $this->registeredUntil = (string) ($criteria['registeredUntil'] ?? '');
            $this->status = (string) $criteria['status'];
            $this->telegram = (string) $criteria['telegram'];
            $this->purchase = (string) $criteria['purchase'];
            $this->segment = (string) $criteria['segment'];
            $this->advancedMode = (string) $criteria['advancedMode'];
            $this->advancedConditions = $criteria['advancedConditions'];
            $this->sortBy = ['column' => (string) $criteria['sort'], 'direction' => (string) $criteria['direction']];
            $this->search = '';
            $this->savedFilterName = $preset['name'];
            $this->savedFilterMessage = 'فیلتر اعمال شد.';
            $this->resetPage();
        });
    }

    public function deleteSavedFilter(): void
    {
        $this->runPresetAction(function (ManageCrmSavedFilters $manager, int $actorId): void {
            $manager->delete($actorId, $this->selectedPresetId(), $this->section);
            $this->reset(['savedFilterId', 'savedFilterName']);
            $this->savedFilterMessage = 'فیلتر ذخیره‌شده حذف شد.';
        });
    }

    private function selectedPresetId(): int
    {
        if (! ctype_digit($this->savedFilterId) || strlen($this->savedFilterId) > 18 || (int) $this->savedFilterId < 1) {
            throw ValidationException::withMessages(['preset' => 'ابتدا یک فیلتر انتخاب کنید.']);
        }

        return (int) $this->savedFilterId;
    }

    private function clearStalePresetSelection(int $actorId): void
    {
        if ($this->savedFilterId === '') {
            return;
        }

        try {
            app(ManageCrmSavedFilters::class)->load($actorId, $this->selectedPresetId(), $this->section);
        } catch (ValidationException) {
            $this->reset(['savedFilterId', 'savedFilterName']);
        } catch (QueryException|\JsonException) {
            // Keep the selection when its current state cannot be verified.
        }
    }

    private function runPresetAction(callable $action): void
    {
        abort_unless(in_array($this->section, ['customers', 'resellers'], true), 404);
        $actorId = (int) Auth::guard('web')->id();
        $this->savedFilterMessage = '';
        $this->resetErrorBag('savedFilter');
        try {
            $action(app(ManageCrmSavedFilters::class), $actorId);
        } catch (ValidationException $exception) {
            $this->clearStalePresetSelection($actorId);
            $this->addError('savedFilter', $exception->errors()['preset'][0] ?? 'نام یا معیارهای فیلتر معتبر نیست.');
        } catch (QueryException|\JsonException) {
            Log::warning('CRM saved filter action unavailable');
            $this->addError('savedFilter', 'عملیات انجام نشد؛ دوباره تلاش کنید.');
        }
    }

    /** @return array<string, mixed> */
    private function directoryFilters(): array
    {
        return [
            'period' => $this->period,
            'from' => $this->period === 'custom' ? ($this->from ?: null) : null,
            'until' => $this->period === 'custom' ? ($this->until ?: null) : null,
            'registeredFrom' => $this->registeredFrom ?: null,
            'registeredUntil' => $this->registeredUntil ?: null,
            'search' => $this->search,
            'status' => $this->status,
            'telegram' => $this->telegram,
            'purchase' => $this->purchase,
            'phone' => $this->phone,
            'groupContacts' => $this->groupContacts,
            'reseller' => $this->reseller ?: null,
            'product' => $this->product,
            'orderStatus' => $this->orderStatus,
            'segment' => $this->segment,
            'advancedMode' => $this->advancedMode,
            'advancedConditions' => $this->advancedConditions,
            'sort' => $this->sortBy['column'] ?? '',
            'direction' => $this->sortBy['direction'] ?? '',
            'page' => $this->getPage(),
        ];
    }

    public function render(): View
    {
        $this->salesChart = [];
        $this->registrationsChart = [];
        $savedFilters = null;
        if (in_array($this->section, ['customers', 'resellers'], true)) {
            try {
                $savedFilters = app(ManageCrmSavedFilters::class)->list((int) Auth::guard('web')->id(), $this->section);
            } catch (QueryException) {
                Log::warning('CRM saved filter list unavailable');
            }
        }
        try {
            $data = app(ReadCrmDirectory::class)->handle((int) Auth::guard('web')->id(), $this->section, $this->directoryFilters(), in_array($this->section, ['customers', 'resellers'], true) && $this->opportunitiesOpen);
        } catch (ValidationException $exception) {
            return view('crm.shell', ['data' => null, 'readFailed' => false, 'providerReadFailed' => isset($exception->errors()['provider']), 'savedFilters' => $savedFilters]);
        } catch (QueryException) {
            // Do not log SQL bindings containing customer search terms or contacts.
            Log::warning('CRM read failed', ['section' => $this->section]);

            return view('crm.shell', ['data' => null, 'readFailed' => true, 'savedFilters' => $savedFilters]);
        }

        if ($this->section === 'dashboard') {
            $this->setTrendCharts($data['trend']);
        }

        return view('crm.shell', ['data' => $data, 'savedFilters' => $savedFilters]);
    }

    /** @param  list<array{date:string,revenueRials:int,registrations:int,directRegistrations:int,resellerRegistrations:int}> $trend */
    private function setTrendCharts(array $trend): void
    {
        if ($trend === []) {
            return;
        }

        $labels = array_map(static fn (array $point): string => PersianCalendar::date($point['date']), $trend);
        $options = [
            'responsive' => true,
            'maintainAspectRatio' => false,
            'animation' => false,
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'plugins' => [
                'legend' => ['rtl' => true, 'textDirection' => 'rtl', 'position' => 'bottom'],
                'tooltip' => ['rtl' => true, 'textDirection' => 'rtl'],
            ],
            'scales' => [
                'x' => ['grid' => ['display' => false], 'ticks' => ['maxRotation' => 0, 'autoSkip' => true]],
                'y' => ['beginAtZero' => true, 'position' => 'right', 'grid' => ['color' => '#E5EAF0']],
            ],
        ];

        $salesOptions = $options;
        $salesOptions['plugins']['legend']['display'] = false;
        $this->salesChart = [
            'type' => 'line',
            'data' => [
                'labels' => $labels,
                'datasets' => [[
                    'label' => 'خرید تسویه‌شده (تومان)',
                    'data' => array_map(static fn (array $point): float => $point['revenueRials'] / 10, $trend),
                    'borderColor' => '#0F766E',
                    'backgroundColor' => 'rgba(20, 184, 166, 0.14)',
                    'fill' => true,
                    'borderWidth' => 2,
                    'pointRadius' => 3,
                    'tension' => 0.25,
                ]],
            ],
            'options' => $salesOptions,
        ];

        $options['scales']['y']['ticks'] = ['precision' => 0];
        $this->registrationsChart = [
            'type' => 'bar',
            'data' => [
                'labels' => $labels,
                'datasets' => [
                    ['label' => 'مشتریان مستقیم', 'data' => array_column($trend, 'directRegistrations'), 'backgroundColor' => '#60A5FA', 'borderRadius' => 4],
                    ['label' => 'نمایندگان', 'data' => array_column($trend, 'resellerRegistrations'), 'backgroundColor' => '#A78BFA', 'borderRadius' => 4],
                ],
            ],
            'options' => $options,
        ];
    }
}
