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
                    <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
                        <div class="min-w-0">
                            <h1 class="dg-heading break-words">خوش آمدید، <bdi>{{ $name }}</bdi></h1>
                            <p class="mt-1 text-sm leading-6 text-[#64748B]">اعتبار، سرویس‌ها و فروش شما در یک نگاه</p>
                        </div>
                    </div>
                    <div class="mb-5 flex flex-wrap items-center gap-2">
                        <button type="button" wire:click="showSection('shop')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-primary min-h-12 flex-1 sm:flex-none">
                            خرید سرویس <span aria-hidden="true">←</span>
                        </button>
                        @if ($salesBotUrl !== null)
                            <a href="{{ $salesBotUrl }}" target="_blank" rel="noopener noreferrer"
                                x-on:click="const tg = window.Telegram?.WebApp; if (tg && tg.platform !== 'unknown' && typeof tg.openTelegramLink === 'function') { $event.preventDefault(); tg.openTelegramLink($el.href); }"
                                class="inline-flex min-h-11 items-center rounded-xl px-2 text-sm font-semibold text-[#087F73] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#14B8A6]">بازگشت به بات فروش ←</a>
                        @endif
                    </div>
                    <h2 class="dg-heading mb-3">نمای کلی</h2>
                    @php
                        $overviewReport = $this->report;
                    @endphp
                    <div class="grid grid-cols-1 gap-3 min-[360px]:grid-cols-2 lg:grid-cols-3" data-layout="overview-bento">
                        <section class="dg-card dg-card-accent flex min-w-0 flex-col justify-between gap-5 p-5 min-[360px]:col-span-2 lg:col-span-1" data-surface="wallet">
                            <div>
                                <div class="mb-3 flex items-center justify-between gap-2">
                                    <p class="text-sm font-semibold text-[#CBD5E1]">اعتبار قابل استفاده</p>
                                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white/10 text-[#5EEAD4]"><svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="15" rx="3"/><path d="M3 10h18M16 15h2"/></svg></span>
                                </div>
                                <p class="dg-stat dg-wallet-balance" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($wallet->balanceRials, 10)) )) }} <span class="text-xs font-medium text-[#CBD5E1]">تومان</span></p>
                            </div>
                            <button type="button" wire:click="showSection('credit')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-secondary w-full">جزئیات اعتبار ←</button>
                        </section>
                        <section class="dg-card flex min-w-0 flex-col justify-between gap-3 p-4 sm:p-5">
                            <div class="min-w-0">
                                <span class="mb-3 flex h-9 w-9 items-center justify-center rounded-xl bg-[#E7F8F3] text-[#087F73]"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="7" rx="2"/><rect x="4" y="14" width="16" height="7" rx="2"/><path d="M8 7h.01M8 18h.01"/></svg></span>
                                <p class="text-xs font-semibold leading-5 text-[#536C76]">سرویس‌های ثبت‌شده</p>
                                <p class="dg-stat mt-2">{{ \App\Support\PersianCalendar::number((string) ( number_format($counts['total']) )) }}</p>
                                <p class="mt-1 text-xs leading-5 text-[#536C76]">فعال در سوابق: {{ \App\Support\PersianCalendar::number((string) ( number_format($counts['activeRecorded']) )) }}</p>
                            </div>
                            <button type="button" wire:click="showSection('services')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-secondary w-full px-2">سرویس‌ها ←</button>
                        </section>
                        <section class="dg-card flex min-w-0 flex-col justify-between gap-3 p-4 sm:p-5">
                            <div class="min-w-0">
                                <span class="mb-3 flex h-9 w-9 items-center justify-center rounded-xl bg-[#EDF2FA] text-[#405C82]"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h16M7 16v-5M12 16V5M17 16V9"/></svg></span>
                                <p class="text-xs font-semibold leading-5 text-[#536C76]">خرید و تمدید · ۳۰ روز اخیر</p>
                                @if ($overviewReport !== null)
                                    <p class="dg-stat mt-2" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($overviewReport['revenueRials'], 10)) )) }} <span class="text-xs font-normal text-[#687987]">تومان</span></p>
                                    <p class="mt-1 text-xs leading-5 text-[#536C76]">{{ \App\Support\PersianCalendar::number((string) ( number_format($overviewReport['transactions']) )) }} تراکنش تسویه‌شده</p>
                                @else
                                    <p class="mt-3 text-sm font-semibold text-[#687987]">گزارش فروش فعلاً در دسترس نیست.</p>
                                @endif
                            </div>
                            <button type="button" wire:click="showSection('reports')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-secondary w-full px-2">گزارش فروش ←</button>
                        </section>
                    </div>

                @elseif ($section === 'shop')
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h1 class="dg-heading">خرید سرویس</h1>
                            <p class="mt-2 text-sm leading-7 text-[#536C76]">پلن مناسب را انتخاب کنید و مبلغ آن را ببینید.</p>
                        </div>
                        <button type="button" wire:click="showSection('overview')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-secondary">بستن</button>
                    </div>

                    @if ($createdOrder !== null)
                        <section class="dg-card p-4 sm:p-6" data-surface="order-summary" role="status">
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
                            <div class="mt-4 space-y-3 rounded-2xl bg-[#F5F5F7] p-4 text-sm">
                                <div class="flex flex-wrap justify-between gap-3"><span class="text-[#536C76]">شماره سفارش</span><span dir="ltr" class="font-bold text-[#0B1220]">#{{ \App\Support\PersianCalendar::number((string) ( $createdOrder->id )) }}</span></div>
                                <div class="flex flex-wrap justify-between gap-3"><span class="text-[#536C76]">پلن</span><span class="font-bold text-[#0B1220]">{{ $createdOrder->productName }}</span></div>
                                @if ($createdCustomerName !== null)
                                    <div class="flex flex-wrap justify-between gap-3"><span class="text-[#536C76]">نام مشتری</span><span class="break-all font-bold text-[#0B1220]" dir="auto">{{ $createdCustomerName }}</span></div>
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
                                        <h3 class="text-base font-extrabold text-[#0B1220]">تأیید پرداخت از اعتبار</h3>
                                        <p class="mt-2 break-words text-xs leading-6 text-[#536C76]">برای سفارش #{{ \App\Support\PersianCalendar::number((string) ( $createdOrder->id )) }} · {{ $createdOrder->productName }}</p>
                                        <div class="mt-4 flex flex-wrap justify-between gap-2 text-sm text-[#536C76]"><span>مبلغ برداشت</span><span dir="ltr" class="font-bold">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($walletConfirmAmountRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $walletConfirmAmountRials % 10 === 0 ? '' : '.'.($walletConfirmAmountRials % 10) )) }} تومان</span></div>
                                        <div class="mt-3 flex flex-wrap justify-between gap-2 text-sm text-[#536C76]"><span>اعتبار فعلی</span><span dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($walletConfirmBalanceRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( $walletConfirmBalanceRials % 10 === 0 ? '' : '.'.($walletConfirmBalanceRials % 10) )) }} تومان</span></div>
                                        <div class="mt-3 flex flex-wrap justify-between gap-2 border-t border-[#CCEDE4] pt-3 text-sm font-bold text-[#0B1220]"><span>اعتبار پس از پرداخت</span><span dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($walletConfirmBalanceRials - $walletConfirmAmountRials, 10)) )) }}{{ \App\Support\PersianCalendar::number((string) ( ($walletConfirmBalanceRials - $walletConfirmAmountRials) % 10 === 0 ? '' : '.'.(($walletConfirmBalanceRials - $walletConfirmAmountRials) % 10) )) }} تومان</span></div>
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
                    @endif
                @elseif ($section === 'services')
                    <div class="mb-4">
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
                        <button type="button" wire:click="backToServices" wire:target="backToServices,confirmServiceStatus,confirmRenewalPayment" wire:loading.attr="disabled" class="dg-btn-secondary mb-3">→ بازگشت به سرویس‌ها</button>
                        <section class="dg-card p-4 sm:p-6" data-surface="service-detail">
                            <div class="flex flex-wrap items-start gap-3">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#F0F5F7] text-[#405C82]"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20v-1a7 7 0 0 1 14 0v1"/></svg></span>
                                <div class="min-w-0 flex-1">
                                    <p class="text-xs font-semibold text-[#087F73]">جزئیات سرویس</p>
                                    <h2 class="dg-heading mt-2 break-words">{{ $labels[$item->orderId] ?? $item->productName }}</h2>
                                    <p class="mt-2 text-sm text-[#536C76]">{{ $item->productName }}</p>
                                </div>
                                <span class="dg-status" data-tone="{{ match ($item->status) { 'failed' => 'danger', 'needs_review', 'provisioning' => 'warning', default => 'neutral' } }}">{{ $localStatus }}</span>
                            </div>
                            <div class="mt-4 grid grid-cols-2 gap-2.5">
                                <div class="min-w-0 rounded-2xl bg-[#F5F5F7] p-3">
                                    <p class="text-xs text-[#536C76]">مدت خریداری‌شده</p>
                                    <p class="mt-2 break-words text-lg font-extrabold tabular-nums text-[#0B1220]">{{ \App\Support\PersianCalendar::number((string) ( number_format($item->durationDays) )) }} روز</p>
                                </div>
                                <div class="min-w-0 rounded-2xl bg-[#F5F5F7] p-3">
                                    <p class="text-xs text-[#536C76]">حجم خریداری‌شده</p>
                                    <p class="mt-2 break-words text-lg font-extrabold tabular-nums text-[#0B1220]">{{ \App\Support\PersianCalendar::number((string) ( $item->trafficGb === null ? 'نامحدود' : number_format($item->trafficGb).' گیگابایت' )) }}</p>
                                </div>
                            </div>
                            <dl class="mt-5 space-y-3 border-t border-[#E2E5E9] pt-5 text-sm">
                                <div class="flex flex-wrap justify-between gap-2"><dt class="text-[#536C76]">شماره سفارش</dt><dd dir="ltr" class="font-bold text-[#0B1220]">#{{ \App\Support\PersianCalendar::number((string) ( $item->orderId )) }}</dd></div>
                                <div class="flex flex-wrap justify-between gap-2"><dt class="text-[#536C76]">تاریخ ثبت</dt><dd class="font-semibold text-[#0B1220]">{{ \App\Support\PersianCalendar::utcDateTime($item->orderedAt) }}</dd></div>
                            </dl>
                            <p class="mt-5 text-xs leading-7 text-[#536C76]">وضعیت بالا بر اساس اطلاعات ثبت‌شده است و الزاماً به معنی اتصال فعلی نیست.</p>
                        </section>

                        <section class="dg-card mt-3 p-4 sm:p-5" aria-label="وضعیت و مصرف سرویس">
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
                                <div class="mt-5 border-t border-[#E2E5E9] pt-5">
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
                                    <div class="mt-4 grid grid-cols-2 gap-2.5">
                                        <div class="min-w-0 rounded-2xl bg-[#F5F5F7] p-3">
                                            <p class="text-xs text-[#536C76]">حجم مصرف‌شده</p>
                                            <p class="mt-2 break-words text-lg font-extrabold tabular-nums text-[#0B1220]"><bdi class="dg-stat text-lg">{{ \App\Support\PersianCalendar::number((string) ( number_format($serviceLiveUsage['usedBytes'] / 1073741824, 2) )) }}</bdi> گیگابایت</p>
                                        </div>
                                        <div class="min-w-0 rounded-2xl bg-[#F5F5F7] p-3">
                                            <p class="text-xs text-[#536C76]">حجم باقی‌مانده</p>
                                            <p class="mt-2 break-words text-lg font-extrabold tabular-nums text-[#0B1220]">{{ \App\Support\PersianCalendar::number((string) ( $serviceLiveUsage['limitBytes'] === 0 ? 'بدون سقف' : number_format(max(0, $serviceLiveUsage['limitBytes'] - $serviceLiveUsage['usedBytes']) / 1073741824, 2).' گیگابایت' )) }}</p>
                                        </div>
                                    </div>
                                    <div class="mt-5 flex flex-wrap justify-between gap-2 text-sm"><span class="text-[#536C76]">تاریخ انقضا</span><span class="font-bold text-[#0B1220]">{{ \App\Support\PersianCalendar::utcDateTime($serviceLiveUsage['expireAt']) }}</span></div>
                                    <p class="mt-4 text-xs leading-7 text-[#536C76]">آخرین بررسی: {{ \App\Support\PersianCalendar::utcDateTime($serviceUsageCheckedAt) }} · این اطلاعات لحظه‌ای به‌روز نمی‌شوند.</p>
                                </div>
                            @else
                                <p class="mt-5 rounded-2xl bg-[#F5F5F7] p-4 text-sm leading-7 text-[#536C76]">
                                    {{ $selectedService->canRequestLink ? 'برای دریافت وضعیت، مصرف و تاریخ انقضا، «بررسی وضعیت» را بزنید.' : 'اطلاعات به‌روز این سرویس فعلاً قابل دریافت نیست.' }}
                                </p>
                            @endif
                        </section>

                        @if ($serviceDetailError)
                            <p role="alert" class="mt-3 text-sm text-[#8e2929]">{{ $serviceDetailError }}</p>
                        @endif
                        <button type="button" wire:click="buySimilarService" wire:loading.attr="disabled" wire:target="buySimilarService" class="dg-btn-secondary mt-4 w-full">خرید مشابه برای مشتری جدید</button>
                        <details class="dg-card mt-3 p-4 sm:p-5" aria-label="یادآوری تمدید">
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
                            <section class="dg-card mt-3 p-4 sm:p-5" aria-label="تمدید سرویس">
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
                                    <div class="mt-5 rounded-2xl bg-[#F5F5F7] p-4 text-sm">
                                        <p class="font-bold text-[#0B1220]">آخرین سفارش تمدید #{{ \App\Support\PersianCalendar::number((string) ( $renewalOrder->id )) }}</p>
                                        <p class="dg-status mt-2" data-tone="{{ match ($renewalOrder->status) { 'needs_review', 'pending_payment', 'paid' => 'warning', 'failed' => 'danger', default => 'neutral' } }}">{{ $renewalStatus }}</p>
                                        <div class="mt-3 flex flex-wrap justify-between gap-2 border-t border-[#E2E5E9] pt-3">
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
                                                <h4 class="font-extrabold text-[#0B1220]">تأیید پرداخت تمدید</h4>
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
                                        <h4 class="text-sm font-extrabold text-[#0B1220]">پیشنهاد تمدید</h4>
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
                    <section class="dg-card mt-3 p-4 sm:p-5" aria-label="اطلاعات اتصال">
                            <h3 class="dg-heading">اطلاعات اتصال</h3>
                            <p class="mt-2 text-xs leading-7 text-[#536C76]">لینک اتصال مخصوص این سرویس است. آن را فقط برای مشتری خود ارسال کنید.</p>
                            @if ($serviceConnectionError)
                                <p role="alert" class="mt-4 rounded-xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $serviceConnectionError }}</p>
                            @endif
                            @if ($serviceRevokeNotice)
                                <p role="status" class="mt-4 rounded-xl bg-[#F5F5F7] p-4 text-sm leading-7 text-[#536C76]">{{ $serviceRevokeNotice }}</p>
                            @endif
                            @if ($serviceRevokeError)
                                <p role="alert" class="mt-4 rounded-xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $serviceRevokeError }}</p>
                            @endif
                            @if ($serviceRevokeConfirmToken !== null)
                                <div class="mt-5 rounded-2xl border border-[#E2E5E9] bg-[#F5F5F7] p-4">
                                    <h4 class="text-sm font-extrabold text-[#0B1220]">تأیید تعویض لینک اشتراک</h4>
                                    <p class="mt-2 break-words text-xs leading-7 text-[#536C76]">سرویس «{{ $labels[$item->orderId] ?? $item->productName }}»</p>
                                    <p class="mt-2 text-sm leading-7 text-[#536C76]">لینک و اطلاعات اتصال قبلی باطل می‌شوند. مشتری باید لینک جدید را دریافت کند. حجم و مدت اعتبار سرویس تغییر نمی‌کند.</p>
                                    <button type="button" wire:click="confirmServiceRevoke" wire:target="confirmServiceRevoke,cancelServiceRevoke" wire:loading.attr="disabled"
                                        class="dg-btn-secondary mt-4 min-h-12 w-full"><span class="font-bold text-[#8e2929]">تأیید و تعویض لینک</span><span wire:loading.delay wire:target="confirmServiceRevoke" role="status" class="text-xs">در حال ثبت…</span></button>
                                    <button type="button" wire:click="cancelServiceRevoke" wire:target="confirmServiceRevoke,cancelServiceRevoke" wire:loading.attr="disabled" class="dg-btn-secondary mt-2 min-h-12 w-full">انصراف</button>
                                </div>
                            @elseif ($serviceRevokeReceipt !== null)
                                <button type="button" wire:click="checkServiceRevoke" wire:target="checkServiceRevoke" wire:loading.attr="disabled" class="dg-btn-primary mt-5 min-h-12 w-full">بررسی نتیجه<span wire:loading.delay wire:target="checkServiceRevoke" role="status" class="text-xs">در حال بررسی…</span></button>
                            @elseif ($serviceSubscriptionUrl !== null && $serviceQrDataUri !== null)
                                <div class="mt-5" x-data="{ copied: false, copyError: false, copying: false }">
                                    <div class="flex justify-center rounded-2xl bg-white p-4">
                                        <img src="{{ $serviceQrDataUri }}" alt="کد QR اتصال سرویس" width="240" height="240" class="h-auto w-full max-w-[240px]" />
                                    </div>
                                    <label for="live-subscription-url" class="mt-4 block text-xs font-semibold text-[#536C76]">لینک اشتراک</label>
                                    <input id="live-subscription-url" type="text" x-ref="connectionLink" readonly dir="ltr"
                                        value="{{ $serviceSubscriptionUrl }}"
                                        class="dg-field mt-2 bg-[#F5F5F7] text-left text-xs"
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
                                @if ($serviceRevokeAvailable)
                                    <button type="button" wire:click="prepareServiceRevoke" wire:target="prepareServiceRevoke,hideServiceConnection" wire:loading.attr="disabled"
                                        class="dg-btn-secondary mt-4 min-h-12 w-full"><span class="text-[#8e2929]">تعویض لینک اشتراک</span><span wire:loading.delay wire:target="prepareServiceRevoke" role="status" class="text-xs">در حال بررسی…</span></button>
                                @endif
                            @elseif ($selectedService->canRequestLink)
                                <button type="button" wire:click="revealServiceConnection" wire:loading.attr="disabled" wire:target="revealServiceConnection"
                                    class="dg-btn-secondary mt-5 min-h-12 w-full">مشاهده اطلاعات اتصال<span wire:loading.delay wire:target="revealServiceConnection" role="status" class="text-xs font-semibold">در حال دریافت…</span></button>
                            @else
                                <p class="mt-4 rounded-xl bg-[#F5F5F7] p-4 text-sm leading-7 text-[#536C76]">لینک اتصال این سرویس فعلاً در دسترس نیست.</p>
                            @endif
                        </section>

                        @if ($resellerServiceStatusEnabled === true
                            && (($serviceLiveUsage['status'] ?? null) === 'active'
                                || ($serviceLiveUsage['status'] ?? null) === 'disabled'
                                || $serviceStatusConfirmToken !== null || $serviceStatusNotice !== null || $serviceStatusError !== null))
                            <section class="dg-card mt-3 p-4 sm:p-5" aria-label="مدیریت سرویس">
                                <h3 class="dg-heading">مدیریت سرویس</h3>
                                <p class="mt-2 text-xs leading-7 text-[#536C76]">توقف موقت اتصال، زمان انقضا و حجم سرویس را تغییر نمی‌دهد.</p>
                                @if ($serviceStatusError)
                                    <p role="alert" class="mt-4 rounded-xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $serviceStatusError }}</p>
                                @endif
                                @if ($serviceStatusNotice)
                                    <p role="status" class="mt-4 rounded-xl bg-[#EAF8F4] p-4 text-sm leading-7 text-[#087F73]">{{ $serviceStatusNotice }}</p>
                                @endif
                                @if ($serviceStatusConfirmToken !== null)
                                    <div class="mt-5 rounded-2xl border border-[#E2E5E9] bg-[#F5F5F7] p-4">
                                        <p class="text-sm font-bold text-[#0B1220]">تأیید {{ $serviceStatusConfirmMode === 'disable' ? 'غیرفعال‌سازی' : 'فعال‌سازی مجدد' }}</p>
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
                                        <p class="mt-4 rounded-xl bg-[#F5F5F7] p-4 text-xs leading-7 text-[#536C76]">فعال‌سازی این سرویس نیازمند بررسی پشتیبانی است.</p>
                                    @endif
                                @endif
                            </section>
                        @endif

                        <section class="dg-card mt-3 p-4 sm:p-5" aria-label="نام مشتری">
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
                                    <label for="live-customer-label" class="block text-sm font-semibold text-[#0B1220]">نام مشتری</label>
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

                    @endif
                @elseif ($section === 'reports')
                    {{-- The named sales-report Island is rendered immediately below. --}}
                @endif
                @include('live.partials.shop-catalog')
                @include('live.partials.credit-wallet')
                @include('live.partials.service-directory')
                @include('live.partials.sales-report')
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
