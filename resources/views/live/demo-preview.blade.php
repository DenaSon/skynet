{{-- Operational numbers and service records are fixed Demo fixtures; only published plan prices are live. --}}
@php
    $toman = static fn (int $rials): string => \App\Support\PersianCalendar::number(number_format(intdiv($rials, 10)).($rials % 10 === 0 ? '' : '.'.($rials % 10)));
@endphp
@component('live.layout')
    <x-live.shell section="overview" :demo="true">
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
            <p class="text-xs leading-6 text-[#617380]">آمار و سرویس‌ها نمایشی‌اند؛ تعرفه‌ها به‌روز هستند.</p>
            <form method="POST" action="{{ route('denagate-live.demo.exit') }}">
                @csrf
                <button class="dg-btn-secondary" type="submit">خروج از دمو</button>
            </form>
        </div>

        <section x-show="demoSection === 'overview'" aria-label="نمای کلی نمونه">
            <div class="mb-5 flex flex-wrap items-end justify-between gap-3">
                <div class="min-w-0">
                    <h1 class="dg-heading break-words">به پنل نمایندگی خوش آمدید</h1>
                    <p class="mt-1 text-sm leading-6 text-[#64748B]">اعتبار، سرویس‌ها و فروش در یک نگاه</p>
                </div>
            </div>
            <div class="mb-5 flex flex-wrap items-center gap-2">
                <button type="button" x-on:click="demoSection = 'shop'" class="dg-btn-primary min-h-12 flex-1 sm:flex-none">
                    مشاهده پلن‌ها <span aria-hidden="true">←</span>
                </button>
            </div>
            <h2 class="dg-heading mb-3">نمای کلی</h2>
            <div class="grid grid-cols-1 gap-3 min-[360px]:grid-cols-2 lg:grid-cols-3" data-layout="overview-bento">
                <section class="dg-card dg-card-accent flex min-w-0 flex-col justify-between gap-5 p-5 min-[360px]:col-span-2 lg:col-span-1" data-surface="wallet">
                    <div>
                        <div class="mb-3 flex items-center justify-between gap-2">
                            <p class="text-sm font-semibold text-[#CBD5E1]">اعتبار قابل استفاده</p>
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white/10 text-[#5EEAD4]"><svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="15" rx="3"/><path d="M3 10h18M16 15h2"/></svg></span>
                        </div>
                        <p class="dg-stat dg-wallet-balance" dir="ltr">۲٬۵۰۰٬۰۰۰ <span class="text-xs font-medium text-[#CBD5E1]">تومان</span></p>
                    </div>
                    <button type="button" x-on:click="demoSection = 'credit'" class="dg-btn-secondary w-full">جزئیات اعتبار ←</button>
                </section>
                <section class="dg-card flex min-w-0 flex-col justify-between gap-3 p-4 sm:p-5">
                    <div class="min-w-0">
                        <span class="mb-3 flex h-9 w-9 items-center justify-center rounded-xl bg-[#E7F8F3] text-[#087F73]"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="3" width="16" height="7" rx="2"/><rect x="4" y="14" width="16" height="7" rx="2"/><path d="M8 7h.01M8 18h.01"/></svg></span>
                        <p class="text-xs font-semibold leading-5 text-[#536C76]">سرویس‌های ثبت‌شده</p>
                        <p class="dg-stat mt-2">۱۸</p>
                        <p class="mt-1 text-xs leading-5 text-[#536C76]">فعال در سوابق: ۱۵</p>
                    </div>
                    <button type="button" x-on:click="demoSection = 'services'" class="dg-btn-secondary w-full px-2">فهرست سرویس‌ها ←</button>
                </section>
                <section class="dg-card flex min-w-0 flex-col justify-between gap-3 p-4 sm:p-5">
                    <div class="min-w-0">
                        <span class="mb-3 flex h-9 w-9 items-center justify-center rounded-xl bg-[#EDF2FA] text-[#405C82]"><svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h16M7 16v-5M12 16V5M17 16V9"/></svg></span>
                        <p class="text-xs font-semibold leading-5 text-[#536C76]">خرید و تمدید · ۳۰ روز اخیر</p>
                        <p class="dg-stat mt-2" dir="ltr">۹٬۲۵۰٬۰۰۰ <span class="text-xs font-normal text-[#687987]">تومان</span></p>
                        <p class="mt-1 text-xs leading-5 text-[#536C76]">۳۶ تراکنش تسویه‌شده</p>
                    </div>
                    <button type="button" x-on:click="demoSection = 'reports'" class="dg-btn-secondary w-full px-2">گزارش فروش ←</button>
                </section>
            </div>

        </section>

        <section x-cloak x-show="demoSection === 'services'" aria-label="سرویس‌های نمونه">
            <div class="mb-4">
                <h1 class="dg-heading">سرویس‌های من</h1>
                <p class="mt-2 text-sm text-[#536C76]">فهرست سرویس‌ها</p>
            </div>
            <div class="mb-4 grid grid-cols-2 gap-3">
                <section class="dg-card flex min-h-24 min-w-0 flex-col items-center justify-between gap-2 p-3 text-center sm:p-4">
                    <p class="text-xs font-semibold leading-5 text-[#536C76]">کل سرویس‌ها</p>
                    <p class="dg-stat block w-full text-center text-2xl sm:text-3xl">۱۸</p>
                </section>
                <section class="dg-card flex min-h-24 min-w-0 flex-col items-center justify-between gap-2 p-3 text-center sm:p-4">
                    <p class="text-xs font-semibold leading-5 text-[#536C76]">فعال در سوابق داخلی</p>
                    <p class="dg-stat block w-full text-center text-2xl sm:text-3xl">۱۵</p>
                </section>
            </div>
            <div class="space-y-2.5" data-layout="service-list">
                @foreach ([
                    ['مشتری نمونه ۱', '۲۰ گیگابایت', '۳۰ روز', 'فعال در سوابق', 'neutral'],
                    ['مشتری نمونه ۲', '۵۰ گیگابایت', '۳۰ روز', 'فعال در سوابق', 'neutral'],
                    ['مشتری نمونه ۳', '۱۰ گیگابایت', '۱۵ روز', 'نیازمند پیگیری', 'warning'],
                ] as [$customer, $traffic, $duration, $status, $tone])
                    <article class="dg-card p-3 sm:p-4" data-surface="service-row">
                        <div class="flex flex-wrap items-start gap-2.5">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#F0F5F7] text-[#405C82]"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="3.5"/><path d="M5 20v-1a7 7 0 0 1 14 0v1"/></svg></span>
                            <div class="min-w-0 flex-1">
                                <h2 class="break-words text-base font-extrabold text-[#0B1220]">{{ $customer }}</h2>
                                <p class="mt-1 break-words text-xs leading-6 text-[#536C76]">سرویس اشتراک · {{ $duration }} · {{ $traffic }}</p>
                            </div>
                            <span class="dg-status" data-tone="{{ $tone }}">{{ $status }}</span>
                        </div>
                    </article>
                @endforeach
            </div>
        </section>

        <section x-cloak x-show="demoSection === 'credit'" aria-label="اعتبار نمونه">
            <div class="mb-4">
                <h1 class="dg-heading">اعتبار من</h1>
                <p class="mt-2 text-sm text-[#536C76]">موجودی و آخرین درخواست‌های شارژ</p>
            </div>
            <section class="dg-card dg-card-accent p-5 sm:p-7" data-surface="wallet">
                <div class="flex items-center justify-between gap-3">
                    <p class="text-sm font-semibold text-[#CBD5E1]">اعتبار قابل استفاده</p>
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white/10 text-[#5EEAD4]"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="15" rx="3"/><path d="M3 10h18M16 15h2"/></svg></span>
                </div>
                <p class="dg-stat dg-wallet-balance mt-3" dir="ltr">۲٬۵۰۰٬۰۰۰ <span class="text-sm font-medium text-[#CBD5E1]">تومان</span></p>
            </section>
            <section class="dg-card mt-3 p-4 sm:p-5">
                <h2 class="mb-3 text-base font-extrabold">درخواست‌های اخیر شارژ</h2>
                @foreach ([
                    ['۱٬۰۰۰٬۰۰۰', 'تأییدشده', 'success'],
                    ['۵۰۰٬۰۰۰', 'در انتظار بررسی واریز', 'warning'],
                ] as [$amount, $status, $tone])
                    <div class="flex min-h-14 flex-wrap items-center gap-2.5 border-b border-[#E2E5E9] py-3 last:border-b-0" data-surface="topup-row">
                        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#F0F5F7] text-[#405C82]"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5m-5 5 5-5 5 5"/><path d="M5 16v4h14v-4"/></svg></span>
                        <p class="min-w-0 flex-1 text-sm font-bold text-[#0B1220]">{{ $amount }} تومان</p>
                        <span class="dg-status" data-tone="{{ $tone }}">{{ $status }}</span>
                    </div>
                @endforeach
            </section>
        </section>

        <section x-cloak x-show="demoSection === 'reports'" aria-label="گزارش‌های نمونه"
            x-data="{
                demoReportDays: 30,
                demoReportSamples: {
                    7: { total: '۲٬۲۵۰٬۰۰۰', sales: '۶', renewals: '۳', transactions: '۹' },
                    30: { total: '۹٬۲۵۰٬۰۰۰', sales: '۲۴', renewals: '۱۲', transactions: '۳۶' },
                    0: { total: '۲۹٬۶۰۰٬۰۰۰', sales: '۸۱', renewals: '۳۵', transactions: '۱۱۶' }
                }
            }">
            <section aria-labelledby="demo-report-title">
                <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div class="min-w-0">
                        <p class="mb-1 text-xs font-semibold text-[#087F73]">عملکرد نمایندگی · نمونه</p>
                        <h1 id="demo-report-title" class="dg-heading">گزارش فروش</h1>
                        <p class="mt-2 text-sm leading-7 text-[#64748B]">مرور فروش تسویه‌شده و وضعیت فعلی حساب نمونه</p>
                    </div>
                    <div class="min-w-0 sm:shrink-0">
                        <p class="mb-2 text-xs font-semibold text-[#64748B]">بازه گزارش</p>
                        <div class="flex w-full gap-1 rounded-2xl bg-[#E9EDF1] p-1 sm:w-auto" data-surface="report-period" role="group" aria-label="بازه گزارش نمونه">
                            @foreach ([7, 30, 0] as $days)
                                <button type="button"
                                    x-on:click="demoReportDays = {{ $days }}"
                                    x-bind:aria-pressed="demoReportDays === {{ $days }} ? 'true' : 'false'"
                                    x-bind:class="demoReportDays === {{ $days }} ? 'dg-btn-primary' : 'dg-btn-secondary'"
                                    class="min-w-0 flex-1 px-2 transition-colors sm:min-w-24 sm:px-4">
                                    {{ \App\Support\PersianCalendar::number((string) ($days === 0 ? 'از ابتدا' : $days.' روز')) }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                </div>
                <section class="dg-card dg-card-accent p-5 sm:p-7" data-surface="report-summary" aria-labelledby="demo-revenue-title">
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#E7F8F3] text-[#087F73]" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20h16M7 16v-5M12 16V5M17 16V9"/></svg></span>
                                <p class="text-xs font-bold text-[#087F73]">خلاصه عملکرد فروش</p>
                            </div>
                            <h2 id="demo-revenue-title" class="mt-2 text-base font-extrabold text-[#0B1220]">مجموع خرید و تمدید از دناگیت</h2>
                            <p class="dg-stat dg-report-revenue mt-3 block" data-value="report-total" dir="ltr" x-text="demoReportSamples[demoReportDays].total">۹٬۲۵۰٬۰۰۰</p>
                            <p class="mt-1 text-sm font-semibold text-[#536C76]">تومان</p>
                        </div>
                        <div class="min-w-0 rounded-xl bg-[#F5F5F7] p-3 sm:max-w-56">
                            <span class="dg-status" data-tone="success"
                                x-text="demoReportDays === 0 ? 'از ابتدا' : 'بازه ' + new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(demoReportDays) + ' روزه'">بازه ۳۰ روزه</span>
                            <p class="mt-3 text-xs leading-7 text-[#536C76]">ارقام نمایشی‌اند و از تراکنش واقعی محاسبه نشده‌اند.</p>
                        </div>
                    </div>
                </section>
                <section class="mt-5" aria-label="شاخص‌های فروش و حساب نمونه">
                    <div class="grid grid-cols-3 gap-2.5 sm:gap-3" data-layout="report-metrics">
                        @foreach ([
                            ['خریدهای جدید', 'sales', '۲۴'],
                            ['تمدیدها', 'renewals', '۱۲'],
                            ['تراکنش‌های تأییدشده', 'transactions', '۳۶'],
                        ] as [$label, $key, $fallback])
                            <section class="dg-card flex min-h-28 min-w-0 flex-col justify-between gap-2 rounded-[18px] p-2.5 sm:min-h-32 sm:p-4" data-surface="report-metric" data-period="range">
                                <div class="flex min-w-0 items-start gap-1.5">
                                    <span class="mt-1.5 h-1.5 w-1.5 shrink-0 rounded-full bg-[#14B8A6]" aria-hidden="true"></span>
                                    <p class="min-w-0 break-words text-[11px] leading-4 font-semibold text-[#536C76] sm:text-xs">{{ $label }}</p>
                                </div>
                                <p class="w-full text-center text-2xl font-extrabold tabular-nums leading-tight text-[#0B1220] sm:text-3xl"
                                    dir="ltr" x-text="demoReportSamples[demoReportDays].{{ $key }}">{{ $fallback }}</p>
                            </section>
                        @endforeach
                        @foreach ([
                            ['سفارش‌های در انتظار پرداخت', 3],
                            ['کل سرویس‌های ثبت‌شده', 18],
                            ['سرویس‌های دارای نام', 10],
                        ] as [$label, $value])
                            <x-live.report-metric :label="$label" :value="$value" :historical="false" />
                        @endforeach
                    </div>
                </section>
                <p class="mt-5 text-xs leading-7 text-[#536C76]">آمار فروش با انتخاب بازه، به‌صورت نمونه تغییر می‌کند؛ تعداد سرویس‌ها و سفارش‌های در انتظار پرداخت نمونه‌ای ثابت از وضعیت فعلی‌اند.</p>

            </section>
        </section>

        <section x-cloak x-show="demoSection === 'shop'" aria-label="پلن‌های منتشرشده نمایندگی">
            <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="dg-heading">پلن‌های نمایندگی</h1>
                    <p class="mt-2 text-sm leading-7 text-[#536C76]">تعرفه‌های به‌روز نمایندگی</p>
                </div>
                <a href="{{ route('denagate-live.demo.preview', ['section' => 'shop']) }}"
                    class="dg-btn-secondary inline-flex min-h-11 items-center justify-center px-4 py-2 text-xs">به‌روزرسانی قیمت‌ها</a>
            </div>

            @if (count($plans) === 0)
                <section class="dg-empty">در حال حاضر پلنی برای نمایش موجود نیست.</section>
            @else
                <h2 class="flex items-center gap-2 text-lg font-extrabold text-[#0B1220]"><span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#E7F8F3] text-[#087F73]"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="4" width="16" height="16" rx="4"/><path d="M4 10h16M9 4v6m6-6v6"/></svg></span> پلن‌های آماده</h2>
                <p class="mt-1 mb-4 text-xs leading-6 text-[#536C76]">تعرفه‌های منتشرشده نمایندگی</p>
                <div class="grid grid-cols-1 justify-items-center gap-3 sm:grid-cols-2 sm:gap-4">
                    @foreach ($plans as $plan)
                        <article class="dg-card dg-plan-card flex flex-col p-4 sm:p-5" data-surface="plan" data-tone="{{ ['teal', 'blue', 'sand'][$loop->index % 3] }}">
                            <h2 class="break-words text-base font-extrabold text-[#0B1220]">{{ $plan['name'] }}</h2>
                            <p class="mt-3 rounded-xl bg-[#F5F5F7] px-3 py-2 text-sm font-extrabold leading-7 text-[#354C58]">{{ \App\Support\PersianCalendar::number((string) ( number_format($plan['durationDays']) )) }} روز · {{ \App\Support\PersianCalendar::number((string) ( $plan['trafficGb'] === null ? 'حجم نامحدود' : number_format($plan['trafficGb']).' گیگابایت' )) }}</p>
                            <p class="dg-stat mt-4 text-[#087F73]" data-value="plan-price" dir="ltr">{{ $toman($plan['resellerRials']) }} <span class="text-xs font-medium text-[#536C76]">تومان</span></p>
                            <p class="mt-2 self-start rounded-lg bg-[#E7F8F3] px-2.5 py-1 text-xs font-semibold text-[#087F73]">با تخفیف نمایندگی {{ \App\Support\PersianCalendar::number((string) ( $plan['discountPercent'] )) }}٪</p>
                            <div class="mt-4 flex items-center justify-between gap-3 border-t border-[#E7ECEF] pt-3 text-xs text-[#536C76]">
                                <span>قیمت عمومی</span>
                                <span dir="ltr" class="font-semibold text-[#0B1220]">{{ $toman($plan['publicRials']) }} تومان</span>
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif

            {{-- This is an illustrative UI sample, never a reseller quote or an order form. --}}
            <section class="dg-card mt-5 p-4 sm:p-6" data-surface="plan-selection" aria-label="پلن‌ساز آزمایشی"
                x-data="{ demoBuilderStep: 'volume', demoGb: 75, demoDays: 30 }">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="flex items-center gap-2 text-lg font-extrabold text-[#0B1220]"><span class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-xl bg-[#E7F8F3] text-[#087F73]"><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M4 17h16"/><circle cx="9" cy="7" r="2.5" fill="#F0F9F6"/><circle cx="15" cy="17" r="2.5" fill="#F0F9F6"/></svg></span> پلن‌ساز نمایندگی</h2>
                    <span class="dg-status" data-tone="neutral">نمونه تعاملی</span>
                </div>
                <p class="mt-2 text-xs leading-7 text-[#617380]">مراحل انتخاب را امتحان کنید. قیمت و سفارش واقعی فقط در حساب نماینده قابل مشاهده‌اند.</p>

                <div x-show="demoBuilderStep === 'volume'">
                    <p class="mt-6 text-xs font-bold text-[#087F73]">مرحله ۱ از ۲ · حجم سرویس</p>
                    <div class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-[#F5F5F7] p-3">
                        <label for="demo-builder-gb" class="text-sm font-bold text-[#0B1220]">حجم موردنیاز را انتخاب کنید</label>
                        <span class="max-w-full break-words text-xl font-extrabold tabular-nums text-[#087F73] sm:text-2xl"
                            x-text="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(demoGb)) + ' گیگابایت'">۷۵ گیگابایت</span>
                    </div>
                    <input id="demo-builder-gb" type="range" name="demo_volume_gb" min="1" max="500" step="1"
                        x-model.number="demoGb" x-bind:aria-valuetext="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(demoGb)) + ' گیگابایت'"
                        aria-describedby="demo-builder-gb-hint"
                        class="dg-builder-range mt-4 h-11 w-full cursor-pointer accent-[#087F73] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]" />
                    <p id="demo-builder-gb-hint" class="mt-1 flex justify-between gap-3 text-xs text-[#536C76]">
                        <span>۱ گیگ</span><span>۵۰۰ گیگ</span>
                    </p>
                    <div class="mt-4 grid grid-cols-2 gap-2 min-[360px]:grid-cols-3 sm:grid-cols-4" role="group" aria-label="حجم‌های آماده نمونه">
                        @foreach ([1, 10, 20, 30, 50, 75, 100, 150, 250, 500] as $gb)
                            <button type="button" x-on:click="demoGb = {{ $gb }}"
                                x-bind:aria-pressed="demoGb === {{ $gb }} ? 'true' : 'false'"
                                x-bind:class="demoGb === {{ $gb }} ? 'border-[#14B8A6] bg-[#E7F8F3] text-[#087F73]' : 'border-[#E7ECEF] bg-white text-[#354C58]'"
                                class="min-h-11 min-w-0 break-words rounded-xl border px-2 py-2 text-sm font-bold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]">{{ \App\Support\PersianCalendar::number((string) ( $gb )) }} گیگ</button>
                        @endforeach
                    </div>
                    <div class="mt-5 flex items-center justify-between gap-3">
                        <button type="button" x-on:click="demoGb = Math.max(1, demoGb - 1)"
                            x-bind:disabled="demoGb <= 1" aria-label="کاهش یک گیگابایت"
                            class="min-h-11 rounded-xl border border-[#E7ECEF] bg-white px-5 text-xl font-bold text-[#087F73] disabled:opacity-40">−</button>
                        <span class="text-xs font-medium text-[#536C76]">تنظیم دقیق حجم</span>
                        <button type="button" x-on:click="demoGb = Math.min(500, demoGb + 1)"
                            x-bind:disabled="demoGb >= 500" aria-label="افزایش یک گیگابایت"
                            class="min-h-11 rounded-xl border border-[#E7ECEF] bg-white px-5 text-xl font-bold text-[#087F73] disabled:opacity-40">+</button>
                    </div>
                    <button type="button" x-on:click="demoBuilderStep = 'days'"
                        class="dg-btn-primary mt-6 w-full">ادامه · انتخاب مدت</button>
                </div>

                <div x-cloak x-show="demoBuilderStep === 'days'">
                    <p class="mt-6 text-xs font-bold text-[#087F73]">مرحله ۲ از ۲ · مدت سرویس</p>
                    <p class="mt-2 text-sm font-semibold text-[#536C76]">حجم: <span x-text="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(demoGb)) + ' گیگابایت'"></span></p>
                    <div class="mt-4 flex flex-wrap items-center justify-between gap-2 rounded-2xl bg-[#F5F5F7] p-3">
                        <label for="demo-builder-days" class="text-sm font-bold text-[#0B1220]">مدت سرویس را به روز مشخص کنید</label>
                        <span class="max-w-full break-words text-xl font-extrabold tabular-nums text-[#087F73] sm:text-2xl"
                            x-text="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(demoDays)) + ' روز'">۳۰ روز</span>
                    </div>
                    <input id="demo-builder-days" type="range" name="demo_duration_days" min="7" max="180" step="1"
                        x-model.number="demoDays" x-bind:aria-valuetext="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(demoDays)) + ' روز'"
                        aria-describedby="demo-builder-days-hint"
                        class="dg-builder-range mt-4 h-11 w-full cursor-pointer accent-[#087F73] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]" />
                    <p id="demo-builder-days-hint" class="mt-1 flex justify-between gap-3 text-xs text-[#536C76]">
                        <span>۷ روز</span><span>۱۸۰ روز</span>
                    </p>
                    <div class="mt-4 grid grid-cols-2 gap-2 min-[360px]:grid-cols-3 sm:grid-cols-4" role="group" aria-label="مدت‌های آماده نمونه">
                        @foreach ([7, 15, 30, 60, 90, 180] as $days)
                            <button type="button" x-on:click="demoDays = {{ $days }}"
                                x-bind:aria-pressed="demoDays === {{ $days }} ? 'true' : 'false'"
                                x-bind:class="demoDays === {{ $days }} ? 'border-[#14B8A6] bg-[#E7F8F3] text-[#087F73]' : 'border-[#E7ECEF] bg-white text-[#354C58]'"
                                class="min-h-11 min-w-0 break-words rounded-xl border px-2 py-2 text-sm font-bold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#087F73]">{{ \App\Support\PersianCalendar::number((string) ( $days )) }} روز</button>
                        @endforeach
                    </div>
                    <div class="mt-5 flex items-center justify-between gap-3">
                        <button type="button" x-on:click="demoDays = Math.max(7, demoDays - 1)"
                            x-bind:disabled="demoDays <= 7" aria-label="کاهش یک روز"
                            class="min-h-11 rounded-xl border border-[#E7ECEF] bg-white px-5 text-xl font-bold text-[#087F73] disabled:opacity-40">−</button>
                        <span class="text-xs font-medium text-[#536C76]">تنظیم دقیق مدت</span>
                        <button type="button" x-on:click="demoDays = Math.min(180, demoDays + 1)"
                            x-bind:disabled="demoDays >= 180" aria-label="افزایش یک روز"
                            class="min-h-11 rounded-xl border border-[#E7ECEF] bg-white px-5 text-xl font-bold text-[#087F73] disabled:opacity-40">+</button>
                    </div>
                    <div class="mt-6 flex flex-col gap-3 sm:flex-row">
                        <button type="button" x-on:click="demoBuilderStep = 'volume'"
                            class="dg-btn-secondary sm:w-auto">تغییر حجم</button>
                        <button type="button" x-on:click="demoBuilderStep = 'review'"
                            class="dg-btn-primary flex-1">مشاهده مشخصات انتخاب‌شده</button>
                    </div>
                </div>

                <div x-cloak x-show="demoBuilderStep === 'review'">
                    <div class="mt-5 rounded-2xl border border-[#E2E5E9] bg-[#F5F5F7] p-4" data-surface="selection-summary">
                        <p class="text-xs font-semibold text-[#536C76]">مشخصات انتخاب‌شده · نمونه</p>
                        <p class="mt-2 text-base font-extrabold text-[#0B1220]">
                            <span x-text="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(demoGb)) + ' گیگابایت'"></span> · <span x-text="new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(Number(demoDays)) + ' روز'"></span>
                        </p>
                        <p class="mt-3 text-xs leading-7 text-[#617380]">در این پیش‌نمایش قیمت محاسبه نمی‌شود و سفارشی ثبت نخواهد شد.</p>
                        <div class="mt-4 flex flex-wrap gap-3">
                            <button type="button" x-on:click="demoBuilderStep = 'volume'"
                                class="dg-btn-secondary">تغییر حجم</button>
                            <button type="button" x-on:click="demoBuilderStep = 'days'"
                                class="dg-btn-secondary">تغییر مدت</button>
                        </div>
                    </div>
                </div>
                <p class="mt-5 text-xs leading-7 text-[#536C76]">محدوده‌های این نمونه فقط برای آشنایی با پلن‌ساز هستند؛ محدوده و قیمت واقعی به پلن منتشرشده بستگی دارد.</p>
            </section>
        </section>

        @if ($botUrl !== null)
            <div class="mt-8 flex justify-center border-t border-[#E7ECEF] pt-5">
                <a href="{{ $botUrl }}" target="_blank" rel="noopener noreferrer"
                    x-on:click="const tg = window.Telegram?.WebApp; if (tg && tg.platform !== 'unknown' && typeof tg.openTelegramLink === 'function') { $event.preventDefault(); tg.openTelegramLink($el.href); }"
                    class="dg-btn-primary inline-flex min-h-11 items-center justify-center px-5 py-2.5">
                    🧩 درخواست نمایندگی
                </a>
            </div>
        @else
            <p class="mt-8 border-t border-[#E7ECEF] pt-5 text-center text-xs text-[#617380]">درخواست نمایندگی از بات فروش</p>
        @endif
    </x-live.shell>
@endcomponent
