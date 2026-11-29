@island(name: 'service-directory', always: true)
    @if ($this->section === 'services' && $this->selectedServiceOrderId === null)
        @php
            $directory = $this->serviceDirectory;
        @endphp
        @if ($directory === null)
            <section class="rounded-[28px] border border-[#F0E0C9] bg-white p-7 shadow-sm" role="alert">
                <h2 class="text-xl font-extrabold text-[#1B2935]">دریافت اطلاعات امکان‌پذیر نیست</h2>
                <p class="mt-3 text-sm leading-8 text-[#687987]">لطفاً کمی بعد دوباره تلاش کنید.</p>
                <button type="button" wire:click="$refresh" wire:target="$refresh" wire:loading.attr="disabled" class="dg-btn-primary mt-5">تلاش دوباره</button>
            </section>
        @else
            @php
                $counts = $directory['counts'];
                $services = $directory['page']->items;
                $nextServiceCursor = $directory['page']->nextBeforeOrderId;
                $labels = $directory['labels'];
                $checkedExpiry = $directory['checkedExpiry'];
            @endphp
                        @if ($this->serviceDetailError)
                            <p role="alert" class="mb-5 rounded-xl bg-[#FFF9F1] p-4 text-sm leading-7 text-[#845C23]">{{ $this->serviceDetailError }}</p>
                        @endif
                    <form wire:submit="searchServices" class="dg-card mb-5 p-4" aria-label="جست‌وجوی سرویس‌ها">
                        <label for="service-search" class="mb-2 block text-sm font-semibold">جست‌وجو با نام مشتری</label>
                        <div class="flex flex-wrap gap-2">
                            <input id="service-search" type="search" wire:model="serviceSearchInput" maxlength="60" dir="auto" autocomplete="off"
                                placeholder="نام یا نام کاربری مشتری" class="dg-field min-w-0 flex-1" aria-describedby="service-search-hint">
                            <button type="submit" wire:loading.attr="disabled" wire:target="searchServices" class="dg-btn-primary">جست‌وجو</button>
                            @if ($this->serviceSearchTerm !== '')
                                <button type="button" wire:click="clearServiceSearch" wire:loading.attr="disabled" wire:target="clearServiceSearch,searchServices" class="dg-btn-secondary">نمایش همه</button>
                            @endif
                        </div>
                        <p id="service-search-hint" class="mt-2 text-xs text-[#536C76]">جست‌وجو در نام‌های ثبت‌شده مشتریان شما</p>
                        <p wire:loading.delay wire:target="searchServices,clearServiceSearch" role="status" class="mt-2 text-xs">در حال جست‌وجو…</p>
                        @if ($this->serviceSearchError)
                            <p role="alert" class="mt-2 text-sm text-[#8e2929]">{{ $this->serviceSearchError }}</p>
                        @endif
                        @if ($this->serviceSearchTerm !== '')
                            <p class="mt-2 text-xs text-[#536C76]">نتایج برای «{{ $this->serviceSearchTerm }}»</p>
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
                        @if ($this->serviceExpiryError)
                            <span role="alert" class="text-xs text-[#8e2929]">{{ $this->serviceExpiryError }}</span>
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
                                <button type="button" x-on:click="$wire.openService({{ $service->orderId }})" wire:target="openService" wire:loading.attr="disabled"
                                    class="dg-btn-secondary mt-3 w-full sm:w-auto">مشاهده جزئیات</button>
                            </article>
                        @empty
                            <section class="dg-empty">
                                {{ $this->serviceSearchTerm !== '' ? 'سرویسی با این نام پیدا نشد. نام دیگری جست‌وجو کنید یا «نمایش همه» را بزنید.' : 'هنوز سرویسی برای نمایش ندارید.' }}
                            </section>
                        @endforelse
                    </div>
                    @if ($this->serviceCursor !== null)
                        <button type="button" wire:click="firstServices" wire:target="firstServices" wire:loading.attr="disabled" class="dg-btn-secondary mt-5">بازگشت به اولین صفحه<span wire:loading.delay wire:target="firstServices" role="status" class="text-xs font-semibold">در حال بازگشت…</span></button>
                    @endif
                    @if ($nextServiceCursor !== null)
                        <button type="button" wire:click="nextServices({{ $nextServiceCursor }})" wire:target="nextServices" wire:loading.attr="disabled" class="dg-btn-primary mt-5">نمایش سرویس‌های بیشتر<span wire:loading.delay wire:target="nextServices" role="status" class="text-xs font-semibold">در حال دریافت…</span></button>
                    @endif
                    <p class="mt-5 text-xs leading-7 text-[#536C76]">این وضعیت‌ها از سوابق ثبت‌شده‌اند، نه بررسی لحظه‌ای اتصال.</p>
        @endif
    @endif
@endisland
