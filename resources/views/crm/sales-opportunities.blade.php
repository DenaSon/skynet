@php
    $resellerOpportunities = $section === 'resellers';
    $opportunityCards = $resellerOpportunities ? [
        'low_activity' => ['title' => 'نمایندگان کم‌فعالیت', 'description' => 'حداکثر یک خرید معتبر در ۳۰ روز کامل', 'icon' => 'o-user-minus'],
        'sales_decline' => ['title' => 'افت خرید نمایندگی', 'description' => 'حداقل ۳۰٪ کاهش نسبت به ۳۰ روز قبل', 'icon' => 'o-arrow-trending-down'],
        'sales_growth' => ['title' => 'رشد خرید نمایندگی', 'description' => 'حداقل ۳۰٪ افزایش نسبت به ۳۰ روز قبل', 'icon' => 'o-arrow-trending-up'],
        'new_reseller' => ['title' => 'نمایندگان در حال ارزیابی', 'description' => 'کمتر از ۳۰ روز کامل از شروع ثبت‌شده نمایندگی', 'icon' => 'o-user-plus'],
    ] : [
        'renewal' => ['title' => 'فرصت تمدید', 'description' => 'حداکثر ۳ روز اعتبار باقی‌مانده', 'icon' => 'o-clock'],
        'low_volume' => ['title' => 'فرصت خرید حجم', 'description' => 'کمتر از ۱ گیگابایت حجم باقی‌مانده', 'icon' => 'o-chart-bar'],
        'trial_conversion' => ['title' => 'تبدیل تست به خرید', 'description' => 'تست پایان‌یافته بدون خرید معتبر', 'icon' => 'o-sparkles'],
        'expired' => ['title' => 'بازگشت مشتری', 'description' => 'خرید قبلی بدون اشتراک فعال تأییدشده', 'icon' => 'o-arrow-path'],
        'pending_purchase' => ['title' => 'خرید نیمه‌کاره', 'description' => 'دارای سفارش در انتظار پرداخت', 'icon' => 'o-shopping-cart'],
        'new_customer' => ['title' => 'مشتریان جدید', 'description' => 'عضویت در ۷ روز اخیر بدون خرید معتبر', 'icon' => 'o-user-plus'],
        'inactive' => ['title' => 'مشتریان کم‌تعامل', 'description' => 'حداقل ۳۰ روز از آخرین تعامل ثبت‌شده', 'icon' => 'o-user-minus'],
        'unused_wallet' => ['title' => 'اعتبار استفاده‌نشده', 'description' => 'موجودی مثبت و بدون خرید در ۳۰ روز اخیر', 'icon' => 'o-wallet'],
    ];
@endphp
<x-card class="border border-base-300">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h2 class="text-sm font-semibold text-dg-navy">{{ $resellerOpportunities ? 'فرصت‌های پیگیری نمایندگان' : 'فرصت‌های فروش' }}</h2>
            <p class="mt-1 text-xs text-base-content/70">{{ $resellerOpportunities ? 'بر اساس ارزیابی نمایندگان فعال در ۳۰ روز کامل گذشته، مستقل از بازه گزارش.' : 'فرصت‌های قابل پیگیری در میان مشتریان مستقیم با حساب فعال.' }}</p>
        </div>
        @if ($opportunitiesOpen)
            <div class="flex flex-wrap gap-2">
                <x-button label="به‌روزرسانی" icon="o-arrow-path" wire:click="$refresh" wire:loading.attr="disabled" class="btn-outline btn-sm" />
                <x-button label="بستن" wire:click="$set('opportunitiesOpen', false)" class="btn-ghost btn-sm" />
            </div>
        @else
            <x-button label="نمایش فرصت‌ها" icon="o-chart-bar" wire:click="$set('opportunitiesOpen', true)" wire:loading.attr="disabled" class="btn-primary btn-sm" />
        @endif
    </div>
    @if ($opportunitiesOpen)
        <p class="mt-3 text-xs text-base-content/70">انتخاب هر کارت، فیلترهای فعلی را با معیار همان فرصت جایگزین می‌کند. فرصت‌ها ممکن است هم‌پوشانی داشته باشند.</p>
        <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($opportunityCards as $key => $card)
                @php($count = $data[$resellerOpportunities ? 'resellerOpportunities' : 'opportunities'][$key] ?? null)
                <x-button wire:key="crm-opportunity-{{ $key }}" wire:click="applyOpportunity('{{ $key }}')" wire:loading.attr="disabled" :disabled="$count === null" class="btn-outline h-auto min-h-24 justify-start whitespace-normal text-start">
                    <div class="flex w-full items-center gap-3 py-3">
                        <x-icon :name="$card['icon']" class="h-6 w-6 shrink-0 text-primary" />
                        <div class="min-w-0 flex-1">
                            <div class="text-sm font-semibold">{{ $card['title'] }}</div>
                            <div class="mt-1 text-xs font-normal text-base-content/70">{{ $card['description'] }}</div>
                        </div>
                        <span class="shrink-0 text-lg font-semibold">{{ $count === null ? 'نامشخص' : \App\Support\PersianCalendar::number(number_format($count)) }}</span>
                    </div>
                </x-button>
            @endforeach
        </div>
        @if ($resellerOpportunities)
            <p class="mt-2 text-xs text-base-content/70">کم‌فعالیت فقط برای نماینده ارزیابی‌شده است؛ رشد و افت نیازمند سابقه نمایندگی و مبلغ خرید مثبت در دوره قبل‌اند. اطلاعات نامشخص با صفر برابر نیست. خرید نماینده از دناگیت معیار است، نه فروش خرده‌فروشی.</p>
        @else
        @if (isset($data['providerObservedAt']))
            <p class="mt-3 text-xs text-base-content/70">زمان مشاهده اشتراک‌ها: {{ \App\Support\PersianCalendar::number(\Illuminate\Support\Carbon::createFromTimestamp($data['providerObservedAt'], 'Asia/Tehran')->format('H:i:s')) }}؛ اعتبار داده تا دو دقیقه.</p>
        @elseif (isset($data['opportunities']))
            <p class="mt-3 text-xs text-base-content/70">داده اشتراک در دسترس نیست؛ تعداد نامشخص به معنی صفر نیست. فرصت‌های محلی همچنان قابل مشاهده‌اند.</p>
        @endif
        <p class="mt-2 text-xs text-base-content/70">تمدید و خرید حجم بر اساس حداقل یک سرویس خریداری‌شده منطبق‌اند؛ بازگشت مشتری فقط با وضعیت کاملاً تأییدشده و نبود اشتراک فعال. داده ناقص به معنی نبود اشتراک فعال نیست. حجم نامحدود و تعامل نامشخص در مقایسه‌های عددی لحاظ نمی‌شوند.</p>
        @endif
    @endif
</x-card>
