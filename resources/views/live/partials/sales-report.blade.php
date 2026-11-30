@island(name: 'sales-report', always: true)
    @if ($this->section === 'reports')
        @php
        $report = $this->report;
    @endphp
        @if ($report === null)
            <section class="rounded-[28px] border border-[#F0E0C9] bg-white p-7 shadow-sm" role="alert">
                <h1 class="text-xl font-extrabold text-[#0B1220]">دریافت اطلاعات امکان‌پذیر نیست</h1>
                <p class="mt-3 text-sm leading-8 text-[#687987]">لطفاً کمی بعد دوباره تلاش کنید.</p>
                <button type="button" wire:click="$refresh" wire:target="$refresh" wire:loading.attr="disabled" class="dg-btn-primary mt-5">تلاش دوباره</button>
            </section>
        @else
            <section aria-labelledby="report-page-title">
                <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div class="min-w-0">
                        <p class="mb-1 text-xs font-semibold text-[#087F73]">عملکرد نمایندگی</p>
                        <h1 id="report-page-title" class="dg-heading">گزارش فروش</h1>
                        <p class="mt-2 text-sm leading-7 text-[#64748B]">مرور خریدها و تمدیدهای پرداخت‌شده به دناگیت</p>
                    </div>
                    <div class="min-w-0 sm:shrink-0">
                        <p class="mb-2 text-xs font-semibold text-[#64748B]">بازه گزارش</p>
                        <div class="flex w-full gap-1 rounded-2xl bg-[#E9EDF1] p-1 sm:w-auto" data-surface="report-period" role="group" aria-label="بازه گزارش">
                            @foreach ([7, 30, 0] as $days)
                                <button type="button" wire:click="selectReportDays({{ $days }})" wire:target="selectReportDays" wire:loading.attr="disabled"
                                    class="{{ $report['days'] === $days ? 'dg-btn-primary' : 'dg-btn-secondary' }} min-w-0 flex-1 px-2 transition-colors sm:min-w-24 sm:px-4"
                                    aria-pressed="{{ $report['days'] === $days ? 'true' : 'false' }}">
                                    {{ \App\Support\PersianCalendar::number((string) ( $days === 0 ? 'از ابتدا' : $days.' روز' )) }}
                                </button>
                            @endforeach
                        </div>
                        <p wire:loading.delay wire:target="selectReportDays" role="status" class="mt-2 text-xs font-semibold text-[#087F73]">در حال دریافت گزارش…</p>
                    </div>
                </div>

                <section class="dg-card dg-card-accent p-5 sm:p-7" data-surface="report-summary" aria-labelledby="report-revenue-title">
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2.5">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#E7F8F3] text-[#087F73]" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20h16M7 16v-5M12 16V5M17 16V9"/></svg></span>
                                <p class="text-xs font-bold text-[#087F73]">خلاصه عملکرد فروش</p>
                            </div>
                            <h2 id="report-revenue-title" class="mt-2 text-base font-extrabold text-[#0B1220]">مجموع خرید و تمدید از دناگیت</h2>
                            <p class="dg-stat dg-report-revenue mt-3 block" data-value="report-total" dir="ltr">{{ \App\Support\PersianCalendar::number((string) ( number_format(intdiv($report['revenueRials'], 10)) )) }}</p>
                            <p class="mt-1 text-sm font-semibold text-[#536C76]">تومان</p>
                        </div>
                        <div class="min-w-0 rounded-xl bg-[#F5F5F7] p-3 sm:max-w-56">
                            <span class="dg-status" data-tone="success">{{ \App\Support\PersianCalendar::number((string) ( $report['days'] === 0 ? 'از ابتدا' : 'بازه '.$report['days'].' روزه' )) }}</span>
                            <p class="mt-3 break-words text-xs leading-7 text-[#536C76]">
                                {{ \App\Support\PersianCalendar::date($report['from']) }} تا {{ \App\Support\PersianCalendar::date($report['to']) }}
                                <span class="whitespace-nowrap">(تهران)</span>
                            </p>
                        </div>
                    </div>
                </section>

                <section class="mt-5" aria-label="شاخص‌های فروش و حساب">
                    <div class="grid grid-cols-3 gap-2.5 sm:gap-3" data-layout="report-metrics">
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


            </section>

        @endif
    @endif
@endisland
