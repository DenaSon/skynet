<div class="min-h-dvh">
    @php
        $titles = ['dashboard' => 'داشبورد', 'analytics' => 'تحلیل و آمار', 'customers' => 'مشتریان مستقیم', 'resellers' => 'نمایندگان', 'contacts' => 'مشتریان نمایندگان'];
        $icons = ['dashboard' => 'o-squares-2x2', 'analytics' => 'o-chart-bar', 'customers' => 'o-users', 'resellers' => 'o-user-group', 'contacts' => 'o-identification'];
        $periods = ['today' => 'امروز', 'yesterday' => 'دیروز', '7' => '۷ روز اخیر', '30' => '۳۰ روز اخیر', 'all' => 'از ابتدا', 'custom' => 'بازه دلخواه'];
        $options = static fn (array $items) => collect($items)->map(fn ($name, $id) => ['id' => (string) $id, 'name' => $name])->values()->all();
        $yesNo = $options(['all' => 'همه', 'yes' => 'دارد', 'no' => 'ندارد']);
        $dateConfig = ['dateFormat' => 'Y-m-d', 'altInput' => false, 'locale' => 'fa', 'disableMobile' => true];
        $conditionCount = count($advancedConditions);
        $fields = [
            'orders' => 'تعداد خرید معتبر در بازه گزارش',
            'transactions' => 'تعداد تراکنش تسویه در بازه گزارش',
            'revenue' => 'مبلغ خرید تسویه‌شده در بازه (تومان)',
            'wallet' => 'مانده فعلی کیف پول (تومان)',
            'wallet_known' => 'وجود رکورد کیف پول',
            'active' => 'فعال بودن حساب',
            'telegram' => 'اتصال تلگرام',
            'trial' => 'شاهد فعال‌سازی تست',
            'trial_state' => 'وضعیت ثبت‌شده تست',
            'trial_end_reason' => 'علت ثبت‌شده پایان تست',
            'trial_activated_date' => 'تاریخ فعال‌سازی تست (میلادی)',
            'trial_ended_date' => 'تاریخ پایان تست (میلادی)',
            'trial_ended_days' => 'روزهای گذشته از پایان تست',
            'sales_bot_status' => 'وضعیت دسترسی بات فروش',
            'interaction_count' => 'تعداد تعاملات ثبت‌شده بات فروش',
            'seen' => 'شاهد تعامل با بات فروش',
            'last_seen' => 'تاریخ آخرین تعامل بات فروش (میلادی)',
            'first_purchase' => 'تاریخ اولین خرید معتبر (میلادی)',
            'last_purchase' => 'تاریخ آخرین خرید معتبر (میلادی)',
            'last_purchase_days' => 'روزهای گذشته از آخرین خرید معتبر',
            'pending_order' => 'دارای سفارش در انتظار پرداخت',
            'purchased_gb' => 'حجم خریداری‌شده در بازه گزارش (گیگابایت)',
            'average_purchase' => 'میانگین مبلغ هر خرید در بازه (تومان)',
            'first_purchase_days' => 'فاصله عضویت تا اولین خرید (روز)',
            'last_seen_days' => 'روزهای گذشته از آخرین تعامل بات فروش',
            'service_count' => 'تعداد سرویس خریداری‌شده ثبت‌شده',
            'service_active_count' => 'تعداد سرویس با ثبت فعال محلی',
            'service_review_count' => 'تعداد سرویس نیازمند بررسی',
            'rw_status' => 'وضعیت واقعی اشتراک',
            'rw_days_left' => 'روزهای باقی‌مانده اشتراک',
            'rw_remaining_mb' => 'حجم باقی‌مانده اشتراک (مگابایت)',
            'rw_has_active' => 'دارای اشتراک خریداری‌شده فعال',
            'rw_active_count' => 'تعداد اشتراک‌های فعال تأییدشده',
            'rw_expired_count' => 'تعداد اشتراک‌های منقضی‌شده تأییدشده',
        ];
        if ($section === 'resellers') {
            $fields = array_diff_key($fields, array_flip(['telegram', 'trial', 'trial_state', 'trial_end_reason', 'trial_activated_date', 'trial_ended_date', 'trial_ended_days', 'sales_bot_status', 'interaction_count', 'seen', 'last_seen', 'first_purchase_days', 'last_seen_days', 'pending_order', 'last_purchase_days', 'rw_has_active', 'rw_active_count', 'rw_expired_count']));
            $fields += [
                'registered_date' => 'تاریخ عضویت حساب (میلادی)',
                'last_purchase_days' => 'روزهای گذشته از آخرین خرید نمایندگی',
                'phones' => 'تعداد شماره یکتای مشتریان در بازه',
                'name_only' => 'تعداد رکورد نام بدون شماره در بازه',
                'purchased_phones' => 'تعداد شماره دارای خرید معتبر در بازه',
                'purchased_name_only' => 'تعداد رکورد نام بدون شماره دارای خرید در بازه',
                'sales_rank' => 'رتبه فروش در بازه گزارش',
                'performance_rank' => 'رتبه عملکرد (۳۰ روز کامل گذشته)',
                'performance_tier' => 'سطح عملکرد',
                'performance_state' => 'وضعیت ارزیابی عملکرد',
                'growth_percent' => 'رشد خرید نمایندگی (درصد، ۳۰ روز کامل)',
                'performance_purchases' => 'تعداد خرید معتبر نمایندگی (۳۰ روز کامل گذشته)',
            ];
        }
        $money = static fn ($rials) => \App\Support\PersianCalendar::number(number_format($rials / 10, $rials % 10 === 0 ? 0 : 1)).' تومان';
    @endphp

    @include('crm.topbar')

    <div class="mx-auto grid max-w-screen-2xl gap-5 px-4 py-6 sm:px-6 lg:grid-cols-[15rem_minmax(0,1fr)]">
        @include('crm.navigation')

        <main class="min-w-0 space-y-5">
            <x-header :title="$titles[$section]" subtitle="پنل مدیریت مشتریان" separator />

            @if (in_array($section, ['customers', 'resellers'], true))
                @include('crm.sales-opportunities')
            @endif
            @if ($section === 'customers')
                @include('crm.customer-segments')
            @endif

            <x-card class="border border-base-300">
                <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
                    <h2 class="text-sm font-semibold text-dg-navy">فیلترهای گزارش</h2>
                    <div class="flex flex-wrap items-center gap-2">
                        @if (in_array($section, ['customers', 'resellers'], true))
                            <x-button label="فیلتر پیشرفته" icon="o-adjustments-horizontal" wire:click="$set('advancedFiltersOpen', true)" class="btn-outline btn-sm" />
                            <x-button label="فیلترهای ذخیره‌شده" icon="o-bookmark" wire:click="$set('savedFiltersOpen', true)" class="btn-outline btn-sm" />
                        @endif
                        <x-button label="پاک‌کردن فیلترها" icon="o-arrow-path" wire:click="resetFilters" class="btn-ghost btn-sm text-primary" />
                    </div>
                </div>
                <div class="mb-4 space-y-3">
                    <div class="overflow-x-auto pb-1">
                        <x-group label="{{ $section === 'contacts' ? 'بازه تاریخ سفارش' : 'بازه گزارش' }}" :options="$options($periods)" wire:model.live="period" class="btn-sm whitespace-nowrap" />
                    </div>
                </div>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    @if ($period === 'custom')
                        <div>
                            <x-datepicker label="از تاریخ (میلادی)" wire:model.live="from" :config="$dateConfig" icon="o-calendar" clearable />
                            @if ($from !== '')
                                <p class="mt-1 text-xs text-base-content/70" dir="rtl">شمسی: <bdi dir="ltr">{{ \App\Support\PersianCalendar::date($from) }}</bdi></p>
                            @endif
                        </div>
                        <div>
                            <x-datepicker label="تا تاریخ (میلادی)" wire:model.live="until" :config="$dateConfig" icon="o-calendar" clearable />
                            @if ($until !== '')
                                <p class="mt-1 text-xs text-base-content/70" dir="rtl">شمسی: <bdi dir="ltr">{{ \App\Support\PersianCalendar::date($until) }}</bdi></p>
                            @endif
                        </div>
                    @endif
                    @if ($section !== 'dashboard')
                        <x-input label="جست‌وجو" icon="o-magnifying-glass" wire:model.live.debounce.400ms="search" maxlength="80" clearable />
                    @endif
                    @if (in_array($section, ['customers', 'resellers']))
                        <x-select label="وضعیت حساب" :options="$options(['all' => 'همه', 'active' => 'فعال', 'inactive' => 'غیرفعال'])" wire:model.live="status" />
                    @endif
                    @if ($section === 'customers')
                        <x-select label="اتصال تلگرام" :options="$options(['all' => 'همه', 'linked' => 'متصل', 'unlinked' => 'متصل نیست'])" wire:model.live="telegram" />
                        <x-select label="سابقه خرید معتبر" :options="$yesNo" wire:model.live="purchase" />
                        <div>
                            <x-datepicker label="عضویت از تاریخ (میلادی)" wire:model.live="registeredFrom" :config="$dateConfig" icon="o-calendar" clearable />
                            @if ($registeredFrom !== '')
                                <p class="mt-1 text-xs text-base-content/70" dir="rtl">شمسی: <bdi dir="ltr">{{ \App\Support\PersianCalendar::date($registeredFrom) }}</bdi></p>
                            @endif
                        </div>
                        <div>
                            <x-datepicker label="عضویت تا تاریخ (میلادی)" wire:model.live="registeredUntil" :config="$dateConfig" icon="o-calendar" clearable />
                            @if ($registeredUntil !== '')
                                <p class="mt-1 text-xs text-base-content/70" dir="rtl">شمسی: <bdi dir="ltr">{{ \App\Support\PersianCalendar::date($registeredUntil) }}</bdi></p>
                            @endif
                        </div>
                    @elseif ($section === 'contacts')
                        <x-input label="شناسه نماینده" type="number" min="1" wire:model.live.debounce.400ms="reseller" />
                        <x-input label="محصول" wire:model.live.debounce.400ms="product" maxlength="80" />
                        <x-checkbox label="گروه‌بندی بر اساس شماره تماس هر نماینده" wire:model.live="groupContacts" />
                        <x-select label="شماره تماس" :options="$yesNo" wire:model.live="phone" />
                        <x-select label="خرید تسویه‌شده" :options="$yesNo" wire:model.live="purchase" />
                        <x-select label="وضعیت سفارش" :options="$options(['all' => 'همه', 'pending_payment' => 'در انتظار پرداخت', 'paid' => 'پرداخت‌شده', 'fulfilled' => 'تکمیل‌شده', 'refunded' => 'برگشت‌خورده', 'cancelled' => 'لغوشده'])" wire:model.live="orderStatus" />
                    @endif
                </div>
                @if (in_array($section, ['customers', 'resellers'], true) && $conditionCount > 0)
                    <div class="mt-4 flex flex-wrap items-center gap-2 border-t border-base-300 pt-3">
                        <x-badge :value="\App\Support\PersianCalendar::number((string) $conditionCount).' شرط پیشرفته'" class="badge-soft badge-primary" />
                        <x-badge :value="$advancedMode === 'or' ? 'حداقل یک شرط' : 'همه شرط‌ها'" class="badge-ghost" />
                        @foreach (array_slice($advancedConditions, 0, 5) as $condition)
                            @php($field = data_get($condition, 'field'))
                            @if (is_string($field) && isset($fields[$field]))
                                <x-badge :value="$fields[$field]" class="badge-ghost h-auto py-1 whitespace-normal" />
                            @endif
                        @endforeach
                        @if (isset($data['providerObservedAt']))
                            <x-badge :value="'زمان مشاهده اشتراک: '.\App\Support\PersianCalendar::number(\Illuminate\Support\Carbon::createFromTimestamp($data['providerObservedAt'], 'Asia/Tehran')->format('H:i:s'))" class="badge-ghost" />
                        @endif
                    </div>
                @endif
                @if (in_array($section, ['customers', 'resellers'], true) && $savedFilterMessage !== '')
                    <p class="mt-3 text-sm text-success" role="status">{{ $savedFilterMessage }}</p>
                @endif
                <div wire:loading.delay class="mt-3 text-sm text-base-content/60" role="status">در حال دریافت اطلاعات...</div>
            </x-card>

            @if (in_array($section, ['customers', 'resellers', 'contacts'], true))
                <x-card class="border border-base-300">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2 class="text-sm font-semibold text-dg-navy">خروجی نتایج فیلترشده</h2>
                            <p class="mt-1 text-xs text-base-content/70">تمام نتایج تا ۲٬۰۰۰ ردیف؛ شماره تماس و نام مشتریان نمایندگان در فایل قرار نمی‌گیرد.</p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @if ($section === 'customers')
                                <x-button label="پیش‌نمایش کمپین" icon="o-chat-bubble-left-right" wire:click="$set('campaignPreviewOpen', true)" :disabled="$data === null" class="btn-outline btn-sm" />
                            @endif
                            @foreach (['csv' => 'CSV', 'json' => 'JSON', 'md' => 'Markdown'] as $format => $label)
                                <x-button :label="$label" icon="o-arrow-down-tray" wire:click="exportDirectory('{{ $format }}')" wire:loading.attr="disabled" :disabled="$data === null" class="btn-outline btn-sm" />
                            @endforeach
                        </div>
                    </div>
                    @error('export')
                        <p class="mt-2 text-sm text-error" role="alert">{{ $message }}</p>
                    @enderror
                </x-card>
            @endif

            @if ($data === null)
                <x-alert icon="o-exclamation-triangle" class="alert-warning">{{ ($providerReadFailed ?? false) ? 'دریافت اطلاعات اشتراک ممکن نشد؛ کمی بعد دوباره تلاش کنید یا فیلتر اشتراک را حذف کنید.' : (($readFailed ?? false) ? 'دریافت اطلاعات ممکن نشد؛ دوباره تلاش کنید.' : 'بازه زمانی یا فیلتر انتخاب‌شده معتبر نیست.') }}</x-alert>
            @elseif ($section === 'dashboard')
                @include('crm.overview', ['data' => $data, 'money' => $money])
            @elseif ($section === 'contacts')
                @include($groupContacts ? 'crm.grouped-contacts' : 'crm.contacts', ['rows' => $data['rows']])
            @else
                @include('crm.accounts', ['rows' => $data['rows'], 'money' => $money, 'resellers' => $section === 'resellers'])
            @endif
        </main>
    </div>
    @if (in_array($section, ['customers', 'resellers'], true))
        <x-drawer wire:model="advancedFiltersOpen" id="crm-advanced-drawer" title="فیلتر پیشرفته" subtitle="تغییرات بلافاصله اعمال می‌شوند." separator with-close-button close-on-escape class="w-full max-w-xl">
            @include('crm.advanced-filters')
            <x-slot:actions>
                <x-button label="مشاهده نتایج" icon="o-check" wire:click="$set('advancedFiltersOpen', false)" class="btn-primary" />
            </x-slot:actions>
        </x-drawer>
        <x-modal wire:model="savedFiltersOpen" title="مدیریت فیلترها" box-class="max-w-2xl" separator>
            @include('crm.saved-filters')
        </x-modal>
    @endif
    @if ($section === 'customers')
        <x-modal wire:model="campaignPreviewOpen" title="پیش‌نمایش کمپین" box-class="max-w-xl" separator>
            <form wire:submit="previewCampaign" class="space-y-4">
                <p class="text-sm text-base-content/70">پیش‌نمایش، آزمون داخلی و زمان‌بندی آزمایشی به مشتریان پیام نمی‌فرستند.</p>
                @if ($progress = $this->lastCampaign)
                    <div class="space-y-2 rounded-lg border border-base-300 p-3" role="status" @if ($progress['pending']) wire:poll.5s.visible @endif>
                        <p class="font-semibold">آخرین ارسال گروهی · {{ $progress['stopped'] ? 'متوقف شد' : ($progress['pending'] ? 'در حال ارسال' : 'پایان یافت') }}</p>
                        <progress class="progress progress-primary w-full" value="{{ $progress['total'] - $progress['pending'] }}" max="{{ $progress['total'] }}"></progress>
                        <p class="text-sm">کل: {{ \App\Support\PersianCalendar::number((string) $progress['total']) }} · موفق: {{ \App\Support\PersianCalendar::number((string) $progress['sent']) }} · باقی‌مانده: {{ \App\Support\PersianCalendar::number((string) $progress['pending']) }}</p>
                        <p class="text-sm">ناموفق: {{ \App\Support\PersianCalendar::number((string) $progress['failed']) }} · مسدود: {{ \App\Support\PersianCalendar::number((string) $progress['blocked']) }} · نامشخص: {{ \App\Support\PersianCalendar::number((string) $progress['unknown']) }} · لغوشده: {{ \App\Support\PersianCalendar::number((string) $progress['cancelled']) }}</p>
                        @if ($progress['pending'] && ! $progress['stopped'])
                            <x-button type="button" class="btn-error btn-outline btn-sm" label="توقف ارسال" wire:click="stopCampaign({{ $progress['id'] }})" wire:confirm="ارسال‌های باقی‌مانده لغو شوند؟ پیام‌هایی که ارسالشان آغاز شده ممکن است تحویل شوند." />
                        @endif
                    </div>
                @endif
                <x-select label="گیرندگان" :options="$options(['filtered' => 'نتایج فیلترشده مشتریان', 'all' => 'همه مشتریان و نمایندگان بات فروش'])" wire:model="campaignAudience" />
                <x-textarea label="متن پیام" wire:model="campaignText" maxlength="4096" rows="4" />
                <x-select label="دکمه پیام (اختیاری)" :options="$options(['none' => 'بدون دکمه', 'buy_service' => 'خرید سرویس'])" wire:model="campaignAction" />
                @if ((int) auth('web')->id() === \App\Interfaces\Telegram\Notifications\CrmPrivateCampaignPilot::OWNER_ID)
                    <div class="space-y-2 rounded-lg border border-base-300 p-3">
                        <p class="text-sm">متن و دکمه انتخابی همین حالا فقط به تلگرام خودت ارسال می‌شود.</p>
                        <x-button type="button" label="ارسال یک پیام آزمایشی به خودم" wire:click="sendPrivateCampaignPilot"
                            wire:confirm="این پیام فقط به تلگرام خودت ارسال شود؟" class="btn-outline btn-sm" wire:loading.attr="disabled" :disabled="$pilotPending" />
                        @if ($campaignPilotNotice !== '')
                            <p class="text-sm" role="status" @if ($pilotPending) wire:poll.3s.visible="refreshPilotStatus" @endif>{{ $campaignPilotNotice }}</p>
                        @endif
                    </div>
                @endif
                <details class="space-y-2 rounded-lg border border-base-300 p-3">
                    <summary class="cursor-pointer">زمان‌بندی آزمایشی (اختیاری)</summary>
                    <x-select label="موعد نمونه" :options="$options(['none' => 'بدون زمان‌بندی', 'now' => 'همین حالا', 'in_24h' => '۲۴ ساعت دیگر', 'stopped' => 'متوقف'])" wire:model="campaignSchedule" />
                    <x-select label="حداقل فاصله بین پیام‌ها" :options="$options(['1' => '۱ روز', '3' => '۳ روز', '7' => '۷ روز'])" wire:model="campaignCooldownDays" />
                    <p class="text-xs text-base-content/70">فقط روی سابقهٔ ساختگی امتحان می‌شود و هیچ برنامه‌ای ذخیره نمی‌شود.</p>
                </details>
                <x-button type="submit" label="محاسبه و پیش‌نمایش" class="btn-primary btn-sm" wire:loading.attr="disabled" />
                @error('campaignPreview')
                    <p class="text-sm text-error" role="alert">{{ $message }}</p>
                @enderror
                @if ($campaignPreview !== null)
                    <div class="space-y-2 rounded-lg border border-base-300 p-3" role="status">
                        <p class="font-semibold">{{ $campaignPreview['audience'] === 'all' ? 'همه مشتریان و نمایندگان · بدون اعمال فیلتر' : 'مشتریان فیلترشده' }}</p>
                        <p>زمان تقریبی: {{ \App\Support\PersianCalendar::number((string) ceil($campaignPreview['eligible'] / \App\Interfaces\Telegram\Notifications\CrmCampaign::RATE)) }} ثانیه</p>
                        <p>کل نتایج: {{ \App\Support\PersianCalendar::number((string) $campaignPreview['total']) }}</p>
                        <p>تماس معتبر بات فروش: {{ \App\Support\PersianCalendar::number((string) $campaignPreview['eligible']) }}</p>
                        <p>غیرفعال: {{ \App\Support\PersianCalendar::number((string) $campaignPreview['inactive']) }} | بدون تماس معتبر: {{ \App\Support\PersianCalendar::number((string) $campaignPreview['unreachable']) }}</p>
                        <p class="text-xs text-base-content/70">تماس معتبر به معنی رضایت تبلیغاتی نیست.</p>
                        <p class="whitespace-pre-wrap break-words">{{ $campaignPreview['text'] }}</p>
                        @if (($campaignPreview['actionLabel'] ?? null) !== null)
                            <x-button type="button" :label="$campaignPreview['actionLabel']" class="btn-success btn-sm" aria-label="دکمهٔ پیش‌نمایش: خرید سرویس" disabled />
                            <p class="text-xs text-base-content/70">در بات، این دکمه صفحه انتخاب پلن را باز می‌کند و خرید انجام نمی‌دهد.</p>
                        @endif
                    </div>
                    <x-button type="button" label="آزمون داخلی بدون ارسال" wire:click="simulateCampaignPreview" wire:loading.attr="disabled" class="btn-outline btn-sm" />
                    @if ($campaignPreview['eligible'] > 0 && $campaignPreview['schedule'] === null && ! ($progress['pending'] ?? false))
                        @php($recipientCount = \App\Support\PersianCalendar::number((string) $campaignPreview['eligible']))
                        <x-button type="button" class="btn-primary btn-sm" label="تأیید ارسال به {{ $recipientCount }} نفر"
                            wire:key="send-{{ $campaignPreview['nonce'] }}" wire:click="confirmCampaign" wire:loading.attr="disabled"
                            wire:confirm="پیام پیش‌نمایش به {{ $recipientCount }} نفر از {{ $campaignPreview['audience'] === 'all' ? 'همه مشتریان و نمایندگان' : 'مشتریان فیلترشده' }} ارسال شود؟" />
                    @elseif ($campaignPreview['eligible'] === 0)
                        <p class="text-sm">گیرنده معتبری برای ارسال وجود ندارد.</p>
                    @endif
                    @if ($campaignSimulated)
                        <p class="text-sm text-success" role="status">آزمون پیش‌نمایش انجام شد؛ هیچ پیامی ارسال نشد.</p>
                        @if ($scheduleSample = $this->campaignScheduleSample)
                            <div class="space-y-1 rounded-lg border border-base-300 p-3" aria-label="نتیجهٔ زمان‌بندی آزمایشی">
                                <p class="font-semibold">نتیجهٔ زمان‌بندی با دادهٔ ساختگی</p>
                                @if ($scheduleSample['state'] === 'stopped')
                                    <p>سناریو متوقف است؛ هیچ مخاطبی انتخاب نمی‌شود.</p>
                                @else
                                    <p>{{ $scheduleSample['state'] === 'not_due' ? 'موعد فرضی هنوز نرسیده است.' : 'موعد فرضی رسیده است.' }}</p>
                                    <p>در موعد فرضی: {{ \App\Support\PersianCalendar::number((string) $scheduleSample['eligible']) }} نفر خارج از محدودیت تکرار، {{ \App\Support\PersianCalendar::number((string) $scheduleSample['coolingDown']) }} نفر در محدودیت تکرار</p>
                                @endif
                            </div>
                        @endif
                        @if ($sampleReport = $this->campaignAttributionSample)
                            <div class="space-y-1 rounded-lg border border-base-300 p-3" aria-label="نمونهٔ گزارش کمپین">
                                <p class="font-semibold">نمونهٔ گزارش کمپین با دادهٔ ساختگی</p>
                                <p>مخاطبان نمونه: {{ \App\Support\PersianCalendar::number((string) $sampleReport['total']) }}</p>
                                <p>ارسال تأییدشده: {{ \App\Support\PersianCalendar::number((string) $sampleReport['delivered']) }} | در صف: {{ \App\Support\PersianCalendar::number((string) $sampleReport['queued']) }} | ناموفق: {{ \App\Support\PersianCalendar::number((string) $sampleReport['failed']) }} | نامشخص: {{ \App\Support\PersianCalendar::number((string) $sampleReport['unknown']) }}</p>
                                <p>افراد کلیک‌کننده: {{ \App\Support\PersianCalendar::number((string) $sampleReport['clicked']) }} | خریداران منتسب: {{ \App\Support\PersianCalendar::number((string) $sampleReport['converted']) }}</p>
                                <p class="text-xs text-base-content/70">بازهٔ انتساب: {{ \App\Support\PersianCalendar::number((string) \App\Modules\Identity\Application\SummarizeCrmCampaignAttribution::WINDOW_DAYS) }} روز پس از ارسال. خرید پس از کلیک شمرده می‌شود؛ این گزارش اثر علّی پیام را ثابت نمی‌کند.</p>
                            </div>
                        @endif
                    @endif
                @endif
            </form>
        </x-modal>
    @endif
</div>
