@island(name: 'credit-wallet', always: true)
    @if ($this->section === 'credit')
        @php
            $credit = $this->credit;
        @endphp
        @if ($credit === null)
            <section class="rounded-[28px] border border-[#F0E0C9] bg-white p-7 shadow-sm" role="alert">
                <h1 class="text-xl font-extrabold text-[#1B2935]">دریافت اطلاعات امکان‌پذیر نیست</h1>
                <p class="mt-3 text-sm leading-8 text-[#687987]">لطفاً کمی بعد دوباره تلاش کنید.</p>
                <button type="button" wire:click="$refresh" wire:target="$refresh" wire:loading.attr="disabled" class="dg-btn-primary mt-5">تلاش دوباره</button>
            </section>
        @else
            @php
                $wallet = $credit['wallet'];
                $topupBotUrl = $credit['topupBotUrl'];
            @endphp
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
        @endif
    @endif
@endisland
