@island(name: 'shop-catalog', always: true)
    @if ($this->section === 'shop' && $this->createdOrderId === null)
        @php
            $catalog = $this->shopCatalog;
        @endphp
        @if ($catalog === null)
            <section class="rounded-[28px] border border-[#F0E0C9] bg-white p-7 shadow-sm" role="alert">
                <h2 class="text-xl font-extrabold text-[#0B1220]">دریافت اطلاعات امکان‌پذیر نیست</h2>
                <p class="mt-3 text-sm leading-8 text-[#687987]">لطفاً کمی بعد دوباره تلاش کنید.</p>
                <button type="button" wire:click="$refresh" wire:target="$refresh" wire:loading.attr="disabled" class="dg-btn-primary mt-5">تلاش دوباره</button>
            </section>
        @else
            @php
                $catalogPresets = $catalog['catalogPresets'];
                $catalogBuilders = $catalog['catalogBuilders'];
                $selectedPlan = $catalog['selectedPlan'];
                $planQuote = $catalog['planQuote'];
                $quoteError = $catalog['quoteError'];
                $recentOrders = $catalog['recentOrders'];
                $recentOrderLabels = $catalog['recentOrderLabels'];
                $recentOrdersNextCursor = $catalog['recentOrdersNextCursor'];
                $recentOrdersHasPrevious = $catalog['recentOrdersHasPrevious'];
            @endphp
            @if ($selectedPlan === null)
                @if ($this->planUnavailable || $quoteError || $this->orderError || $this->walletError)
                    <p role="alert" class="mb-5 rounded-2xl border border-[#F0E0C9] bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">
                        {{ $quoteError ?? $this->walletError ?? $this->orderError ?? 'این پلن در دسترس نیست. لطفاً یکی از پلن‌های موجود را انتخاب کنید.' }}
                    </p>
                @endif
                @if (count($catalogPresets) === 0 && count($catalogBuilders) === 0)
                    <section class="dg-empty">
                        در حال حاضر پلنی برای خرید موجود نیست.
                    </section>
                @else
                    <div class="space-y-6">
                        @if (count($catalogPresets) > 0)
                            <section aria-labelledby="reseller-ready-plans">
                                <h2 id="reseller-ready-plans" class="flex items-center gap-2 text-lg font-extrabold text-[#0B1220]"><span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#E7F8F3] text-[#087F73]"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="4" width="16" height="16" rx="4"/><path d="M4 10h16M9 4v6m6-6v6"/></svg></span> پلن‌های آماده</h2>
                                <p class="mt-1 mb-4 text-xs leading-6 text-[#536C76]">حجم، مدت و قیمت مشخص؛ مناسب خرید سریع.</p>
                                <div class="grid grid-cols-1 justify-items-center gap-3 sm:grid-cols-2 sm:gap-4">
                                    @foreach ($catalogPresets as $item)
                                    <article wire:key="live-plan-{{ $item->plan->id }}" data-tone="{{ ['teal', 'blue', 'sand'][$loop->index % 3] }}" class="dg-card dg-plan-card flex flex-col p-4 sm:p-5" data-surface="plan">
                                        <h2 class="break-words text-base font-extrabold text-[#0B1220]">{{ $item->plan->name }}</h2>
                                        <p class="mt-3 rounded-xl bg-[#F5F5F7] px-3 py-2 text-sm font-extrabold leading-7 text-[#354C58]">
                                            {{ \App\Support\PersianCalendar::number((string) ( $item->plan->durationDays )) }} روز · {{ \App\Support\PersianCalendar::number((string) ( $item->plan->trafficGb === null ? 'حجم نامحدود' : number_format($item->plan->trafficGb).' گیگابایت' )) }}
                                        </p>
                                        <p class="dg-stat mt-4 text-[#087F73]" data-value="plan-price" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($item->quote->totalPriceRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $item->quote->totalPriceRials % 10 === 0 ? '' : '.'.($item->quote->totalPriceRials % 10) )) }} <span class="text-xs font-medium text-[#536C76]">تومان</span></p>
                                        <p class="mt-2 self-start rounded-lg bg-[#E7F8F3] px-2.5 py-1 text-xs font-semibold text-[#087F73]">با تخفیف نمایندگی {{ \App\Support\PersianCalendar::number((string) ( $item->quote->discountPercent )) }}٪</p>
                                        <button type="button" wire:click="selectPlan({{ $item->plan->id }})" wire:target="selectPlan" wire:loading.attr="disabled" class="dg-btn-primary mt-4 w-full">انتخاب پلن<span wire:loading.delay wire:target="selectPlan" role="status" class="text-xs font-semibold">در حال انتخاب…</span></button>
                                    </article>
                                    @endforeach
                                </div>
                            </section>
                        @endif
                        @if (count($catalogBuilders) > 0)
                            <section aria-labelledby="reseller-custom-plans">
                                <h2 id="reseller-custom-plans" class="flex items-center gap-2 text-lg font-extrabold text-[#0B1220]"><span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#E7F8F3] text-[#087F73]"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M4 17h16"/><circle cx="9" cy="7" r="2.5" fill="#F0F9F6"/><circle cx="15" cy="17" r="2.5" fill="#F0F9F6"/></svg></span> پلن سفارشی</h2>
                                <p class="mt-1 mb-4 text-xs leading-6 text-[#536C76]">حجم و مدت را متناسب با نیاز مشتری تنظیم کنید.</p>
                                <div class="grid grid-cols-1 justify-items-center gap-3 sm:grid-cols-2 sm:gap-4">
                                    @foreach ($catalogBuilders as $builder)
                                    <article wire:key="live-builder-{{ $builder->id }}" data-tone="builder" class="dg-card dg-plan-card flex flex-col p-4 sm:p-5" data-surface="plan">
                                        <h2 class="break-words text-base font-extrabold text-[#0B1220]">{{ $builder->name }}</h2>
                                        <p class="mt-3 rounded-xl bg-[#F5F5F7] px-3 py-2 text-sm font-extrabold leading-7 text-[#354C58]">مدت دلخواه: {{ \App\Support\PersianCalendar::number((string) ( $builder->minDays )) }} تا {{ \App\Support\PersianCalendar::number((string) ( $builder->maxDays )) }} روز</p>
                                        <p class="mt-1 text-sm font-bold leading-7 text-[#354C58]">{{ \App\Support\PersianCalendar::number((string) ( $builder->kind === 'time' ? 'حجم نامحدود' : 'حجم دلخواه: '.number_format($builder->minGb).' تا '.number_format($builder->maxGb).' گیگابایت' )) }}</p>
                                        <p class="mt-4 mb-3 text-sm font-semibold text-[#087F73]">قیمت بر اساس انتخاب شما</p>
                                        <button type="button" wire:click="selectPlan({{ $builder->id }})" wire:target="selectPlan" wire:loading.attr="disabled" class="dg-btn-secondary mt-auto w-full">تنظیم پلن<span wire:loading.delay wire:target="selectPlan" role="status" class="text-xs font-semibold">در حال انتخاب…</span></button>
                                    </article>
                                    @endforeach
                                </div>
                            </section>
                        @endif
                    </div>
                @endif
                @if (count($recentOrders) > 0 || $recentOrdersHasPrevious)
                    <section class="dg-card mt-6 p-4 sm:p-5" aria-label="سفارش‌های اخیر من">
                        <h2 class="text-base font-extrabold text-[#0B1220]">سفارش‌های اخیر من</h2>
                        <p class="mt-2 text-xs leading-6 text-[#536C76]">۹ سفارش در هر صفحه؛ برای جزئیات یا پرداخت، یک سفارش را انتخاب کنید.</p>
                        <div class="mt-3 divide-y divide-[#E2E5E9]">
                            @foreach ($recentOrders as $order)
                                <button type="button" wire:key="live-order-{{ $order->id }}" x-on:click="$wire.openOrder({{ $order->id }})" wire:target="openOrder" wire:loading.attr="disabled"
                                    class="flex min-h-11 w-full items-center justify-between gap-3 rounded-lg py-2.5 text-right focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]">
                                    <span class="min-w-0">
                                        <span class="block break-words text-sm font-bold text-[#0B1220]">{{ $recentOrderLabels[$order->id] ?? 'نام مشتری ثبت نشده' }}</span>
                                        <span class="mt-1 block break-words text-xs leading-5 text-[#536C76]">{{ $order->productName }} · سفارش #{{ \App\Support\PersianCalendar::number((string) ( $order->id )) }}</span>
                                        <span class="mt-1 block text-xs leading-5 text-[#536C76]">{{ match ($order->status) {
                                            'pending_payment' => 'در انتظار پرداخت',
                                            'paid' => 'پرداخت ثبت‌شده؛ سرویس در انتظار آماده‌سازی',
                                            'fulfilled' => 'سرویس در سوابق ثبت شده است',
                                            'needs_review' => 'نیازمند بررسی',
                                            default => 'مشاهده وضعیت',
                                        } }}</span>
                                    </span>
                                    <span class="shrink-0 text-xs font-bold text-[#087F73]">مشاهده ←</span>
                                </button>
                            @endforeach
                        </div>
                        @if ($recentOrdersHasPrevious || $recentOrdersNextCursor !== null)
                            <nav class="mt-4 flex items-center justify-between gap-3 border-t border-[#E2E5E9] pt-4" aria-label="صفحه‌بندی سفارش‌های اخیر">
                                @if ($recentOrdersHasPrevious)
                                    <button type="button" wire:click="previousRecentOrders" wire:target="previousRecentOrders,nextRecentOrders" wire:loading.attr="disabled" class="dg-btn-secondary">صفحه قبل</button>
                                @else
                                    <span></span>
                                @endif
                                @if ($recentOrdersNextCursor !== null)
                                    <button type="button" wire:click="nextRecentOrders" wire:target="previousRecentOrders,nextRecentOrders" wire:loading.attr="disabled" class="dg-btn-secondary">صفحه بعد</button>
                                @endif
                            </nav>
                        @endif
                    </section>
                @endif
            @else
                <button type="button" wire:click="backToPlans" wire:target="backToPlans" wire:loading.attr="disabled" class="mb-5 min-h-11 text-sm font-bold text-[#087F73] focus-visible:outline-2 focus-visible:outline-[#14B8A6]">→ بازگشت به پلن‌ها</button>
                <section class="dg-card p-4 sm:p-6" data-surface="plan-selection">
                    <h2 class="text-xl font-extrabold text-[#0B1220]">{{ $selectedPlan->name }}</h2>
                    <p class="mt-2 text-xs text-[#536C76]">{{ $selectedPlan->mode === 'builder' ? 'حجم و مدت سرویس را مشخص کنید' : 'جزئیات پلن انتخاب‌شده' }}</p>

                    @if ($selectedPlan->mode === 'builder')
                        @if ($this->builderStep === 'volume' && $selectedPlan->kind !== 'time')
                            <div wire:key="live-builder-volume-{{ $selectedPlan->id }}"
                                x-data="{ value: {{ (int) $this->gbInput }}, min: {{ (int) $selectedPlan->minGb }}, max: {{ (int) $selectedPlan->maxGb }} }"
                                class="mt-6">
                                <p class="text-xs font-bold text-[#087F73]">مرحله ۱ از ۲ · حجم سرویس</p>
                                <div class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-[#F5F5F7] p-3">
                                    <label for="quote-gb" class="text-sm font-bold text-[#0B1220]">حجم موردنیاز را انتخاب کنید</label>
                                    <span class="max-w-full break-words text-xl font-extrabold tabular-nums text-[#087F73] sm:text-2xl" aria-live="off" x-text="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(value)) + ' گیگابایت'">{{ \App\Support\PersianCalendar::number((string) ( $this->gbInput )) }} گیگابایت</span>
                                </div>
                                <input id="quote-gb" type="range" name="volume_gb"
                                    min="{{ $selectedPlan->minGb }}" max="{{ $selectedPlan->maxGb }}" step="1"
                                    x-model.number="value" x-bind:aria-valuetext="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(value)) + ' گیگابایت'"
                                    aria-describedby="quote-gb-hint"
                                    class="dg-builder-range mt-4 h-11 w-full cursor-pointer accent-[#087F73] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]" />
                                <p id="quote-gb-hint" class="mt-1 flex justify-between gap-3 text-xs text-[#536C76]">
                                    <span>{{ \App\Support\PersianCalendar::number((string) ( number_format($selectedPlan->minGb) )) }} گیگ</span>
                                    <span>{{ \App\Support\PersianCalendar::number((string) ( number_format($selectedPlan->maxGb) )) }} گیگ</span>
                                </p>
                                <div class="mt-4 grid grid-cols-2 gap-2 min-[360px]:grid-cols-3 sm:grid-cols-4" role="group" aria-label="حجم‌های آماده">
                                    @foreach (array_unique([(int) $selectedPlan->minGb, 10, 20, 30, 50, 75, 100, 150, 250, (int) $selectedPlan->maxGb]) as $choice)
                                        @if ($choice >= $selectedPlan->minGb && $choice <= $selectedPlan->maxGb)
                                            <button type="button" x-on:click="value = {{ $choice }}"
                                                x-bind:aria-pressed="value === {{ $choice }} ? 'true' : 'false'"
                                                x-bind:class="value === {{ $choice }} ? 'border-[#14B8A6] bg-[#E7F8F3] text-[#087F73]' : 'border-[#E7ECEF] bg-white text-[#354C58]'"
                                                class="min-h-11 min-w-0 break-words rounded-xl border px-2 py-2 text-sm font-bold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]">{{ \App\Support\PersianCalendar::number((string) ( $choice )) }} گیگ</button>
                                        @endif
                                    @endforeach
                                </div>
                                <div class="mt-5 flex items-center justify-between gap-3">
                                    <button type="button" x-on:click="value = Math.max(min, value - 1)"
                                        x-bind:disabled="value <= min" aria-label="کاهش یک گیگابایت"
                                        class="min-h-11 rounded-xl border border-[#E7ECEF] bg-white px-5 text-xl font-bold text-[#087F73] disabled:opacity-40">−</button>
                                    <span class="text-xs font-medium text-[#536C76]">تنظیم دقیق حجم</span>
                                    <button type="button" x-on:click="value = Math.min(max, value + 1)"
                                        x-bind:disabled="value >= max" aria-label="افزایش یک گیگابایت"
                                        class="min-h-11 rounded-xl border border-[#E7ECEF] bg-white px-5 text-xl font-bold text-[#087F73] disabled:opacity-40">+</button>
                                </div>
                                <button type="button" x-on:click="$wire.$island('shop-catalog').chooseBuilderVolume(value)"
                                    wire:loading.attr="disabled" wire:target="chooseBuilderVolume"
                                    class="dg-btn-primary mt-6 w-full">ادامه · انتخاب مدت
                                    <span wire:loading.delay wire:target="chooseBuilderVolume" role="status" class="text-xs font-semibold">در حال بررسی…</span>
                                </button>
                            </div>
                        @elseif ($this->builderStep === 'days')
                            <div wire:key="live-builder-days-{{ $selectedPlan->id }}"
                                x-data="{ value: {{ (int) $this->daysInput }}, min: {{ (int) $selectedPlan->minDays }}, max: {{ (int) $selectedPlan->maxDays }} }"
                                class="mt-6">
                                <p class="text-xs font-bold text-[#087F73]">{{ $selectedPlan->kind === 'time' ? 'انتخاب مدت سرویس' : 'مرحله ۲ از ۲ · مدت سرویس' }}</p>
                                <p class="mt-2 text-sm font-semibold text-[#536C76]">
                                    حجم: {{ \App\Support\PersianCalendar::number((string) ( $selectedPlan->kind === 'time' ? 'نامحدود' : number_format((int) $this->gbInput).' گیگابایت' )) }}
                                </p>
                                <div class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-[#F5F5F7] p-3">
                                    <label for="quote-days" class="text-sm font-bold text-[#0B1220]">مدت سرویس را به روز مشخص کنید</label>
                                    <span class="max-w-full break-words text-xl font-extrabold tabular-nums text-[#087F73] sm:text-2xl" aria-live="off" x-text="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(value)) + ' روز'">{{ \App\Support\PersianCalendar::number((string) ( $this->daysInput )) }} روز</span>
                                </div>
                                <input id="quote-days" type="range" name="duration_days"
                                    min="{{ $selectedPlan->minDays }}" max="{{ $selectedPlan->maxDays }}" step="1"
                                    x-model.number="value" x-bind:aria-valuetext="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(value)) + ' روز'"
                                    aria-describedby="quote-days-hint"
                                    class="dg-builder-range mt-4 h-11 w-full cursor-pointer accent-[#087F73] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]" />
                                <p id="quote-days-hint" class="mt-1 flex justify-between gap-3 text-xs text-[#536C76]">
                                    <span>{{ \App\Support\PersianCalendar::number((string) ( $selectedPlan->minDays )) }} روز</span><span>{{ \App\Support\PersianCalendar::number((string) ( $selectedPlan->maxDays )) }} روز</span>
                                </p>
                                <div class="mt-4 grid grid-cols-2 gap-2 min-[360px]:grid-cols-3 sm:grid-cols-4" role="group" aria-label="مدت‌های آماده">
                                    @foreach (array_unique([(int) $selectedPlan->minDays, 7, 15, 30, 60, 90, 180, (int) $selectedPlan->maxDays]) as $choice)
                                        @if ($choice >= $selectedPlan->minDays && $choice <= $selectedPlan->maxDays)
                                            <button type="button" x-on:click="value = {{ $choice }}"
                                                x-bind:aria-pressed="value === {{ $choice }} ? 'true' : 'false'"
                                                x-bind:class="value === {{ $choice }} ? 'border-[#14B8A6] bg-[#E7F8F3] text-[#087F73]' : 'border-[#E7ECEF] bg-white text-[#354C58]'"
                                                class="min-h-11 min-w-0 break-words rounded-xl border px-2 py-2 text-sm font-bold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]">{{ \App\Support\PersianCalendar::number((string) ( $choice )) }} روز</button>
                                        @endif
                                    @endforeach
                                </div>
                                <div class="mt-5 flex items-center justify-between gap-3">
                                    <button type="button" x-on:click="value = Math.max(min, value - 1)"
                                        x-bind:disabled="value <= min" aria-label="کاهش یک روز"
                                        class="min-h-11 rounded-xl border border-[#E7ECEF] bg-white px-5 text-xl font-bold text-[#087F73] disabled:opacity-40">−</button>
                                    <span class="text-xs font-medium text-[#536C76]">تنظیم دقیق مدت</span>
                                    <button type="button" x-on:click="value = Math.min(max, value + 1)"
                                        x-bind:disabled="value >= max" aria-label="افزایش یک روز"
                                        class="min-h-11 rounded-xl border border-[#E7ECEF] bg-white px-5 text-xl font-bold text-[#087F73] disabled:opacity-40">+</button>
                                </div>
                                <div class="mt-6 flex flex-col gap-3 sm:flex-row">
                                    @if ($selectedPlan->kind !== 'time')
                                        <button type="button" wire:click="backToBuilderVolume"
                                            wire:loading.attr="disabled" wire:target="backToBuilderVolume"
                                            class="dg-btn-secondary sm:w-auto">تغییر حجم</button>
                                    @endif
                                    <button type="button" x-on:click="$wire.$island('shop-catalog').chooseBuilderDays(value)"
                                        wire:loading.attr="disabled" wire:target="chooseBuilderDays"
                                        class="dg-btn-primary flex-1">مشاهده قیمت نهایی
                                        <span wire:loading.delay wire:target="chooseBuilderDays" role="status" class="text-xs font-semibold">در حال محاسبه…</span>
                                    </button>
                                </div>
                            </div>
                        @else
                            <div class="mt-5 rounded-2xl border border-[#E2E5E9] bg-[#F5F5F7] p-4" data-surface="selection-summary">
                                <p class="text-xs font-semibold text-[#536C76]">مشخصات انتخاب‌شده</p>
                                <p class="mt-2 text-base font-extrabold text-[#0B1220]">
                                    {{ \App\Support\PersianCalendar::number((string) ( $selectedPlan->kind === 'time' ? 'حجم نامحدود' : number_format((int) $this->gbInput).' گیگابایت' )) }} · {{ \App\Support\PersianCalendar::number((string) ( $this->daysInput )) }} روز
                                </p>
                                <div class="mt-4 flex flex-wrap gap-3">
                                    @if ($selectedPlan->kind !== 'time')
                                        <button type="button" wire:click="backToBuilderVolume"
                                            wire:loading.attr="disabled" wire:target="backToBuilderVolume"
                                            class="dg-btn-secondary">تغییر حجم</button>
                                    @endif
                                    <button type="button" wire:click="backToBuilderDays"
                                        wire:loading.attr="disabled" wire:target="backToBuilderDays"
                                        class="dg-btn-secondary">تغییر مدت</button>
                                </div>
                            </div>
                        @endif
                        @if ($this->builderError)
                            <p role="alert" class="mt-4 rounded-2xl border border-[#F0E0C9] bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $this->builderError }}</p>
                        @endif
                    @else
                        <p class="mt-5 text-sm font-semibold text-[#536C76]">{{ \App\Support\PersianCalendar::number((string) ( $selectedPlan->durationDays )) }} روز · {{ \App\Support\PersianCalendar::number((string) ( $selectedPlan->trafficGb === null ? 'حجم نامحدود' : number_format($selectedPlan->trafficGb).' گیگابایت' )) }}</p>
                    @endif

                    @if ($selectedPlan->mode !== 'builder' && $planQuote === null)
                        <button type="button" wire:click="previewQuote" wire:target="previewQuote" wire:loading.attr="disabled" class="dg-btn-primary mt-6 min-h-12 w-full">
                            مشاهده قیمت نهایی
                            <span wire:loading.delay wire:target="previewQuote" role="status" class="text-xs font-semibold">در حال محاسبه…</span>
                        </button>
                    @endif

                    @if ($this->orderError)
                        <p role="alert" class="mt-5 rounded-2xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $this->orderError }}</p>
                    @endif

                    @if ($quoteError)
                        <p role="alert" class="mt-5 rounded-2xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $quoteError }}</p>
                    @elseif ($planQuote !== null)
                        <div class="dg-card-accent mt-5 p-4 sm:p-5" data-surface="quote" aria-label="پیش‌فاکتور نمایندگی">
                            <h3 class="text-base font-extrabold text-[#0B1220]">پیش‌فاکتور شما</h3>
                            <p class="mt-2 text-xs leading-7 text-[#617380]">{{ \App\Support\PersianCalendar::number((string) ( $planQuote->durationDays )) }} روز · {{ \App\Support\PersianCalendar::number((string) ( $planQuote->trafficGb === null ? 'حجم نامحدود' : number_format($planQuote->trafficGb).' گیگابایت' )) }}</p>
                            <div class="mt-4 flex flex-wrap items-center justify-between gap-2 text-sm text-[#536C76]">
                                <span>قیمت اصلی</span><span dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($planQuote->publicPriceRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $planQuote->publicPriceRials % 10 === 0 ? '' : '.'.($planQuote->publicPriceRials % 10) )) }} تومان</span>
                            </div>
                            <div class="mt-3 flex flex-wrap items-center justify-between gap-2 text-sm text-[#087F73]">
                                <span>تخفیف نمایندگی ({{ \App\Support\PersianCalendar::number((string) ( $planQuote->discountPercent )) }}٪)</span><span dir="ltr">− {{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($planQuote->discountRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $planQuote->discountRials % 10 === 0 ? '' : '.'.($planQuote->discountRials % 10) )) }} تومان</span>
                            </div>
                            <div class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-[#E0F3ED] p-3">
                                <span class="text-sm font-extrabold text-[#0B1220]">مبلغ نهایی</span>
                                <span class="dg-stat text-[#087F73]" data-value="quote-total" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($planQuote->totalPriceRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $planQuote->totalPriceRials % 10 === 0 ? '' : '.'.($planQuote->totalPriceRials % 10) )) }} <span class="text-xs font-medium">تومان</span></span>
                            </div>
                        </div>
                        <p class="mt-4 text-xs leading-7 text-[#536C76]">مبلغ هنگام ثبت سفارش دوباره بررسی می‌شود. ثبت سفارش به‌معنای پرداخت نیست.</p>
                        @if ($this->confirmedQuoteHash !== null && $this->orderIntentKey !== null)
                            <div class="mt-6 border-t border-[#E7ECEF] pt-6">
                                <label for="customer-username" class="mb-2 block text-sm font-bold text-[#0B1220]">نام مشتری</label>
                                <input id="customer-username" aria-describedby="customer-username-hint" type="text" maxlength="60" autocomplete="off" dir="auto" wire:model="customerUsername"
                                    placeholder="مثلاً علی رضایی یا customer_01"
                                    class="dg-field min-h-12 px-4" />
                                <p id="customer-username-hint" class="mt-2 text-xs leading-7 text-[#536C76]">برای شناسایی سرویس در پنل شما؛ نام دلخواه وارد کنید و نیازی به شماره تماس نیست.</p>
                                <button type="button" x-on:click="$wire.confirmOrder()" wire:loading.attr="disabled"
                                    wire:target="confirmOrder"
                                    class="dg-btn-primary mt-5 min-h-12 w-full disabled:opacity-60">
                                    ثبت سفارش بدون پرداخت
                                <span wire:loading.delay wire:target="confirmOrder" role="status" class="text-xs font-semibold">در حال ثبت سفارش…</span></button>
                                <p class="mt-2 text-center text-xs text-[#536C76]">پرداخت در مرحله بعد است.</p>
                            </div>
                        @endif
                    @endif
                </section>
            @endif
        @endif
    @endif
@endisland
