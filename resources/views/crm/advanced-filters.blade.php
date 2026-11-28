<div class="space-y-4">
    @php
        $fields = [
            'orders' => 'تعداد خرید معتبر در بازه گزارش',
            'transactions' => 'تعداد تراکنش تسویه در بازه گزارش',
            'revenue' => 'مبلغ خرید تسویه‌شده در بازه (تومان)',
            'wallet' => 'مانده فعلی کیف پول (تومان)',
            'wallet_known' => 'وجود رکورد کیف پول',
            'active' => 'فعال بودن حساب',
            'telegram' => 'اتصال تلگرام',
            'trial' => 'شاهد فعال‌سازی تست',
            'seen' => 'شاهد تعامل با بات فروش',
            'last_seen' => 'تاریخ آخرین تعامل بات فروش (میلادی)',
            'service_count' => 'تعداد سرویس خریداری‌شده ثبت‌شده',
            'service_active_count' => 'تعداد سرویس با ثبت فعال محلی',
            'service_review_count' => 'تعداد سرویس نیازمند بررسی',
            'rw_status' => 'وضعیت واقعی اشتراک',
            'rw_days_left' => 'روزهای باقی‌مانده اشتراک',
            'rw_remaining_mb' => 'حجم باقی‌مانده اشتراک (مگابایت)',
        ];
    @endphp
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
                $binary = in_array($field, ['active', 'telegram', 'wallet_known', 'trial', 'seen'], true);
                $operators = $binary || $field === 'rw_status' ? ['eq' => 'برابر'] : ($field === 'last_seen' ? ['eq' => 'در تاریخ', 'gte' => 'از تاریخ', 'lte' => 'تا تاریخ'] : ['eq' => 'برابر', 'gte' => 'بیشتر یا برابر', 'lte' => 'کمتر یا برابر']);
            @endphp
            <div wire:key="advanced-condition-{{ $index }}-{{ count($advancedConditions) }}" class="grid items-end gap-3 rounded-xl bg-base-200/50 p-3 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <x-choices-offline label="معیار" :options="$options($fields)" wire:model.live="advancedConditions.{{ $index }}.field" single searchable values-as-string no-result-text="معیاری پیدا نشد." placeholder="انتخاب یا جست‌وجوی معیار" />
                </div>
                <x-select label="عملگر" :options="$options($operators)" wire:model.live="advancedConditions.{{ $index }}.operator" />
                @if ($binary)
                    <x-select label="مقدار" :options="$options(['1' => 'بله', '0' => 'خیر'])" wire:model.live="advancedConditions.{{ $index }}.value" />
                @elseif ($field === 'rw_status')
                    <x-select label="وضعیت" :options="$options(['ACTIVE' => 'فعال', 'EXPIRED' => 'منقضی', 'DISABLED' => 'غیرفعال', 'LIMITED' => 'محدودشده'])" wire:model.live="advancedConditions.{{ $index }}.value" />
                @elseif ($field === 'last_seen')
                    <div>
                        <x-datepicker label="تاریخ (میلادی)" wire:model.live="advancedConditions.{{ $index }}.value" :config="[...$dateConfig, 'static' => true]" icon="o-calendar" clearable />
                        @if (is_string(data_get($condition, 'value')) && data_get($condition, 'value') !== '')
                            <p class="mt-1 text-xs text-base-content/70">شمسی: <bdi dir="ltr">{{ \App\Support\PersianCalendar::date(data_get($condition, 'value')) }}</bdi></p>
                        @endif
                    </div>
                @else
                    <x-input label="مقدار" type="number" step="1" :min="$field === 'wallet' ? -1000000000000 : 0" wire:model.live.debounce.400ms="advancedConditions.{{ $index }}.value" />
                @endif
                <div class="sm:col-span-2 flex justify-end">
                    <x-button label="حذف شرط" icon="o-trash" wire:click="removeAdvancedCondition({{ (int) $index }})" class="btn-ghost btn-sm text-error" />
                </div>
            </div>
        @endforeach
        <p class="text-xs text-base-content/70">مانده کیف پول، تست، تعامل و سوابق سرویس مستقل از بازه گزارش‌اند. نبود شواهد تعامل یا رکورد کیف پول به معنی صفر نیست.</p>
        @if (array_intersect(array_column($advancedConditions, 'field'), ['rw_status', 'rw_days_left', 'rw_remaining_mb']) !== [])
            <p class="text-xs text-base-content/70">اطلاعات اشتراک خریداری‌شده از سرویس‌دهنده، با اعتبار حداکثر دو دقیقه. هر شرط وجود حداقل یک سرویس منطبق را بررسی می‌کند؛ موارد نامشخص و تست رایگان در این فیلترها نیستند. روز باقی‌مانده رو به بالا گرد می‌شود؛ حجم نامحدود با صفر برابر نیست.</p>
            @if (isset($data['providerObservedAt']))
                <p class="text-xs text-base-content/70">زمان مشاهده: {{ \App\Support\PersianCalendar::number(\Illuminate\Support\Carbon::createFromTimestamp($data['providerObservedAt'], 'Asia/Tehran')->format('H:i:s')) }}</p>
            @endif
        @endif
        @if (array_intersect(array_column($advancedConditions, 'field'), ['service_count', 'service_active_count', 'service_review_count']) !== [])
            <p class="text-xs text-base-content/70">تعداد سرویس‌ها بر اساس سفارش پرداخت‌شده یا تکمیل‌شده و سرویس متصل به آن در سوابق داخلی است. تست رایگان در این شمارش نیست. ثبت فعال محلی به معنی فعال بودن فعلی، باقی‌ماندن اعتبار یا عدم انقضا نیست.</p>
        @endif
    @endif
</div>
