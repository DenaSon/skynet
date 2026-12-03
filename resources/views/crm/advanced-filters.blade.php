<div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <h2 class="text-sm font-semibold text-dg-navy">فیلتر پیشرفته</h2>
            <p class="mt-1 text-xs text-base-content/70">حداکثر ۵ شرط؛ در کنار فیلترهای بالا اعمال می‌شود.</p>
        </div>
        <x-button label="افزودن شرط" icon="o-plus" wire:click="addAdvancedCondition" class="btn-primary btn-sm" :disabled="count($advancedConditions) >= 5" />
    </div>
    @if ($advancedConditions !== [])
        <x-group label="ترکیب شرط‌ها" :options="$options(['and' => 'همه شرط‌ها (و)', 'or' => 'حداقل یک شرط (یا)'])" wire:model.live="advancedMode" class="btn-sm" />
        @foreach (array_slice($advancedConditions, 0, 5, true) as $index => $condition)
            @php
                $field = data_get($condition, 'field');
                $binary = in_array($field, ['active', 'telegram', 'wallet_known', 'trial', 'seen', 'pending_order', 'rw_has_active'], true);
                $dateField = in_array($field, ['last_seen', 'first_purchase', 'last_purchase', 'registered_date', 'trial_activated_date', 'trial_ended_date'], true);
                $categorical = in_array($field, ['rw_status', 'performance_tier', 'performance_state', 'trial_state', 'trial_end_reason', 'sales_bot_status'], true);
                $minValue = match ($field) { 'wallet' => -1000000000000, 'growth_percent' => -100, default => 0 };
                $between = data_get($condition, 'operator') === 'between';
                $operators = $binary || $categorical ? ['eq' => 'برابر'] : ($dateField
                    ? ['eq' => 'در تاریخ', 'neq' => 'غیر از تاریخ', 'gt' => 'بعد از تاریخ', 'gte' => 'از تاریخ', 'lt' => 'قبل از تاریخ', 'lte' => 'تا تاریخ', 'between' => 'بین دو تاریخ']
                    : ['eq' => 'برابر', 'neq' => 'نابرابر', 'gt' => 'بیشتر از', 'gte' => 'بیشتر یا برابر', 'lt' => 'کمتر از', 'lte' => 'کمتر یا برابر', 'between' => 'بین دو مقدار']);
            @endphp
            <div wire:key="advanced-condition-{{ $index }}-{{ count($advancedConditions) }}" class="grid items-end gap-3 rounded-xl bg-base-200/50 p-3 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-choices-offline label="معیار" :options="$options($fields)" wire:model.live="advancedConditions.{{ $index }}.field" single searchable values-as-string no-result-text="معیاری پیدا نشد." placeholder="انتخاب یا جست‌وجوی معیار" />
                </div>
                <x-select label="عملگر" :options="$options($operators)" wire:model.live="advancedConditions.{{ $index }}.operator" />
                @if ($binary)
                    <x-select label="مقدار" :options="$options(['1' => 'بله', '0' => 'خیر'])" wire:model.live="advancedConditions.{{ $index }}.value" />
                @elseif ($field === 'trial_state')
                    <x-select label="وضعیت" :options="$options(['none' => 'بدون درخواست ثبت‌شده', 'reserved' => 'درخواست ثبت‌شده', 'provisioning' => 'در حال فعال‌سازی', 'active' => 'فعال در سوابق داخلی', 'ended' => 'پایان‌یافته', 'failed' => 'ناموفق', 'needs_review' => 'نیازمند بررسی', 'unknown' => 'نامشخص'])" wire:model.live="advancedConditions.{{ $index }}.value" />
                @elseif ($field === 'trial_end_reason')
                    <x-select label="علت پایان" :options="$options(['traffic' => 'اتمام حجم', 'time' => 'اتمام زمان', 'unknown' => 'نامشخص'])" wire:model.live="advancedConditions.{{ $index }}.value" />
                @elseif ($field === 'sales_bot_status')
                    <x-select label="وضعیت دسترسی" :options="$options(['reachable' => 'در دسترس طبق آخرین شاهد', 'blocked' => 'مسدود', 'unknown' => 'نامشخص'])" wire:model.live="advancedConditions.{{ $index }}.value" />
                @elseif ($field === 'rw_status')
                    <x-select label="وضعیت" :options="$options(['ACTIVE' => 'فعال', 'EXPIRED' => 'منقضی', 'DISABLED' => 'غیرفعال', 'LIMITED' => 'محدودشده'])" wire:model.live="advancedConditions.{{ $index }}.value" />
                @elseif ($field === 'performance_tier')
                    <x-select label="سطح" :options="$options(['diamond' => 'الماس', 'gold' => 'طلایی', 'silver' => 'نقره‌ای', 'bronze' => 'برنزی', 'ordinary' => 'عادی'])" wire:model.live="advancedConditions.{{ $index }}.value" />
                @elseif ($field === 'performance_state')
                    <x-select label="وضعیت ارزیابی" :options="$options(['ranked' => 'ارزیابی‌شده', 'evaluating' => 'در حال ارزیابی', 'inactive' => 'غیرفعال', 'unknown' => 'نامشخص'])" wire:model.live="advancedConditions.{{ $index }}.value" />
                @elseif ($dateField)
                    <div>
                        <x-datepicker :label="$between ? 'از تاریخ (میلادی)' : 'تاریخ (میلادی)'" wire:model.live="advancedConditions.{{ $index }}.value" :config="[...$dateConfig, 'static' => true]" icon="o-calendar" clearable />
                        @if (is_string(data_get($condition, 'value')) && data_get($condition, 'value') !== '')
                            <p class="mt-1 text-xs text-base-content/70">شمسی: <bdi dir="ltr">{{ \App\Support\PersianCalendar::date(data_get($condition, 'value')) }}</bdi></p>
                        @endif
                    </div>
                @else
                    <x-input :label="$between ? 'از مقدار' : 'مقدار'" type="number" step="1" :min="$minValue" wire:model.live.debounce.400ms="advancedConditions.{{ $index }}.value" />
                @endif
                @if ($between && $dateField)
                    <div>
                        <x-datepicker label="تا تاریخ (میلادی)" wire:model.live="advancedConditions.{{ $index }}.valueTo" :config="[...$dateConfig, 'static' => true]" icon="o-calendar" clearable />
                        @if (is_string(data_get($condition, 'valueTo')) && data_get($condition, 'valueTo') !== '')
                            <p class="mt-1 text-xs text-base-content/70">شمسی: <bdi dir="ltr">{{ \App\Support\PersianCalendar::date(data_get($condition, 'valueTo')) }}</bdi></p>
                        @endif
                    </div>
                @elseif ($between && ! $binary && ! $categorical)
                    <x-input label="تا مقدار" type="number" step="1" :min="$minValue" wire:model.live.debounce.400ms="advancedConditions.{{ $index }}.valueTo" />
                @endif
                <div class="sm:col-span-2 flex justify-end">
                    <x-button label="حذف شرط" icon="o-trash" wire:click="removeAdvancedCondition({{ (int) $index }})" class="btn-ghost btn-sm text-error" />
                </div>
            </div>
        @endforeach
        @if (array_intersect(array_column($advancedConditions, 'field'), ['trial_state', 'trial_end_reason', 'trial_activated_date', 'trial_ended_date', 'trial_ended_days', 'sales_bot_status', 'interaction_count']) !== [])
            <p class="text-xs text-base-content/70">وضعیت تست از سوابق داخلی است و مصرف واقعی یا اعتبار زنده را ثابت نمی‌کند. وضعیت بات فقط بر اساس آخرین شاهد حساب تلگرام متصل فعلی است و به معنای رضایت دریافت پیام نیست. تعداد تعاملات مستقل از بازه گزارش و فقط از آغاز ثبت رویدادهاست؛ نبود شواهد سراسری با صفر برابر نیست.</p>
        @endif
        @if (in_array('pending_order', array_column($advancedConditions, 'field'), true))
            <p class="text-xs text-base-content/70">سفارش در انتظار پرداخت مستقل از بازه گزارش است؛ وجود آن به معنی اقدام اخیر یا انصراف قطعی مشتری نیست.</p>
        @endif
        @if ($section === 'resellers')
            <p class="text-xs text-base-content/70">رتبه فروش در کل جامعه نمایندگان پیش از اعمال فیلتر محاسبه می‌شود. سطح، رتبه عملکرد و رشد بر اساس ارزیابی فعلی ۳۰ روز کامل گذشته‌اند. رشد نامشخص با صفر برابر نیست. شماره‌های یکتا و رکوردهای نام بدون شماره جدا هستند؛ این اعداد شمار دقیق اشخاص نیستند. مبلغ خرید نماینده از دناگیت، نه فروش خرده‌فروشی او.</p>
        @endif
        <p class="text-xs text-base-content/70">مانده کیف پول، تست، تعامل و سوابق سرویس مستقل از بازه گزارش‌اند. تاریخ اولین و آخرین خرید و فاصله‌های زمانی مستقل از بازه گزارش‌اند. نبود شواهد تعامل، خرید یا رکورد کیف پول در مقایسه تاریخ، فاصله یا میانگین به معنی صفر نیست. بازه شامل هر دو حد است.</p>
        @if (array_intersect(array_column($advancedConditions, 'field'), ['rw_status', 'rw_days_left', 'rw_remaining_mb', 'rw_has_active', 'rw_active_count', 'rw_expired_count']) !== [])
            <p class="text-xs text-base-content/70">اطلاعات اشتراک خریداری‌شده از سرویس‌دهنده، با اعتبار حداکثر دو دقیقه. تست رایگان در این فیلترها نیست؛ وضعیت فعال به معنی اتصال واقعی کاربر نیست.</p>
            @if (array_intersect(array_column($advancedConditions, 'field'), ['rw_status', 'rw_days_left', 'rw_remaining_mb']) !== [])
                <p class="text-xs text-base-content/70">هر شرط وضعیت، روز یا حجم، وجود حداقل یک سرویس منطبق را بررسی می‌کند. روز باقی‌مانده رو به بالا گرد می‌شود؛ حجم نامحدود با صفر برابر نیست.</p>
            @endif
            @if (array_intersect(array_column($advancedConditions, 'field'), ['rw_has_active', 'rw_active_count', 'rw_expired_count']) !== [])
                <p class="text-xs text-base-content/70">پاسخ منفی و تعداد دقیق فقط برای مشتریان دارای سوابق خرید اشتراک با وضعیت کاملاً تأییدشده است؛ اطلاعات ناقص یا مشتری فاقد سفارش خریداری‌شده، صفر محسوب نمی‌شود.</p>
            @endif
            @if (isset($data['providerObservedAt']))
                <p class="text-xs text-base-content/70">زمان مشاهده: {{ \App\Support\PersianCalendar::number(\Illuminate\Support\Carbon::createFromTimestamp($data['providerObservedAt'], 'Asia/Tehran')->format('H:i:s')) }}</p>
            @endif
        @endif
        @if (array_intersect(array_column($advancedConditions, 'field'), ['service_count', 'service_active_count', 'service_review_count']) !== [])
            <p class="text-xs text-base-content/70">تعداد سرویس‌ها بر اساس سفارش پرداخت‌شده یا تکمیل‌شده و سرویس متصل به آن در سوابق داخلی است. تست رایگان در این شمارش نیست. ثبت فعال محلی به معنی فعال بودن فعلی، باقی‌ماندن اعتبار یا عدم انقضا نیست.</p>
        @endif
    @endif
</div>
