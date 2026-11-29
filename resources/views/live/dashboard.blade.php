<x-live.shell :section="$section">
                <p wire:loading.delay wire:target="showSection" role="status" class="mb-4 text-xs font-semibold text-[#087F73]">در حال باز کردن بخش…</p>
                <div id="live-section-content">
                @if ($readError)
                    <section class="rounded-[28px] border border-[#F0E0C9] bg-white p-7 shadow-sm" role="alert">
                        <h1 class="text-xl font-extrabold text-[#1B2935]">دریافت اطلاعات امکان‌پذیر نیست</h1>
                        <p class="mt-3 text-sm leading-8 text-[#687987]">لطفاً کمی بعد دوباره تلاش کنید.</p>
                        <button type="button" wire:click="$refresh" wire:target="$refresh" wire:loading.attr="disabled" class="mt-5 rounded-xl bg-[#14B8A6] px-5 py-2.5 text-sm font-bold text-white">تلاش دوباره<span wire:loading.delay wire:target="$refresh" role="status" class="text-xs font-semibold">در حال تازه‌سازی…</span></button>
                    </section>
                @elseif ($section === 'overview')
                    <section class="dg-card-accent relative overflow-hidden bg-gradient-to-bl from-[#E9F8F3] via-white to-white p-6 md:p-10">
                        <div class="relative z-10">
                            <span class="mb-4 inline-flex items-center gap-2 rounded-full border border-[#CCEDE4] bg-white/80 px-3 py-1.5 text-xs font-semibold text-[#087F73]">
                                <span class="h-2 w-2 rounded-full bg-[#14B8A6]" aria-hidden="true"></span>
                                پنل نمایندگی
                            </span>
                            <h1 class="max-w-3xl break-words text-[25px] font-extrabold leading-[1.75] tracking-tight text-[#1B2935] md:text-4xl">
                                خوش آمدید، <bdi>{{ $name }}</bdi>
                            </h1>
                            <p class="mt-2 max-w-xl text-sm leading-8 text-[#617380]">اعتبار، سرویس‌ها و فروش شما در یک نگاه</p>
                            <button type="button" wire:click="showSection('shop')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-primary mt-6 min-h-12 px-6 py-3">
                                خرید سرویس <span class="mr-2" aria-hidden="true">←</span>
                            </button>
                            @if ($salesBotUrl !== null)
                                <a href="{{ $salesBotUrl }}" target="_blank" rel="noopener noreferrer"
                                    x-on:click="const tg = window.Telegram?.WebApp; if (tg && tg.platform !== 'unknown' && typeof tg.openTelegramLink === 'function') { $event.preventDefault(); tg.openTelegramLink($el.href); }"
                                    class="mt-4 inline-flex min-h-11 items-center rounded-xl px-2 text-sm font-semibold text-[#087F73] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#14B8A6]">
                                    بازگشت به بات فروش ←
                                </a>
                            @endif
                        </div>
                        <div class="pointer-events-none absolute -bottom-24 -left-24 h-60 w-60 rounded-full bg-[#14B8A6]/10 blur-3xl" aria-hidden="true"></div>
                    </section>

                    <h2 class="dg-heading mb-5 mt-8">نمای کلی</h2>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-3 md:gap-5">
                        <section class="dg-card p-5 md:p-7">
                            <p class="text-xs font-semibold text-[#536C76]">اعتبار قابل استفاده</p>
                            <p class="dg-stat mt-3" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($wallet->balanceRials, 10)) )) }} <span class="text-xs font-normal text-[#687987]">تومان</span></p>
                            <button type="button" wire:click="showSection('credit')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-secondary mt-4 w-full">جزئیات اعتبار ←</button>
                        </section>
                        <section class="dg-card p-5 md:p-7">
                            <p class="text-xs font-semibold text-[#536C76]">سرویس‌های ثبت‌شده</p>
                            <p class="dg-stat mt-3">{{ \App\Support\PersianCalendar::number((string) ( number_format($counts['total']) )) }}</p>
                            <p class="mt-1 text-xs text-[#536C76]">فعال در سوابق: {{ \App\Support\PersianCalendar::number((string) ( number_format($counts['activeRecorded']) )) }}</p>
                            <button type="button" wire:click="showSection('services')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-secondary mt-4 w-full">فهرست سرویس‌ها ←</button>
                        </section>
                        <section class="dg-card p-5 md:p-7">
                            <p class="text-xs font-semibold text-[#536C76]">خرید و تمدید · ۳۰ روز اخیر</p>
                            <p class="dg-stat mt-3" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($report['revenueRials'], 10)) )) }} <span class="text-xs font-normal text-[#687987]">تومان</span></p>
                            <p class="mt-1 text-xs text-[#536C76]">{{ \App\Support\PersianCalendar::number((string) ( number_format($report['transactions']) )) }} تراکنش تسویه‌شده</p>
                            <button type="button" wire:click="showSection('reports')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-secondary mt-4 w-full">گزارش فروش ←</button>
                        </section>
                    </div>
                @elseif ($section === 'shop')
                    <div class="mb-6 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h1 class="dg-heading">خرید سرویس</h1>
                            <p class="mt-2 text-sm leading-7 text-[#536C76]">پلن مناسب را انتخاب کنید و مبلغ آن را ببینید.</p>
                        </div>
                        <button type="button" wire:click="showSection('overview')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-secondary">بستن</button>
                    </div>

                    @if ($createdOrder !== null)
                        <section class="dg-card p-6 sm:p-8" role="status">
                            <div class="mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-[#E7F8F3] text-[#087F73]">
                                <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m5 12 4 4L19 6"/></svg>
                            </div>
                            @php
                                $orderStatusText = match ($createdOrder->status) {
                                    'pending_payment' => 'در انتظار پرداخت',
                                    'paid' => 'پرداخت ثبت‌شده؛ سرویس در انتظار آماده‌سازی',
                                    'fulfilled' => 'سرویس در سوابق ثبت شده است',
                                    'needs_review' => 'نیازمند بررسی',
                                    'failed' => 'نیازمند پیگیری',
                                    default => 'وضعیت سفارش را بررسی کنید',
                                };
                            @endphp
                            <h2 class="dg-heading">{{ \App\Support\PersianCalendar::number((string) ( $createdOrder->status === 'pending_payment' ? 'سفارش شما ثبت شد' : 'سفارش #'.$createdOrder->id )) }}</h2>
                            <p class="dg-status mt-2">{{ $orderStatusText }}</p>
                            @if ($createdOrder->status === 'pending_payment')
                                <p class="mt-2 text-xs leading-7 text-[#536C76]">تا زمان تأیید پرداخت، مبلغی از اعتبار شما کسر نمی‌شود و سرویسی فعال نمی‌شود.</p>
                            @elseif ($createdOrder->status === 'paid')
                                <p class="mt-2 text-xs leading-7 text-[#536C76]">پرداخت ثبت شده است؛ آماده‌سازی سرویس هنوز تکمیل نشده است.</p>
                            @endif
                            <div class="mt-6 space-y-3 rounded-2xl bg-[#F6F8FA] p-5 text-sm">
                                <div class="flex flex-wrap justify-between gap-3"><span class="text-[#536C76]">شماره سفارش</span><span dir="ltr" class="font-bold text-[#1B2935]">#{{ \App\Support\PersianCalendar::number((string) ( $createdOrder->id )) }}</span></div>
                                <div class="flex flex-wrap justify-between gap-3"><span class="text-[#536C76]">پلن</span><span class="font-bold text-[#1B2935]">{{ $createdOrder->productName }}</span></div>
                                @if ($createdCustomerName !== null)
                                    <div class="flex flex-wrap justify-between gap-3"><span class="text-[#536C76]">نام مشتری</span><span class="break-all font-bold text-[#1B2935]" dir="auto">{{ $createdCustomerName }}</span></div>
                                @endif
                                <div class="flex flex-wrap justify-between gap-3 border-t border-[#E7ECEF] pt-3"><span class="text-[#536C76]">مبلغ سفارش</span><span class="font-extrabold text-[#087F73]" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($createdOrder->totalPriceRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $createdOrder->totalPriceRials % 10 === 0 ? '' : '.'.($createdOrder->totalPriceRials % 10) )) }} تومان</span></div>
                            </div>
                            @if ($walletShortfallRials !== null && $createdOrder->status === 'pending_payment')
                                <x-live.credit-shortfall :amount="$walletShortfallRials" :url="$topupBotUrl" />
                            @endif
                            @if ($walletError)
                                <p role="alert" class="mt-5 rounded-2xl border border-[#F0E0C9] bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $walletError }}</p>
                            @endif
                            @if ($createdOrder->status === 'pending_payment')
                                @if ($walletConfirmToken !== null && $walletConfirmAmountRials !== null && $walletConfirmBalanceRials !== null)
                                    <div class="dg-card-accent mt-5 p-5">
                                        <h3 class="text-base font-extrabold text-[#1B2935]">تأیید پرداخت از اعتبار</h3>
                                        <p class="mt-2 break-words text-xs leading-6 text-[#536C76]">برای سفارش #{{ \App\Support\PersianCalendar::number((string) ( $createdOrder->id )) }} · {{ $createdOrder->productName }}</p>
                                        <div class="mt-4 flex flex-wrap justify-between gap-2 text-sm text-[#536C76]"><span>مبلغ برداشت</span><span dir="ltr" class="font-bold">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($walletConfirmAmountRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $walletConfirmAmountRials % 10 === 0 ? '' : '.'.($walletConfirmAmountRials % 10) )) }} تومان</span></div>
                                        <div class="mt-3 flex flex-wrap justify-between gap-2 text-sm text-[#536C76]"><span>اعتبار فعلی</span><span dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($walletConfirmBalanceRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $walletConfirmBalanceRials % 10 === 0 ? '' : '.'.($walletConfirmBalanceRials % 10) )) }} تومان</span></div>
                                        <div class="mt-3 flex flex-wrap justify-between gap-2 border-t border-[#CCEDE4] pt-3 text-sm font-bold text-[#1B2935]"><span>اعتبار پس از پرداخت</span><span dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($walletConfirmBalanceRials - $walletConfirmAmountRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( ($walletConfirmBalanceRials - $walletConfirmAmountRials) % 10 === 0 ? '' : '.'.(($walletConfirmBalanceRials - $walletConfirmAmountRials) % 10) )) }} تومان</span></div>
                                        <p class="mt-4 text-xs leading-7 text-[#536C76]">با تأیید، مبلغ بالا یک بار از اعتبار شما کسر می‌شود.</p>
                                        <button type="button" wire:click="confirmWalletPayment" wire:loading.attr="disabled" wire:target="confirmWalletPayment"
                                            class="dg-btn-primary mt-5 min-h-12 w-full">تأیید و پرداخت<span wire:loading.delay wire:target="confirmWalletPayment" role="status" class="text-xs font-semibold">در حال ثبت پرداخت…</span></button>
                                        <button type="button" wire:click="cancelWalletPayment" wire:target="cancelWalletPayment,confirmWalletPayment" wire:loading.attr="disabled" class="dg-btn-secondary mt-3 w-full">انصراف از پرداخت</button>
                                    </div>
                                @elseif (config('sales.wallet_settlement_enabled') === true)
                                    <button type="button" wire:click="prepareWalletPayment" wire:loading.attr="disabled" wire:target="prepareWalletPayment"
                                        class="dg-btn-primary mt-5 min-h-12 w-full">پرداخت با اعتبار<span wire:loading.delay wire:target="prepareWalletPayment" role="status" class="text-xs font-semibold">در حال بررسی اعتبار…</span></button>
                                @else
                                    <p class="mt-4 text-xs leading-7 text-[#536C76]">پرداخت از اعتبار در حال حاضر در دسترس نیست. می‌توانید سفارش خود را در بات فروش پیگیری کنید.</p>
                                @endif
                            @endif
                            @if ($createdOrder->status !== 'pending_payment')
                                <div class="mt-5 flex flex-wrap gap-3">
                                    <button type="button" wire:click="refreshOrderStatus" wire:loading.attr="disabled" wire:target="refreshOrderStatus" class="dg-btn-secondary">بررسی وضعیت سفارش<span wire:loading.delay wire:target="refreshOrderStatus" role="status" class="text-xs">در حال بررسی…</span></button>
                                    <button type="button" wire:click="showSection('services')" wire:loading.attr="disabled" wire:target="showSection" class="dg-btn-primary">سرویس‌های من</button>
                                </div>
                            @endif
                            <button type="button" wire:click="backToPlans" wire:target="backToPlans" wire:loading.attr="disabled" class="dg-btn-secondary mt-5">انتخاب سرویس دیگر</button>
                        </section>
                    @elseif ($selectedPlan === null)
                        @if ($planUnavailable || $quoteError || $orderError || $walletError)
                            <p role="alert" class="mb-5 rounded-2xl border border-[#F0E0C9] bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">
                                {{ $quoteError ?? $walletError ?? $orderError ?? 'این پلن در دسترس نیست. لطفاً یکی از پلن‌های موجود را انتخاب کنید.' }}
                            </p>
                        @endif
                        @if (count($catalogPresets) === 0 && count($catalogBuilders) === 0)
                            <section class="dg-empty">
                                در حال حاضر پلنی برای خرید موجود نیست.
                            </section>
                        @else
                            <div class="space-y-7">
                                @if (count($catalogPresets) > 0)
                                    <section aria-labelledby="reseller-ready-plans">
                                        <h2 id="reseller-ready-plans" class="text-lg font-extrabold text-[#1B2935]">📦 پلن‌های آماده</h2>
                                        <p class="mt-1 mb-4 text-xs leading-6 text-[#536C76]">حجم، مدت و قیمت مشخص؛ مناسب خرید سریع.</p>
                                        <div class="grid grid-cols-1 justify-items-center gap-3 sm:grid-cols-2 sm:gap-4">
                                            @foreach ($catalogPresets as $item)
                                            <article wire:key="live-plan-{{ $item->plan->id }}" data-tone="{{ ['teal', 'blue', 'sand'][$loop->index % 3] }}" class="dg-card dg-plan-card flex flex-col p-4 sm:p-5">
                                                <h2 class="break-words text-base font-extrabold text-[#1B2935]">{{ $item->plan->name }}</h2>
                                                <p class="mt-2 text-sm font-extrabold leading-7 text-[#354C58]">
                                                    {{ \App\Support\PersianCalendar::number((string) ( $item->plan->durationDays )) }} روز · {{ \App\Support\PersianCalendar::number((string) ( $item->plan->trafficGb === null ? 'حجم نامحدود' : number_format($item->plan->trafficGb).' گیگابایت' )) }}
                                                </p>
                                                <p class="dg-stat mt-4 text-[#087F73]" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($item->quote->totalPriceRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $item->quote->totalPriceRials % 10 === 0 ? '' : '.'.($item->quote->totalPriceRials % 10) )) }} <span class="text-xs font-medium text-[#536C76]">تومان</span></p>
                                                <p class="mt-1 text-xs text-[#536C76]">با تخفیف نمایندگی {{ \App\Support\PersianCalendar::number((string) ( $item->quote->discountPercent )) }}٪</p>
                                                <button type="button" wire:click="selectPlan({{ $item->plan->id }})" wire:target="selectPlan" wire:loading.attr="disabled" class="dg-btn-secondary mt-4 w-full">انتخاب پلن<span wire:loading.delay wire:target="selectPlan" role="status" class="text-xs font-semibold">در حال انتخاب…</span></button>
                                            </article>
                                            @endforeach
                                        </div>
                                    </section>
                                @endif
                                @if (count($catalogBuilders) > 0)
                                    <section aria-labelledby="reseller-custom-plans">
                                        <h2 id="reseller-custom-plans" class="text-lg font-extrabold text-[#1B2935]">🧩 پلن سفارشی</h2>
                                        <p class="mt-1 mb-4 text-xs leading-6 text-[#536C76]">حجم و مدت را متناسب با نیاز مشتری تنظیم کنید.</p>
                                        <div class="grid grid-cols-1 justify-items-center gap-3 sm:grid-cols-2 sm:gap-4">
                                            @foreach ($catalogBuilders as $builder)
                                            <article wire:key="live-builder-{{ $builder->id }}" data-tone="builder" class="dg-card dg-plan-card flex flex-col p-4 sm:p-5">
                                                <h2 class="break-words text-base font-extrabold text-[#1B2935]">{{ $builder->name }}</h2>
                                                <p class="mt-2 text-sm font-extrabold leading-7 text-[#354C58]">مدت دلخواه: {{ \App\Support\PersianCalendar::number((string) ( $builder->minDays )) }} تا {{ \App\Support\PersianCalendar::number((string) ( $builder->maxDays )) }} روز</p>
                                                <p class="mt-1 text-sm font-bold leading-7 text-[#354C58]">{{ \App\Support\PersianCalendar::number((string) ( $builder->kind === 'time' ? 'حجم نامحدود' : 'حجم دلخواه: '.number_format($builder->minGb).' تا '.number_format($builder->maxGb).' گیگابایت' )) }}</p>
                                                <p class="mt-5 text-sm font-semibold text-[#087F73]">قیمت بر اساس انتخاب شما</p>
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
                                <h2 class="text-base font-extrabold text-[#1B2935]">سفارش‌های اخیر من</h2>
                                <p class="mt-2 text-xs leading-6 text-[#536C76]">۹ سفارش در هر صفحه؛ برای جزئیات یا پرداخت، یک سفارش را انتخاب کنید.</p>
                                <div class="mt-3 divide-y divide-[#EFF2F4]">
                                    @foreach ($recentOrders as $order)
                                        <button type="button" wire:key="live-order-{{ $order->id }}" wire:click="openOrder({{ $order->id }})" wire:target="openOrder" wire:loading.attr="disabled"
                                            class="flex min-h-11 w-full items-center justify-between gap-3 rounded-lg py-2.5 text-right focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]">
                                            <span class="min-w-0">
                                                <span class="block break-words text-sm font-bold text-[#1B2935]">👤 {{ $recentOrderLabels[$order->id] ?? 'نام مشتری ثبت نشده' }}</span>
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
                                    <nav class="mt-4 flex items-center justify-between gap-3 border-t border-[#EFF2F4] pt-4" aria-label="صفحه‌بندی سفارش‌های اخیر">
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
                        <section class="dg-card p-5 sm:p-7">
                            <h2 class="text-xl font-extrabold text-[#1B2935]">{{ $selectedPlan->name }}</h2>
                            <p class="mt-2 text-xs text-[#536C76]">{{ $selectedPlan->mode === 'builder' ? 'حجم و مدت سرویس را مشخص کنید' : 'جزئیات پلن انتخاب‌شده' }}</p>

                            @if ($selectedPlan->mode === 'builder')
                                @if ($builderStep === 'volume' && $selectedPlan->kind !== 'time')
                                    <div wire:key="live-builder-volume-{{ $selectedPlan->id }}"
                                        x-data="{ value: {{ (int) $gbInput }}, min: {{ (int) $selectedPlan->minGb }}, max: {{ (int) $selectedPlan->maxGb }} }"
                                        class="mt-6">
                                        <p class="text-xs font-bold text-[#087F73]">مرحله ۱ از ۲ · حجم سرویس</p>
                                        <div class="mt-4 flex items-center justify-between gap-3">
                                            <label for="quote-gb" class="text-sm font-bold text-[#1B2935]">حجم موردنیاز را انتخاب کنید</label>
                                            <span class="shrink-0 text-lg font-extrabold tabular-nums text-[#087F73]" aria-live="off" x-text="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(value)) + ' گیگابایت'">{{ \App\Support\PersianCalendar::number((string) ( $gbInput )) }} گیگابایت</span>
                                        </div>
                                        <input id="quote-gb" type="range" name="volume_gb"
                                            min="{{ $selectedPlan->minGb }}" max="{{ $selectedPlan->maxGb }}" step="1"
                                            x-model.number="value" x-bind:aria-valuetext="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(value)) + ' گیگابایت'"
                                            aria-describedby="quote-gb-hint"
                                            class="mt-4 h-11 w-full cursor-pointer accent-[#14B8A6] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]" />
                                        <p id="quote-gb-hint" class="mt-1 flex justify-between gap-3 text-xs text-[#536C76]">
                                            <span>{{ \App\Support\PersianCalendar::number((string) ( number_format($selectedPlan->minGb) )) }} گیگ</span>
                                            <span>{{ \App\Support\PersianCalendar::number((string) ( number_format($selectedPlan->maxGb) )) }} گیگ</span>
                                        </p>
                                        <div class="mt-5 flex flex-wrap gap-2" role="group" aria-label="حجم‌های آماده">
                                            @foreach (array_unique([(int) $selectedPlan->minGb, 10, 20, 30, 50, 75, 100, 150, 250, (int) $selectedPlan->maxGb]) as $choice)
                                                @if ($choice >= $selectedPlan->minGb && $choice <= $selectedPlan->maxGb)
                                                    <button type="button" x-on:click="value = {{ $choice }}"
                                                        x-bind:aria-pressed="value === {{ $choice }} ? 'true' : 'false'"
                                                        x-bind:class="value === {{ $choice }} ? 'border-[#14B8A6] bg-[#E7F8F3] text-[#087F73]' : 'border-[#E7ECEF] bg-white text-[#354C58]'"
                                                        class="min-h-11 rounded-xl border px-3 py-2 text-sm font-bold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]">{{ \App\Support\PersianCalendar::number((string) ( $choice )) }} گیگ</button>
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
                                        <button type="button" x-on:click="$wire.chooseBuilderVolume(value)"
                                            wire:loading.attr="disabled" wire:target="chooseBuilderVolume"
                                            class="dg-btn-primary mt-6 w-full">ادامه · انتخاب مدت
                                            <span wire:loading.delay wire:target="chooseBuilderVolume" role="status" class="text-xs font-semibold">در حال بررسی…</span>
                                        </button>
                                    </div>
                                @elseif ($builderStep === 'days')
                                    <div wire:key="live-builder-days-{{ $selectedPlan->id }}"
                                        x-data="{ value: {{ (int) $daysInput }}, min: {{ (int) $selectedPlan->minDays }}, max: {{ (int) $selectedPlan->maxDays }} }"
                                        class="mt-6">
                                        <p class="text-xs font-bold text-[#087F73]">{{ $selectedPlan->kind === 'time' ? 'انتخاب مدت سرویس' : 'مرحله ۲ از ۲ · مدت سرویس' }}</p>
                                        <p class="mt-2 text-sm font-semibold text-[#536C76]">
                                            حجم: {{ \App\Support\PersianCalendar::number((string) ( $selectedPlan->kind === 'time' ? 'نامحدود' : number_format((int) $gbInput).' گیگابایت' )) }}
                                        </p>
                                        <div class="mt-4 flex items-center justify-between gap-3">
                                            <label for="quote-days" class="text-sm font-bold text-[#1B2935]">مدت سرویس را به روز مشخص کنید</label>
                                            <span class="shrink-0 text-lg font-extrabold tabular-nums text-[#087F73]" aria-live="off" x-text="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(value)) + ' روز'">{{ \App\Support\PersianCalendar::number((string) ( $daysInput )) }} روز</span>
                                        </div>
                                        <input id="quote-days" type="range" name="duration_days"
                                            min="{{ $selectedPlan->minDays }}" max="{{ $selectedPlan->maxDays }}" step="1"
                                            x-model.number="value" x-bind:aria-valuetext="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(value)) + ' روز'"
                                            aria-describedby="quote-days-hint"
                                            class="mt-4 h-11 w-full cursor-pointer accent-[#14B8A6] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]" />
                                        <p id="quote-days-hint" class="mt-1 flex justify-between gap-3 text-xs text-[#536C76]">
                                            <span>{{ \App\Support\PersianCalendar::number((string) ( $selectedPlan->minDays )) }} روز</span><span>{{ \App\Support\PersianCalendar::number((string) ( $selectedPlan->maxDays )) }} روز</span>
                                        </p>
                                        <div class="mt-5 flex flex-wrap gap-2" role="group" aria-label="مدت‌های آماده">
                                            @foreach (array_unique([(int) $selectedPlan->minDays, 7, 15, 30, 60, 90, 180, (int) $selectedPlan->maxDays]) as $choice)
                                                @if ($choice >= $selectedPlan->minDays && $choice <= $selectedPlan->maxDays)
                                                    <button type="button" x-on:click="value = {{ $choice }}"
                                                        x-bind:aria-pressed="value === {{ $choice }} ? 'true' : 'false'"
                                                        x-bind:class="value === {{ $choice }} ? 'border-[#14B8A6] bg-[#E7F8F3] text-[#087F73]' : 'border-[#E7ECEF] bg-white text-[#354C58]'"
                                                        class="min-h-11 rounded-xl border px-3 py-2 text-sm font-bold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]">{{ \App\Support\PersianCalendar::number((string) ( $choice )) }} روز</button>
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
                                            <button type="button" x-on:click="$wire.chooseBuilderDays(value)"
                                                wire:loading.attr="disabled" wire:target="chooseBuilderDays"
                                                class="dg-btn-primary flex-1">مشاهده قیمت نهایی
                                                <span wire:loading.delay wire:target="chooseBuilderDays" role="status" class="text-xs font-semibold">در حال محاسبه…</span>
                                            </button>
                                        </div>
                                    </div>
                                @else
                                    <div class="mt-6 rounded-2xl bg-[#F6F8FA] p-4">
                                        <p class="text-xs font-semibold text-[#536C76]">مشخصات انتخاب‌شده</p>
                                        <p class="mt-2 text-base font-extrabold text-[#1B2935]">
                                            {{ \App\Support\PersianCalendar::number((string) ( $selectedPlan->kind === 'time' ? 'حجم نامحدود' : number_format((int) $gbInput).' گیگابایت' )) }} · {{ \App\Support\PersianCalendar::number((string) ( $daysInput )) }} روز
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
                                @if ($builderError)
                                    <p role="alert" class="mt-4 rounded-2xl border border-[#F0E0C9] bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $builderError }}</p>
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

                            @if ($orderError)
                                <p role="alert" class="mt-5 rounded-2xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $orderError }}</p>
                            @endif

                            @if ($quoteError)
                                <p role="alert" class="mt-5 rounded-2xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $quoteError }}</p>
                            @elseif ($planQuote !== null)
                                <div class="dg-card-accent mt-6 p-5" aria-label="پیش‌فاکتور نمایندگی">
                                    <h3 class="text-base font-extrabold text-[#1B2935]">پیش‌فاکتور شما</h3>
                                    <p class="mt-2 text-xs leading-7 text-[#617380]">{{ \App\Support\PersianCalendar::number((string) ( $planQuote->durationDays )) }} روز · {{ \App\Support\PersianCalendar::number((string) ( $planQuote->trafficGb === null ? 'حجم نامحدود' : number_format($planQuote->trafficGb).' گیگابایت' )) }}</p>
                                    <div class="mt-5 flex items-center justify-between gap-3 text-sm text-[#536C76]">
                                        <span>قیمت اصلی</span><span dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($planQuote->publicPriceRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $planQuote->publicPriceRials % 10 === 0 ? '' : '.'.($planQuote->publicPriceRials % 10) )) }} تومان</span>
                                    </div>
                                    <div class="mt-3 flex items-center justify-between gap-3 text-sm text-[#087F73]">
                                        <span>تخفیف نمایندگی ({{ \App\Support\PersianCalendar::number((string) ( $planQuote->discountPercent )) }}٪)</span><span dir="ltr">− {{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($planQuote->discountRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $planQuote->discountRials % 10 === 0 ? '' : '.'.($planQuote->discountRials % 10) )) }} تومان</span>
                                    </div>
                                    <div class="mt-5 flex items-center justify-between gap-3 border-t border-[#CCEDE4] pt-4">
                                        <span class="text-sm font-extrabold text-[#1B2935]">مبلغ نهایی</span>
                                        <span class="dg-stat text-[#087F73]" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($planQuote->totalPriceRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $planQuote->totalPriceRials % 10 === 0 ? '' : '.'.($planQuote->totalPriceRials % 10) )) }} <span class="text-xs font-medium">تومان</span></span>
                                    </div>
                                </div>
                                <p class="mt-4 text-xs leading-7 text-[#536C76]">مبلغ هنگام ثبت سفارش دوباره بررسی می‌شود. ثبت سفارش به‌معنای پرداخت نیست.</p>
                                @if ($confirmedQuoteHash !== null && $orderIntentKey !== null)
                                    <div class="mt-6 border-t border-[#E7ECEF] pt-6">
                                        <label for="customer-username" class="mb-2 block text-sm font-bold text-[#1B2935]">نام مشتری</label>
                                        <input id="customer-username" aria-describedby="customer-username-hint" type="text" maxlength="60" autocomplete="off" dir="auto" wire:model="customerUsername"
                                            placeholder="مثلاً علی رضایی یا customer_01"
                                            class="dg-field min-h-12 px-4" />
                                        <p id="customer-username-hint" class="mt-2 text-xs leading-7 text-[#536C76]">برای شناسایی سرویس در پنل شما؛ نام دلخواه وارد کنید و نیازی به شماره تماس نیست.</p>
                                        <button type="button" wire:click="confirmOrder" wire:loading.attr="disabled"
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
                @elseif ($section === 'credit')
                    <div class="mb-6">
                        <h1 class="dg-heading">اعتبار من</h1>
                        <p class="mt-2 text-sm text-[#536C76]">موجودی و آخرین درخواست‌های شارژ</p>
                    </div>
                    <section class="dg-card-accent bg-gradient-to-bl from-[#E7F8F3] to-white p-7 md:p-9">
                        <p class="text-sm font-semibold text-[#087F73]">اعتبار قابل استفاده</p>
                        <p class="dg-stat mt-4 text-3xl" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($wallet->balanceRials, 10)) )) }} <span class="text-sm font-medium text-[#687987]">تومان</span></p>
                        <p class="mt-3 text-xs leading-7 text-[#617380]">مبلغ بر اساس تراکنش‌های ثبت‌شده حساب شما محاسبه شده است.</p>
                    </section>
                    <section class="dg-card mt-5 p-5 md:p-7" aria-label="افزایش اعتبار">
                        <h2 class="dg-heading">افزایش اعتبار</h2>
                        <p class="mt-2 text-sm leading-7 text-[#536C76]">برای افزایش اعتبار، بات فروش باز می‌شود. مبلغ شارژ را انتخاب و رسید را همان‌جا ارسال کنید.</p>
                        @if ($topupBotUrl !== null)
                            <a href="{{ $topupBotUrl }}" target="_blank" rel="noopener noreferrer"
                                x-on:click="const tg = window.Telegram?.WebApp; if (tg && tg.platform !== 'unknown' && typeof tg.openTelegramLink === 'function') { $event.preventDefault(); tg.openTelegramLink($el.href); }"
                                class="dg-btn-primary mt-5 min-h-12 w-full">
                                ➕ افزایش اعتبار در بات
                            </a>
                        @else
                            <p class="mt-4 rounded-xl bg-[#F6F8FA] p-4 text-sm leading-7 text-[#536C76]">امکان انتقال مستقیم به بات فعلاً فراهم نیست. از داخل بات فروش، «اعتبار من» را انتخاب کنید.</p>
                        @endif
                        <p class="mt-4 text-xs leading-7 text-[#536C76]">پس از تأیید رسید، به همین صفحه برگردید و «تازه‌سازی اعتبار» را بزنید تا موجودی جدید نمایش داده شود.</p>
                        <button type="button" wire:click="$refresh" wire:loading.attr="disabled" wire:target="$refresh"
                            class="dg-btn-secondary mt-3">تازه‌سازی اعتبار<span wire:loading.delay wire:target="$refresh" role="status" class="text-xs font-semibold">در حال تازه‌سازی…</span></button>
                    </section>
                    <section class="dg-card mt-5 p-5 md:p-7">
                        <h2 class="mb-3 text-base font-extrabold">درخواست‌های اخیر شارژ</h2>
                        @forelse ($wallet->topups as $topup)
                            @php
                                $topupStatus = match ($topup['status']) {
                                    'approved' => 'تأییدشده',
                                    'rejected' => 'ردشده',
                                    'pending' => 'در انتظار ارسال رسید',
                                    'submitted' => 'در انتظار بررسی واریز',
                                    default => 'وضعیت نامشخص',
                                };
                            @endphp
                            <div class="flex min-h-12 flex-wrap items-center justify-between gap-2 border-b border-[#F0F2F4] py-2.5 last:border-b-0">
                                <div class="min-w-0">
                                    <p class="text-sm font-bold text-[#1B2935]">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($topup['amount_rials'], 10)) )) }} تومان</p>
                                    <p class="mt-1 text-xs text-[#536C76]">{{ \App\Support\PersianCalendar::utcDateTime($topup['created_at']) }}</p>
                                </div>
                                <span class="dg-status" data-tone="{{ match ($topup['status']) { 'approved' => 'success', 'rejected' => 'danger', 'pending', 'submitted' => 'warning', default => 'neutral' } }}">{{ $topupStatus }}</span>
                            </div>
                        @empty
                            <p class="dg-empty">هنوز درخواست شارژی ثبت نشده است.</p>
                        @endforelse
                    </section>
                @elseif ($section === 'services')
                    <div class="mb-6">
                        <h1 class="dg-heading">سرویس‌های من</h1>
                        <p class="mt-2 text-sm text-[#536C76]">اشتراک‌های ثبت‌شده برای مشتریان شما</p>
                    </div>
                    @if ($selectedService !== null)
                        @php
                            $item = $selectedService->summary;
                            $localStatus = match ($item->status) {
                                'active' => 'فعال در سوابق',
                                'needs_review' => 'نیازمند بررسی',
                                'provisioning' => 'در حال آماده‌سازی',
                                'failed' => 'نیازمند پیگیری',
                                default => 'وضعیت نامشخص',
                            };
                        @endphp
                        <button type="button" wire:click="backToServices" wire:target="backToServices,confirmServiceStatus,confirmRenewalPayment" wire:loading.attr="disabled" class="dg-btn-secondary mb-5">→ بازگشت به سرویس‌ها</button>
                        <section class="dg-card p-5 sm:p-7">
                            <div class="flex flex-wrap items-start justify-between gap-4">
                                <div class="min-w-0">
                                    <p class="text-xs font-semibold text-[#087F73]">جزئیات سرویس</p>
                                    <h2 class="dg-heading mt-2 break-words">{{ $labels[$item->orderId] ?? $item->productName }}</h2>
                                    <p class="mt-2 text-sm text-[#536C76]">{{ $item->productName }}</p>
                                </div>
                                <span class="dg-status" data-tone="{{ match ($item->status) { 'failed' => 'danger', 'needs_review', 'provisioning' => 'warning', default => 'neutral' } }}">{{ $localStatus }}</span>
                            </div>
                            <div class="mt-6 grid grid-cols-2 gap-3">
                                <div class="rounded-2xl bg-[#F6F8FA] p-4">
                                    <p class="text-xs text-[#536C76]">مدت خریداری‌شده</p>
                                    <p class="mt-2 text-lg font-extrabold text-[#1B2935]">{{ \App\Support\PersianCalendar::number((string) ( number_format($item->durationDays) )) }} روز</p>
                                </div>
                                <div class="rounded-2xl bg-[#F6F8FA] p-4">
                                    <p class="text-xs text-[#536C76]">حجم خریداری‌شده</p>
                                    <p class="mt-2 text-lg font-extrabold text-[#1B2935]">{{ \App\Support\PersianCalendar::number((string) ( $item->trafficGb === null ? 'نامحدود' : number_format($item->trafficGb).' گیگابایت' )) }}</p>
                                </div>
                            </div>
                            <dl class="mt-5 space-y-3 border-t border-[#EFF2F4] pt-5 text-sm">
                                <div class="flex flex-wrap justify-between gap-2"><dt class="text-[#536C76]">شماره سفارش</dt><dd dir="ltr" class="font-bold text-[#1B2935]">#{{ \App\Support\PersianCalendar::number((string) ( $item->orderId )) }}</dd></div>
                                <div class="flex flex-wrap justify-between gap-2"><dt class="text-[#536C76]">تاریخ ثبت</dt><dd class="font-semibold text-[#1B2935]">{{ \App\Support\PersianCalendar::utcDateTime($item->orderedAt) }}</dd></div>
                            </dl>
                            <p class="mt-5 text-xs leading-7 text-[#536C76]">وضعیت بالا بر اساس اطلاعات ثبت‌شده است و الزاماً به معنی اتصال فعلی نیست.</p>
                        </section>

                        <section class="dg-card mt-5 p-5 sm:p-7" aria-label="وضعیت و مصرف سرویس">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h3 class="dg-heading">وضعیت و مصرف سرویس</h3>
                                    <p class="mt-2 text-xs leading-6 text-[#536C76]">وضعیت و مصرف هنگام درخواست از شبکه دریافت می‌شود.</p>
                                </div>
                                @if ($selectedService->canRequestLink)
                                    <button type="button" wire:click="refreshServiceUsage" wire:loading.attr="disabled" wire:target="refreshServiceUsage"
                                        class="dg-btn-secondary">بررسی وضعیت<span wire:loading.delay wire:target="refreshServiceUsage" role="status" class="text-xs font-semibold">در حال بررسی…</span></button>
                                @endif
                            </div>
                            @if ($serviceUsageError)
                                <p role="alert" class="mt-5 rounded-xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $serviceUsageError }}</p>
                            @elseif ($serviceLiveUsage !== null && $serviceUsageCheckedAt !== null)
                                <div class="mt-5 border-t border-[#EFF2F4] pt-5">
                                    <div class="flex flex-wrap items-center justify-between gap-3">
                                        <span class="text-sm text-[#536C76]">وضعیت بررسی‌شده</span>
                                        <span class="dg-status" data-tone="{{ match ($serviceLiveUsage['status']) { 'active' => 'success', 'expired', 'disabled', 'exhausted' => 'danger', 'limited' => 'warning', default => 'neutral' } }}">{{ match ($serviceLiveUsage['status']) {
                                            'active' => 'فعال',
                                            'expired' => 'منقضی‌شده',
                                            'disabled' => 'غیرفعال',
                                            'exhausted' => 'حجم تمام‌شده',
                                            'limited' => 'محدودشده',
                                            default => 'نامشخص',
                                        } }}</span>
                                    </div>
                                    <div class="mt-5 grid grid-cols-2 gap-3">
                                        <div class="rounded-2xl bg-[#F6F8FA] p-4">
                                            <p class="text-xs text-[#536C76]">حجم مصرف‌شده</p>
                                            <p class="mt-2 break-words text-lg font-extrabold text-[#1B2935]"><bdi class="dg-stat text-lg">{{ \App\Support\PersianCalendar::number((string) ( number_format($serviceLiveUsage['usedBytes'] / 1073741824, 2) )) }}</bdi> گیگابایت</p>
                                        </div>
                                        <div class="rounded-2xl bg-[#F6F8FA] p-4">
                                            <p class="text-xs text-[#536C76]">حجم باقی‌مانده</p>
                                            <p class="mt-2 break-words text-lg font-extrabold text-[#1B2935]">{{ \App\Support\PersianCalendar::number((string) ( $serviceLiveUsage['limitBytes'] === 0 ? 'بدون سقف' : number_format(max(0, $serviceLiveUsage['limitBytes'] - $serviceLiveUsage['usedBytes']) / 1073741824, 2).' گیگابایت' )) }}</p>
                                        </div>
                                    </div>
                                    <div class="mt-5 flex flex-wrap justify-between gap-2 text-sm"><span class="text-[#536C76]">تاریخ انقضا</span><span class="font-bold text-[#1B2935]">{{ \App\Support\PersianCalendar::utcDateTime($serviceLiveUsage['expireAt']) }}</span></div>
                                    <p class="mt-4 text-xs leading-7 text-[#536C76]">آخرین بررسی: {{ \App\Support\PersianCalendar::utcDateTime($serviceUsageCheckedAt) }} · این اطلاعات لحظه‌ای به‌روز نمی‌شوند.</p>
                                </div>
                            @else
                                <p class="mt-5 rounded-2xl bg-[#F6F8FA] p-4 text-sm leading-7 text-[#536C76]">
                                    {{ $selectedService->canRequestLink ? 'برای دریافت وضعیت، مصرف و تاریخ انقضا، «بررسی وضعیت» را بزنید.' : 'اطلاعات به‌روز این سرویس فعلاً قابل دریافت نیست.' }}
                                </p>
                            @endif
                        </section>

                        @if ($serviceDetailError)
                            <p role="alert" class="mt-3 text-sm text-[#8e2929]">{{ $serviceDetailError }}</p>
                        @endif
                        <button type="button" wire:click="buySimilarService" wire:loading.attr="disabled" wire:target="buySimilarService" class="dg-btn-secondary mt-4 w-full">خرید مشابه برای مشتری جدید</button>
                        <details class="dg-card mt-5 p-5" aria-label="یادآوری تمدید">
                            <summary class="cursor-pointer text-sm font-bold">یادآوری تمدید</summary>
                            <p class="mt-2 text-xs leading-7 text-[#536C76]">متن را کپی کنید و برای مشتری بفرستید.</p>
                            @if ($serviceReminderText !== null)
                                <div class="mt-3" x-data="{ copied: false, copyError: false }">
                                    <textarea readonly x-ref="reminder" aria-label="متن یادآوری تمدید" class="dg-field w-full text-sm" rows="4">{{ $serviceReminderText }}</textarea>
                                    <button type="button" class="dg-btn-primary mt-3" x-on:click="copied = false; copyError = false; const fallback = () => { try { $refs.reminder.select(); return document.execCommand('copy') } catch (error) { return false } }; if (navigator.clipboard?.writeText) { navigator.clipboard.writeText($refs.reminder.value).then(() => copied = true).catch(() => { copied = fallback(); copyError = !copied }) } else { copied = fallback(); copyError = !copied }">کپی متن یادآوری تمدید</button>
                                    <p x-cloak x-show="copied" role="status" class="mt-2 text-xs">کپی شد.</p>
                                    <p x-cloak x-show="copyError" role="status" class="mt-2 text-xs">کپی خودکار ممکن نشد؛ متن را انتخاب و دستی کپی کنید.</p>
                                </div>
                            @else
                                <p class="mt-2 text-xs text-[#536C76]">پس از بررسی موفق وضعیت سرویس، متن یادآوری برای سرویس فعال یا منقضی در دسترس است.</p>
                            @endif
                            @if ($selectedService->canRequestLink)
                                <button type="button" wire:click="refreshServiceUsage" wire:loading.attr="disabled" wire:target="refreshServiceUsage" class="dg-btn-secondary mt-3">بررسی و تازه‌سازی متن</button>
                            @endif
                        </details>

                        @if ($renewalAvailable || $renewalOrder !== null)
                            <section class="dg-card mt-5 p-5 sm:p-7" aria-label="تمدید سرویس">
                                <h3 class="dg-heading">تمدید سرویس</h3>
                                <p class="mt-2 text-xs leading-7 text-[#536C76]">تمدید روی همین اشتراک انجام می‌شود؛ لینک و تنظیمات اتصال مشتری تغییر نمی‌کند.</p>

                                @if ($renewalShortfallRials !== null && $renewalOrder?->status === 'pending_payment')
                                    <x-live.credit-shortfall :amount="$renewalShortfallRials" :url="$topupBotUrl" />
                                @endif
                                @if ($renewalError)
                                    <p role="alert" class="mt-5 rounded-xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $renewalError }}</p>
                                @endif

                                @if ($renewalOrder !== null)
                                    @php
                                        $renewalStatus = match ($renewalOrder->status) {
                                            'pending_payment' => 'در انتظار پرداخت',
                                            'paid' => 'پرداخت ثبت‌شده؛ تمدید در انتظار اعمال',
                                            'fulfilled' => 'تمدید در سوابق تکمیل شده است',
                                            'needs_review' => 'نیازمند بررسی',
                                            'failed' => 'نیازمند پیگیری',
                                            default => 'وضعیت سفارش را بررسی کنید',
                                        };
                                    @endphp
                                    <div class="mt-5 rounded-2xl bg-[#F6F8FA] p-4 text-sm">
                                        <p class="font-bold text-[#1B2935]">آخرین سفارش تمدید #{{ \App\Support\PersianCalendar::number((string) ( $renewalOrder->id )) }}</p>
                                        <p class="dg-status mt-2" data-tone="{{ match ($renewalOrder->status) { 'needs_review', 'pending_payment', 'paid' => 'warning', 'failed' => 'danger', default => 'neutral' } }}">{{ $renewalStatus }}</p>
                                        <div class="mt-3 flex flex-wrap justify-between gap-2 border-t border-[#E7ECEF] pt-3">
                                            <span class="text-[#536C76]">مبلغ سفارش</span>
                                            <span class="font-bold text-[#087F73]">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($renewalOrder->totalPriceRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $renewalOrder->totalPriceRials % 10 === 0 ? '' : '.'.($renewalOrder->totalPriceRials % 10) )) }} تومان</span>
                                        </div>
                                    </div>
                                    @if ($renewalOrder->status === 'paid')
                                        <p class="mt-3 text-xs leading-7 text-[#536C76]">مبلغ از اعتبار کسر شده است؛ اعمال تمدید در شبکه ممکن است زمان ببرد. از پرداخت مجدد خودداری کنید.</p>
                                    @elseif ($renewalOrder->status === 'pending_payment')
                                        <p class="mt-3 text-xs leading-7 text-[#536C76]">تا زمان تأیید پرداخت، مبلغی از اعتبار شما کسر نمی‌شود.</p>
                                        @if ($renewalConfirmToken !== null && $renewalConfirmAmountRials !== null && $renewalConfirmBalanceRials !== null)
                                            <div class="dg-card-accent mt-5 p-4 text-sm">
                                                <h4 class="font-extrabold text-[#1B2935]">تأیید پرداخت تمدید</h4>
                                                 <p class="mt-2 break-words text-xs leading-6 text-[#536C76]">تمدید سرویس «{{ $labels[$item->orderId] ?? $item->productName }}» · سفارش #{{ \App\Support\PersianCalendar::number((string) ( $renewalOrder->id )) }}</p>
                                                <div class="mt-4 flex justify-between gap-2"><span>مبلغ برداشت</span><span class="font-bold">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($renewalConfirmAmountRials, 10)) )) }} تومان</span></div>
                                                <div class="mt-3 flex justify-between gap-2"><span>اعتبار فعلی</span><span class="font-bold">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($renewalConfirmBalanceRials, 10)) )) }} تومان</span></div>
                                                <div class="mt-3 flex justify-between gap-2 border-t border-[#CCEDE4] pt-3"><span>اعتبار پس از پرداخت</span><span class="font-bold">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($renewalConfirmBalanceRials - $renewalConfirmAmountRials, 10)) )) }} تومان</span></div>
                                                <p class="mt-3 text-xs leading-6 text-[#536C76]">با تأیید، مبلغ فقط یک بار برداشت می‌شود. تمدید سرویس پس از پردازش جداگانه تکمیل خواهد شد.</p>
                                                <button type="button" wire:click="confirmRenewalPayment" wire:loading.attr="disabled" wire:target="confirmRenewalPayment" class="dg-btn-primary mt-5 min-h-12 w-full">تأیید و پرداخت تمدید<span wire:loading.delay wire:target="confirmRenewalPayment" role="status" class="text-xs font-semibold">در حال ثبت پرداخت…</span></button>
                                                <button type="button" wire:click="cancelRenewal" wire:target="cancelRenewal,confirmRenewalPayment,createServiceRenewal" wire:loading.attr="disabled" class="dg-btn-secondary mt-3 w-full">انصراف</button>
                                            </div>
                                        @elseif (config('sales.renewal_enabled', false) === true && config('sales.wallet_settlement_enabled') === true)
                                            <button type="button" wire:click="prepareRenewalPayment" wire:loading.attr="disabled" wire:target="prepareRenewalPayment" class="dg-btn-primary mt-5 min-h-12 w-full">پرداخت تمدید با اعتبار<span wire:loading.delay wire:target="prepareRenewalPayment" role="status" class="text-xs font-semibold">در حال بررسی اعتبار…</span></button>
                                        @else
                                            <p class="mt-4 text-xs text-[#536C76]">پرداخت تمدید فعلاً در دسترس نیست.</p>
                                        @endif
                                    @endif
                                @endif

                                @if ($renewalPreview !== null)
                                    <div class="dg-card-accent mt-5 p-5">
                                        <h4 class="text-sm font-extrabold text-[#1B2935]">پیشنهاد تمدید</h4>
                                        <p class="mt-3 text-sm text-[#536C76]">{{ $renewalPreview['name'] }} · {{ \App\Support\PersianCalendar::number((string) ( number_format($renewalPreview['days']) )) }} روز{{ \App\Support\PersianCalendar::number((string) ( $renewalPreview['gb'] === null ? ' · حجم نامحدود' : ' · '.number_format($renewalPreview['gb']).' گیگابایت' )) }}</p>
                                        <p class="dg-stat mt-4">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($renewalPreview['amount'], 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $renewalPreview['amount'] % 10 === 0 ? '' : '.'.($renewalPreview['amount'] % 10) )) }} <span class="text-xs font-medium">تومان</span></p>
                                        <p class="mt-3 text-xs leading-7 text-[#536C76]">مبلغ با نرخ فعلی محاسبه شده است. ثبت سفارش به‌معنای پرداخت نیست.</p>
                                        @if (config('sales.renewal_enabled', false) === true)
                                            <button type="button" wire:click="createServiceRenewal" wire:loading.attr="disabled" wire:target="createServiceRenewal" class="dg-btn-primary mt-5 min-h-12 w-full">ثبت سفارش تمدید بدون پرداخت<span wire:loading.delay wire:target="createServiceRenewal" role="status" class="text-xs font-semibold">در حال ثبت سفارش…</span></button>
                                        @else
                                            <p class="mt-4 text-xs text-[#845C23]">ثبت سفارش تمدید فعلاً در دسترس نیست.</p>
                                        @endif
                                        <button type="button" wire:click="cancelRenewal" wire:target="cancelRenewal,confirmRenewalPayment,createServiceRenewal" wire:loading.attr="disabled" class="dg-btn-secondary mt-3 w-full">بازگشت</button>
                                    </div>
                                @elseif ($renewalAvailable && ($renewalOrder === null || ! in_array($renewalOrder->status, ['pending_payment', 'paid'], true)))
                                    <button type="button" wire:click="previewServiceRenewal" wire:loading.attr="disabled" wire:target="previewServiceRenewal" class="dg-btn-secondary mt-5 min-h-12 w-full">بررسی قیمت تمدید<span wire:loading.delay wire:target="previewServiceRenewal" role="status" class="text-xs font-semibold">در حال بررسی قیمت…</span></button>
                                @endif
                            </section>
                        @endif
                    <section class="dg-card mt-5 p-5 sm:p-7" aria-label="اطلاعات اتصال">
                            <h3 class="dg-heading">اطلاعات اتصال</h3>
                            <p class="mt-2 text-xs leading-7 text-[#536C76]">لینک اتصال مخصوص این سرویس است. آن را فقط برای مشتری خود ارسال کنید.</p>
                            @if ($serviceConnectionError)
                                <p role="alert" class="mt-4 rounded-xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $serviceConnectionError }}</p>
                            @endif
                            @if ($serviceSubscriptionUrl !== null && $serviceQrDataUri !== null)
                                <div class="mt-5" x-data="{ copied: false, copyError: false, copying: false }">
                                    <div class="flex justify-center rounded-2xl bg-white p-4">
                                        <img src="{{ $serviceQrDataUri }}" alt="کد QR اتصال سرویس" width="240" height="240" class="h-auto w-full max-w-[240px]" />
                                    </div>
                                    <label for="live-subscription-url" class="mt-4 block text-xs font-semibold text-[#536C76]">لینک اشتراک</label>
                                    <input id="live-subscription-url" type="text" x-ref="connectionLink" readonly dir="ltr"
                                        value="{{ $serviceSubscriptionUrl }}"
                                        class="dg-field mt-2 bg-[#F6F8FA] text-left text-xs"
                                        x-on:focus="$el.select()">
                                    <div class="mt-4 grid grid-cols-2 gap-3">
                                        <button type="button"
                                            x-on:click="if (copying) return; copying = true; copied = false; copyError = false; const fallback = () => { try { $refs.connectionLink.select(); return document.execCommand('copy') } catch (error) { return false } }; if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') { navigator.clipboard.writeText($refs.connectionLink.value).then(() => copied = true).catch(() => { copied = fallback(); copyError = ! copied }).finally(() => copying = false) } else { copied = fallback(); copyError = ! copied; copying = false }"
                                            x-bind:disabled="copying" class="dg-btn-primary min-h-12"><span x-show="!copying">کپی لینک</span><span x-cloak x-show="copying">در حال کپی…</span></button>
                                        <button type="button" wire:click="hideServiceConnection" wire:target="hideServiceConnection,revealServiceConnection" wire:loading.attr="disabled"
                                            class="dg-btn-secondary min-h-12">پنهان کردن</button>
                                    </div>
                                    <p x-cloak x-show="copied" role="status" class="mt-3 text-xs font-semibold text-[#087F73]">لینک کپی شد.</p>
                                    <p x-cloak x-show="copyError" role="alert" class="mt-3 text-xs leading-6 text-[#8e2929]">کپی خودکار ممکن نشد. لینک را انتخاب و دستی کپی کنید.</p>
                                </div>
                            @elseif ($selectedService->canRequestLink)
                                <button type="button" wire:click="revealServiceConnection" wire:loading.attr="disabled" wire:target="revealServiceConnection"
                                    class="dg-btn-secondary mt-5 min-h-12 w-full">مشاهده اطلاعات اتصال<span wire:loading.delay wire:target="revealServiceConnection" role="status" class="text-xs font-semibold">در حال دریافت…</span></button>
                            @else
                                <p class="mt-4 rounded-xl bg-[#F6F8FA] p-4 text-sm leading-7 text-[#536C76]">لینک اتصال این سرویس فعلاً در دسترس نیست.</p>
                            @endif
                        </section>

                        @if ($resellerServiceStatusEnabled === true
                            && (($serviceLiveUsage['status'] ?? null) === 'active'
                                || ($serviceLiveUsage['status'] ?? null) === 'disabled'
                                || $serviceStatusConfirmToken !== null || $serviceStatusNotice !== null || $serviceStatusError !== null))
                            <section class="dg-card mt-5 p-5 sm:p-7" aria-label="مدیریت سرویس">
                                <h3 class="dg-heading">مدیریت سرویس</h3>
                                <p class="mt-2 text-xs leading-7 text-[#536C76]">توقف موقت اتصال، زمان انقضا و حجم سرویس را تغییر نمی‌دهد.</p>
                                @if ($serviceStatusError)
                                    <p role="alert" class="mt-4 rounded-xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $serviceStatusError }}</p>
                                @endif
                                @if ($serviceStatusNotice)
                                    <p role="status" class="mt-4 rounded-xl bg-[#EAF8F4] p-4 text-sm leading-7 text-[#087F73]">{{ $serviceStatusNotice }}</p>
                                @endif
                                @if ($serviceStatusConfirmToken !== null)
                                    <div class="mt-5 rounded-2xl border border-[#E7ECEF] bg-[#F6F8FA] p-4">
                                        <p class="text-sm font-bold text-[#1B2935]">تأیید {{ $serviceStatusConfirmMode === 'disable' ? 'غیرفعال‌سازی' : 'فعال‌سازی مجدد' }}</p>
                                        <p class="mt-2 break-words text-xs leading-7 text-[#536C76]">{{ $serviceStatusConfirmMode === 'disable' ? 'غیرفعال‌سازی' : 'فعال‌سازی مجدد' }} فقط برای سرویس «{{ $labels[$item->orderId] ?? $item->productName }}» (سفارش #{{ \App\Support\PersianCalendar::number((string) ( $item->orderId )) }}) درخواست می‌شود. نتیجه را با «بررسی وضعیت» دنبال کنید.</p>
                                        <div class="mt-4 flex flex-wrap gap-3">
                                            <button type="button" wire:click="confirmServiceStatus" wire:loading.attr="disabled" wire:target="confirmServiceStatus"
                                                class="dg-btn-primary">تأیید درخواست<span wire:loading.delay wire:target="confirmServiceStatus" role="status" class="text-xs font-semibold">در حال ثبت درخواست…</span></button>
                                            <button type="button" wire:click="cancelServiceStatus" wire:target="cancelServiceStatus,confirmServiceStatus" wire:loading.attr="disabled" class="dg-btn-secondary">انصراف</button>
                                        </div>
                                    </div>
                                @elseif (($serviceLiveUsage['status'] ?? null) === 'active')
                                    <button type="button" wire:click="prepareServiceStatus('disable')" wire:loading.attr="disabled" wire:target="prepareServiceStatus"
                                        class="dg-btn-secondary mt-5">⏸️ غیرفعال‌سازی سرویس<span wire:loading.delay wire:target="prepareServiceStatus" role="status" class="text-xs font-semibold">در حال بررسی…</span></button>
                                @elseif (($serviceLiveUsage['status'] ?? null) === 'disabled')
                                    @if ($serviceStatusCanResume)
                                        <button type="button" wire:click="prepareServiceStatus('enable')" wire:loading.attr="disabled" wire:target="prepareServiceStatus"
                                            class="dg-btn-primary mt-5">✅ فعال‌سازی مجدد<span wire:loading.delay wire:target="prepareServiceStatus" role="status" class="text-xs font-semibold">در حال بررسی…</span></button>
                                    @else
                                        <p class="mt-4 rounded-xl bg-[#F6F8FA] p-4 text-xs leading-7 text-[#536C76]">فعال‌سازی این سرویس نیازمند بررسی پشتیبانی است.</p>
                                    @endif
                                @endif
                            </section>
                        @endif

                        <section class="dg-card mt-5 p-5 sm:p-7" aria-label="نام مشتری">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div>
                                    <h3 class="dg-heading">نام مشتری</h3>
                                    <p class="mt-2 text-xs leading-6 text-[#536C76]">این نام فقط برای مدیریت سرویس‌های شماست.</p>
                                </div>
                                @if (! $editingServiceLabel)
                                    <button type="button" wire:click="editServiceLabel" wire:target="editServiceLabel" wire:loading.attr="disabled"
                                        class="dg-btn-secondary">ویرایش نام<span wire:loading.delay wire:target="editServiceLabel" role="status" class="text-xs font-semibold">در حال آماده‌سازی…</span></button>
                                @endif
                            </div>
                            @if ($serviceLabelError)
                                <p role="alert" class="mt-4 rounded-xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $serviceLabelError }}</p>
                            @endif
                            @if ($serviceLabelNotice)
                                <p role="status" class="mt-4 text-sm font-semibold text-[#087F73]">{{ $serviceLabelNotice }}</p>
                            @endif
                            @if ($editingServiceLabel)
                                <form wire:submit="saveServiceLabel" class="mt-5 space-y-3">
                                    <label for="live-customer-label" class="block text-sm font-semibold text-[#1B2935]">نام مشتری</label>
                                    <input id="live-customer-label" aria-describedby="live-customer-label-hint" type="text" wire:model="serviceLabelInput" maxlength="60" autocomplete="off"
                                        placeholder="مثلاً: مشتری شماره ۱"
                                        class="dg-field min-h-12 px-4">
                                    <p id="live-customer-label-hint" class="text-xs leading-6 text-[#536C76]">حداکثر ۶۰ نویسه · خالی بگذارید تا نام اختصاصی حذف شود.</p>
                                    <div class="flex flex-wrap gap-3">
                                        <button type="submit" wire:loading.attr="disabled" wire:target="saveServiceLabel"
                                            class="dg-btn-primary"><span>ذخیره نام</span><span wire:loading.delay wire:target="saveServiceLabel" role="status" class="text-xs font-semibold">در حال ذخیره…</span></button>
                                        <button type="button" wire:click="cancelServiceLabel" wire:target="cancelServiceLabel" wire:loading.attr="disabled"
                                            class="dg-btn-secondary">انصراف</button>
                                    </div>
                                </form>
                            @endif
                        </section>

                        @else
                        @if ($serviceDetailError)
                            <p role="alert" class="mb-5 rounded-xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $serviceDetailError }}</p>
                        @endif
                    <form wire:submit="searchServices" class="dg-card mb-5 p-4" aria-label="جست‌وجوی سرویس‌ها">
                        <label for="service-search" class="mb-2 block text-sm font-semibold">جست‌وجو با نام مشتری</label>
                        <div class="flex flex-wrap gap-2">
                            <input id="service-search" type="search" wire:model="serviceSearchInput" maxlength="60" dir="auto" autocomplete="off"
                                placeholder="نام یا نام کاربری مشتری" class="dg-field min-w-0 flex-1" aria-describedby="service-search-hint">
                            <button type="submit" wire:loading.attr="disabled" wire:target="searchServices" class="dg-btn-primary">جست‌وجو</button>
                            @if ($serviceSearchTerm !== '')
                                <button type="button" wire:click="clearServiceSearch" wire:loading.attr="disabled" wire:target="clearServiceSearch,searchServices" class="dg-btn-secondary">نمایش همه</button>
                            @endif
                        </div>
                        <p id="service-search-hint" class="mt-2 text-xs text-[#536C76]">جست‌وجو در نام‌های ثبت‌شده مشتریان شما</p>
                        <p wire:loading.delay wire:target="searchServices,clearServiceSearch" role="status" class="mt-2 text-xs">در حال جست‌وجو…</p>
                        @if ($serviceSearchError)
                            <p role="alert" class="mt-2 text-sm text-[#8e2929]">{{ $serviceSearchError }}</p>
                        @endif
                        @if ($serviceSearchTerm !== '')
                            <p class="mt-2 text-xs text-[#536C76]">نتایج برای «{{ $serviceSearchTerm }}»</p>
                        @endif
                    </form>
                    <div class="mb-5 grid grid-cols-2 gap-3">
                        <section class="dg-card flex min-h-32 flex-col items-center justify-between gap-3 p-4 text-center">
                            <p class="text-xs font-semibold leading-5 text-[#536C76]">کل سرویس‌ها</p>
                            <p class="dg-stat block w-full text-center text-2xl sm:text-3xl">{{ \App\Support\PersianCalendar::number((string) ( number_format($counts['total']) )) }}</p>
                        </section>
                        <section class="dg-card flex min-h-32 flex-col items-center justify-between gap-3 p-4 text-center">
                            <p class="text-xs font-semibold leading-5 text-[#536C76]">فعال در سوابق داخلی</p>
                            <p class="dg-stat block w-full text-center text-2xl sm:text-3xl">{{ \App\Support\PersianCalendar::number((string) ( number_format($counts['activeRecorded']) )) }}</p>
                        </section>
                    </div>
                    <div class="mb-4 flex flex-wrap items-center gap-3">
                        <button type="button" wire:click="checkServiceExpiries" wire:target="checkServiceExpiries" wire:loading.attr="disabled" class="dg-btn-secondary">📡 بررسی وضعیت</button>
                        <span class="text-xs text-[#536C76]">فقط سرویس‌های همین صفحه بررسی می‌شوند.</span>
                        @if ($checkedExpiry !== null)
                            <span class="text-xs text-[#536C76]">آخرین بررسی: {{ \App\Support\PersianCalendar::utcDateTime($checkedExpiry['checkedAt']) }}</span>
                            <span class="text-sm font-semibold text-[#1B2935]">⏳ انقضا تا ۳ روز: {{ \App\Support\PersianCalendar::number((string) ( number_format($checkedExpiry['count']) )) }}</span>
                            @if ($checkedExpiry['unknown'] > 0)
                                <span class="text-xs text-[#536C76]">⚪ نامشخص: {{ \App\Support\PersianCalendar::number((string) ( number_format($checkedExpiry['unknown']) )) }}</span>
                            @endif
                        @endif
                        <span wire:loading.delay wire:target="checkServiceExpiries" role="status" class="text-xs text-[#536C76]">در حال بررسی…</span>
                        @if ($serviceExpiryError)
                            <span role="alert" class="text-xs text-[#8e2929]">{{ $serviceExpiryError }}</span>
                        @endif
                    </div>
                    <div class="space-y-3">
                        @forelse ($services as $service)
                            @php
                                $serviceStatus = match ($service->status) {
                                    'active' => 'فعال در سوابق',
                                    'needs_review' => 'نیازمند بررسی',
                                    'provisioning' => 'در حال آماده‌سازی',
                                    'failed' => 'نیازمند پیگیری',
                                    default => 'نامشخص',
                                };
                            @endphp
                            <article wire:key="live-service-{{ $service->orderId }}" class="dg-card p-4 sm:p-5">
                                <div class="flex flex-wrap items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <h2 class="break-words text-base font-extrabold text-[#1B2935]">{{ $labels[$service->orderId] ?? 'نام مشتری ثبت نشده' }}</h2>
                                        <p class="mt-1 break-words text-xs leading-6 text-[#536C76]">{{ $service->productName }} · {{ \App\Support\PersianCalendar::number((string) ( $service->durationDays )) }} روز{{ \App\Support\PersianCalendar::number((string) ( $service->trafficGb === null ? '' : ' · '.number_format($service->trafficGb).' گیگابایت' )) }}</p>
                                    </div>
                                    <span class="dg-status" data-tone="{{ match ($service->status) { 'failed' => 'danger', 'needs_review', 'provisioning' => 'warning', default => 'neutral' } }}">{{ $serviceStatus }}</span>
                                </div>
                                <p class="mt-2 break-words text-xs leading-6 text-[#536C76]">شماره سفارش: <span dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( $service->orderId )) }}</span> · تاریخ ثبت: {{ \App\Support\PersianCalendar::utcDateTime($service->orderedAt) }}</p>
                                @if (isset($checkedExpiry['statuses'][$service->orderId]))
                                <p class="mt-2 text-sm font-semibold text-[#1B2935]">{{ $checkedExpiry['statuses'][$service->orderId] }}</p>
                            @endif
                            @if (($checkedExpiry['remaining'][$service->orderId] ?? null) !== null)
                                    <p class="mt-2 text-xs font-semibold text-[#845C23]">⏳ {{ \App\Support\PersianCalendar::number((string) ( $checkedExpiry['remaining'][$service->orderId] )) }} تا انقضا</p>
                                @endif
                                <button type="button" wire:click="openService({{ $service->orderId }})" wire:target="openService" wire:loading.attr="disabled"
                                    class="dg-btn-secondary mt-3 w-full sm:w-auto">مشاهده جزئیات</button>
                            </article>
                        @empty
                            <section class="dg-empty">
                                {{ $serviceSearchTerm !== '' ? 'سرویسی با این نام پیدا نشد. نام دیگری جست‌وجو کنید یا «نمایش همه» را بزنید.' : 'هنوز سرویسی برای نمایش ندارید.' }}
                            </section>
                        @endforelse
                    </div>
                    @if ($serviceCursor !== null)
                        <button type="button" wire:click="firstServices" wire:target="firstServices" wire:loading.attr="disabled" class="dg-btn-secondary mt-5">بازگشت به اولین صفحه<span wire:loading.delay wire:target="firstServices" role="status" class="text-xs font-semibold">در حال بازگشت…</span></button>
                    @endif
                    @if ($nextServiceCursor !== null)
                        <button type="button" wire:click="nextServices({{ $nextServiceCursor }})" wire:target="nextServices" wire:loading.attr="disabled" class="dg-btn-primary mt-5">نمایش سرویس‌های بیشتر<span wire:loading.delay wire:target="nextServices" role="status" class="text-xs font-semibold">در حال دریافت…</span></button>
                    @endif
                    <p class="mt-5 text-xs leading-7 text-[#536C76]">این وضعیت‌ها از سوابق ثبت‌شده‌اند، نه بررسی لحظه‌ای اتصال.</p>
                    @endif
                @elseif ($section === 'reports')
                    <section aria-labelledby="report-page-title">
                        <div class="mb-6 flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between">
                            <div class="min-w-0">
                                <p class="mb-1 text-xs font-semibold text-[#087F73]">عملکرد نمایندگی</p>
                                <h1 id="report-page-title" class="dg-heading">گزارش فروش</h1>
                                <p class="mt-2 text-sm leading-7 text-[#617380]">مرور خریدها و تمدیدهای پرداخت‌شده به دناگیت</p>
                            </div>
                            <div class="shrink-0">
                                <p class="mb-2 text-xs font-semibold text-[#617380]">بازه گزارش</p>
                                <div class="inline-flex gap-1 rounded-2xl border border-[#E7ECEF] bg-white p-1" role="group" aria-label="بازه گزارش">
                                    @foreach ([7, 30, 0] as $days)
                                        <button type="button" wire:click="selectReportDays({{ $days }})" wire:target="selectReportDays" wire:loading.attr="disabled"
                                            class="{{ $report['days'] === $days ? 'dg-btn-primary' : 'dg-btn-secondary' }} min-w-0 px-3 transition-colors sm:min-w-24 sm:px-4"
                                            aria-pressed="{{ $report['days'] === $days ? 'true' : 'false' }}">
                                            {{ \App\Support\PersianCalendar::number((string) ( $days === 0 ? 'از ابتدا' : $days.' روز' )) }}
                                        </button>
                                    @endforeach
                                </div>
                                <p wire:loading.delay wire:target="selectReportDays" role="status" class="mt-2 text-xs font-semibold text-[#087F73]">در حال دریافت گزارش…</p>
                            </div>
                        </div>

                        <section class="dg-card-accent relative overflow-hidden bg-gradient-to-bl from-[#E4F8F1] via-[#F4FBF8] to-white p-6 sm:p-8" aria-labelledby="report-revenue-title">
                            <div class="pointer-events-none absolute -left-14 -top-20 h-52 w-52 rounded-full border-[24px] border-[#C9ECE2]/60" aria-hidden="true"></div>
                            <div class="relative z-10 flex flex-col gap-6 sm:flex-row sm:items-end sm:justify-between">
                                <div class="min-w-0">
                                    <p class="text-xs font-bold text-[#087F73]">خلاصه عملکرد فروش</p>
                                    <h2 id="report-revenue-title" class="mt-2 text-base font-extrabold text-[#1B2935]">مجموع خرید و تمدید از دناگیت</h2>
                                    <p class="dg-stat dg-report-revenue mt-3 block" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($report['revenueRials'], 10)) )) }}</p>
                                    <p class="mt-1 text-sm font-semibold text-[#536C76]">تومان</p>
                                </div>
                                <div class="min-w-0 sm:max-w-56 sm:text-left">
                                    <span class="dg-status" data-tone="success">{{ \App\Support\PersianCalendar::number((string) ( $report['days'] === 0 ? 'از ابتدا' : 'بازه '.$report['days'].' روزه' )) }}</span>
                                    <p class="mt-3 break-words text-xs leading-7 text-[#536C76]">
                                        {{ \App\Support\PersianCalendar::date($report['from']) }} تا {{ \App\Support\PersianCalendar::date($report['to']) }}
                                        <span class="whitespace-nowrap">(تهران)</span>
                                    </p>
                                </div>
                            </div>
                        </section>

                        <section class="mt-5" aria-label="شاخص‌های فروش و حساب">
                            <div class="grid grid-cols-3 gap-2.5 sm:gap-3">
                                @foreach ([
                                    ['خریدهای جدید', $report['sales'], true],
                                    ['تمدیدها', $report['renewals'], true],
                                    ['تراکنش‌های تأییدشده', $report['transactions'], true],
                                    ['سفارش‌های در انتظار پرداخت', $report['pending'], false],
                                    ['کل سرویس‌های ثبت‌شده', $report['services'], false],
                                    ['سرویس‌های دارای نام', $report['namedServices'], false],
                                ] as [$label, $value, $isHistorical])
                                    <x-live.report-metric :label="$label" :value="$value" :historical="$isHistorical" />
                                @endforeach
                            </div>
                        </section>
                        <p class="mt-5 text-xs leading-7 text-[#536C76]">مبالغ، پرداخت شما به دناگیت هستند؛ فروش به مشتری یا سود شما را نشان نمی‌دهند. آمار خرید مربوط به بازه انتخابی است؛ سفارش‌های در انتظار پرداخت و تعداد سرویس‌ها، وضعیت فعلی حساب را نشان می‌دهند.</p>

                        {{-- Radar is fetched only when visible; the JSON action runs independently and skips dashboard re-rendering. --}}
                        <section
                            class="mt-9"
                            aria-labelledby="iran-network-title"
                            wire:key="live-radar-summary"
                            x-data="{
                                loading: false,
                                loaded: false,
                                failed: false,
                                country: {
                                    code: 'unknown',
                                    label: 'اطلاعات کافی نیست',
                                    detail: 'اطلاعات کافی برای ارزیابی وضعیت در دسترس نیست.'
                                },
                                operators: [
                                    { name: 'همراه اول', code: 'unknown', label: 'اطلاعات کافی نیست' },
                                    { name: 'ایرانسل', code: 'unknown', label: 'اطلاعات کافی نیست' },
                                    { name: 'رایتل', code: 'unknown', label: 'اطلاعات کافی نیست' }
                                ],
                                checkedAt: '',
                                tone(code) {
                                    return {
                                        healthy: 'text-[#087F73]',
                                        suspected: 'text-[#A65B0D]',
                                        confirmed: 'text-[#C23B4A]'
                                    }[code] ?? 'text-[#617380]';
                                },
                                async load() {
                                    if (this.loading || this.loaded) return;

                                    this.loading = true;
                                    this.failed = false;

                                    try {
                                        const summary = await $wire.getNetworkStatus();

                                        if (!summary || !summary.country || !Array.isArray(summary.operators)) {
                                            throw new Error('Network summary unavailable');
                                        }

                                        this.country = summary.country;
                                        this.operators = summary.operators;
                                        this.checkedAt = summary.checkedAt ?? '';
                                        this.loaded = true;
                                    } catch {
                                        this.failed = true;
                                    } finally {
                                        this.loading = false;
                                    }
                                }
                            }"
                            x-intersect.once="load()"
                        >
                            <div class="mb-4">
                                <p class="mb-1 text-xs font-semibold text-[#087F73]">پایش عمومی اینترنت</p>
                                <h2 id="iran-network-title" class="dg-heading">وضعیت اینترنت ایران</h2>
                                <p class="mt-1 text-xs leading-6 text-[#617380]">گزارش‌های احتمالی اختلال در ۲۴ ساعت اخیر</p>
                            </div>

                            <div class="flex flex-col gap-3 md:flex-row">
                                <article class="dg-card min-w-0 flex-1 p-4 sm:p-5" aria-labelledby="network-country-heading">
                                    <div class="flex items-center gap-2">
                                        <span aria-hidden="true" class="flex h-9 w-9 items-center justify-center rounded-xl bg-[#EAF8F4] text-[#087F73]">
                                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                                                <path d="M2 12h4l3-7 5 14 3-7h5" />
                                            </svg>
                                        </span>
                                        <h3 id="network-country-heading" class="text-sm font-extrabold text-[#1B2935]">وضعیت عمومی اینترنت</h3>
                                    </div>

                                    <div x-show="!loaded" class="mt-5">
                                        <p x-show="loading" role="status" aria-live="polite" style="display: none" class="text-sm font-semibold text-[#617380]">در حال بررسی وضعیت شبکه…</p>
                                        <p x-show="!loading && !failed" class="text-sm font-semibold text-[#617380]">آماده دریافت اطلاعات شبکه</p>
                                        <p x-show="failed" role="alert" style="display: none" class="text-sm font-semibold text-[#A65B0D]">دریافت اطلاعات شبکه انجام نشد.</p>
                                        <button
                                            x-show="failed"
                                            style="display: none"
                                            type="button"
                                            x-on:click="load()"
                                            class="mt-3 min-h-10 rounded-xl border border-[#D6E1E5] px-3 text-xs font-semibold text-[#087F73]"
                                        >تلاش مجدد</button>
                                        <p class="mt-2 text-xs text-[#687987]">گزارش فروش همچنان در دسترس است.</p>
                                    </div>

                                    <div x-show="loaded" style="display: none" class="mt-4">
                                        <span class="inline-flex items-center gap-1.5 text-lg font-extrabold" x-bind:class="tone(country.code)">
                                            <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <circle x-show="country.code !== 'suspected'" cx="12" cy="12" r="10" />
                                                <path x-show="country.code === 'healthy'" d="m7.5 12 3 3 6-6" />
                                                <path x-show="country.code === 'suspected'" d="m10.3 3.9-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3.1l-8-14a2 2 0 0 0-3.4 0Z" />
                                                <path x-show="country.code === 'suspected'" d="M12 9v4m0 4h.01" />
                                                <path x-show="country.code === 'confirmed'" d="m9 9 6 6m0-6-6 6" />
                                                <path x-show="country.code === 'unknown'" d="M9.5 9a2.5 2.5 0 0 1 5 0c0 2-2.5 2-2.5 4m0 4h.01" />
                                            </svg>
                                            <span x-text="country.label"></span>
                                        </span>
                                        <p class="mt-2 text-xs leading-6 text-[#536C76]" x-text="country.detail"></p>
                                    </div>
                                </article>

                                <article class="dg-card min-w-0 flex-1 p-4 sm:p-5" aria-labelledby="network-operators-heading">
                                    <div class="flex items-center gap-2">
                                        <span aria-hidden="true" class="flex h-9 w-9 items-center justify-center rounded-xl bg-[#F1F5F7] text-[#536C76]">
                                            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true">
                                                <rect x="7" y="2" width="10" height="20" rx="2" />
                                                <path d="M11 18h2" />
                                            </svg>
                                        </span>
                                        <h3 id="network-operators-heading" class="text-sm font-extrabold text-[#1B2935]">اپراتورهای اینترنت</h3>
                                    </div>
                                    <div class="mt-3 divide-y divide-[#E7ECEF]">
                                        <template x-for="operator in operators" :key="operator.name">
                                            <div class="flex min-h-11 items-center justify-between gap-2 py-2">
                                                <span class="text-sm font-semibold text-[#1B2935]" x-text="operator.name"></span>
                                                <span x-show="!loaded" class="text-xs text-[#617380]" x-text="loading ? 'در حال بررسی…' : (failed ? 'اطلاعات کافی نیست' : 'در انتظار بررسی')"></span>
                                                <span x-show="loaded" style="display: none" class="inline-flex items-center gap-1.5 text-xs font-extrabold" x-bind:class="tone(operator.code)">
                                                    <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                        <circle x-show="operator.code !== 'suspected'" cx="12" cy="12" r="10" />
                                                        <path x-show="operator.code === 'healthy'" d="m7.5 12 3 3 6-6" />
                                                        <path x-show="operator.code === 'suspected'" d="m10.3 3.9-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.7-3.1l-8-14a2 2 0 0 0-3.4 0Z" />
                                                        <path x-show="operator.code === 'suspected'" d="M12 9v4m0 4h.01" />
                                                        <path x-show="operator.code === 'confirmed'" d="m9 9 6 6m0-6-6 6" />
                                                        <path x-show="operator.code === 'unknown'" d="M9.5 9a2.5 2.5 0 0 1 5 0c0 2-2.5 2-2.5 4m0 4h.01" />
                                                    </svg>
                                                    <span x-text="operator.label"></span>
                                                </span>
                                            </div>
                                        </template>
                                    </div>
                                </article>
                            </div>

                            <p class="mt-3 text-xs leading-7 text-[#617380]">
                                <span x-show="loaded && checkedAt" style="display: none">آخرین بررسی: <bdi x-text="checkedAt"></bdi> (تهران)</span>
                                <span class="block">وضعیت عمومی شبکه، تضمین اتصال اینترنت یا سرویس‌ها نیست.</span>
                            </p>
                        </section>
                    </section>
                @endif
                @if ($salesBotUrl !== null && $section !== 'overview' && ! $readError)
                    <div class="mt-8 flex justify-center border-t border-[#E7ECEF] pt-5">
                        <a href="{{ $salesBotUrl }}" target="_blank" rel="noopener noreferrer"
                            x-on:click="const tg = window.Telegram?.WebApp; if (tg && tg.platform !== 'unknown' && typeof tg.openTelegramLink === 'function') { $event.preventDefault(); tg.openTelegramLink($el.href); }"
                            class="inline-flex min-h-11 items-center rounded-xl px-4 py-2 text-xs font-semibold text-[#087F73] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#14B8A6]">
                            بازگشت به بات فروش ←
                        </a>
                    </div>
                @endif
                </div>
</x-live.shell>
