<x-modal wire:model="campaignPreviewOpen" title="ارسال پیام گروهی" box-class="max-w-2xl" separator>
    <form wire:submit="previewCampaign" class="space-y-4">
        @if ($progress = $this->lastCampaign)
            <details class="space-y-2 rounded-xl border border-base-300 p-3" @if ($progress['pending']) open wire:poll.5s.visible @endif>
                <summary class="cursor-pointer font-semibold">آخرین ارسال گروهی · {{ $progress['stopped'] ? 'متوقف شد' : ($progress['pending'] ? 'در حال ارسال' : 'پایان یافت') }}</summary>
                <progress class="progress progress-primary w-full" value="{{ $progress['total'] - $progress['pending'] }}" max="{{ $progress['total'] }}"></progress>
                <p class="text-sm">کل: {{ \App\Support\PersianCalendar::number((string) $progress['total']) }} · موفق: {{ \App\Support\PersianCalendar::number((string) $progress['sent']) }} · باقی‌مانده: {{ \App\Support\PersianCalendar::number((string) $progress['pending']) }}</p>
                <p class="text-sm">ناموفق: {{ \App\Support\PersianCalendar::number((string) $progress['failed']) }} · مسدود: {{ \App\Support\PersianCalendar::number((string) $progress['blocked']) }} · نامشخص: {{ \App\Support\PersianCalendar::number((string) $progress['unknown']) }} · لغوشده: {{ \App\Support\PersianCalendar::number((string) $progress['cancelled']) }}</p>
                @if ($progress['pending'] && ! $progress['stopped'])
                    <x-button type="button" class="btn-error btn-outline btn-sm" label="توقف ارسال" wire:click="stopCampaign({{ $progress['id'] }})" wire:confirm="ارسال‌های باقی‌مانده لغو شوند؟ پیام‌هایی که ارسالشان آغاز شده ممکن است تحویل شوند." />
                @endif
            </details>
        @endif
        <x-select label="گیرندگان" :options="$options(['filtered' => 'نتایج فیلترشده مشتریان', 'resellers' => 'فقط نمایندگان بات فروش', 'all' => 'همه مشتریان و نمایندگان بات فروش'])" wire:model="campaignAudience" />
        @php
            $templates = array_map(fn ($item) => $item[0], \App\Interfaces\Telegram\Notifications\CampaignMessage::TEMPLATES);
            $buttons = array_map(fn ($item) => $item[0], \App\Interfaces\Telegram\Notifications\CampaignMessage::BUTTONS);
        @endphp
        <div class="flex items-end gap-2">
            <div class="min-w-0 flex-1">
                <x-select label="قالب آماده" wire:model="campaignTemplate" :options="$options(['' => 'انتخاب قالب (اختیاری)'] + $templates)" />
            </div>
            <x-button type="button" class="btn-outline" label="اعمال قالب" wire:click="applyCampaignTemplate"
                wire:confirm="متن و دکمه فعلی با قالب انتخابی جایگزین شوند؟" />
        </div>
        <x-textarea label="متن پیام" placeholder="پیام را بنویسید یا یک قالب آماده را ویرایش کنید." wire:model="campaignText" maxlength="4096" rows="5" />
        <div class="grid gap-3 sm:grid-cols-2">
            <x-select label="دکمه پیام" :options="$options(['none' => 'بدون دکمه'] + $buttons)" wire:model.live="campaignAction" />
            <x-select label="رنگ دکمه" :options="$options(\App\Interfaces\Telegram\Notifications\CampaignMessage::COLORS)" wire:model="campaignColor" :disabled="$campaignAction === 'none'" />
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <x-button type="submit" label="پیش‌نمایش پیام" class="btn-primary btn-sm" wire:loading.attr="disabled" />
            @if ((int) auth('web')->id() === \App\Interfaces\Telegram\Notifications\CrmPrivateCampaignPilot::OWNER_ID)
                <x-button type="button" label="ارسال تست به خودم" wire:click="sendPrivateCampaignPilot"
                    wire:confirm="این پیام فقط به تلگرام خودت ارسال شود؟" class="btn-outline btn-sm" wire:loading.attr="disabled" :disabled="$pilotPending" />
                @if ($campaignPilotNotice !== '')
                    <p class="text-sm" role="status" @if ($pilotPending) wire:poll.3s.visible="refreshPilotStatus" @endif>{{ $campaignPilotNotice }}</p>
                @endif
            @endif
        </div>
        @error('campaignPreview')
            <p class="text-sm text-error" role="alert">{{ $message }}</p>
        @enderror
        @if ($campaignPreview !== null)
            @php($audienceLabel = match ($campaignPreview['audience']) { 'all' => 'همه مشتریان و نمایندگان', 'resellers' => 'فقط نمایندگان', default => 'مشتریان فیلترشده' })
            <div class="space-y-2 rounded-lg border border-base-300 p-3" role="status">
                <p class="font-semibold">{{ $audienceLabel }}{{ $campaignPreview['audience'] !== 'filtered' ? ' · بدون اعمال فیلتر' : '' }}</p>
                <p class="text-sm text-base-content/70">زمان تقریبی: {{ \App\Support\PersianCalendar::number((string) ceil($campaignPreview['eligible'] / \App\Interfaces\Telegram\Notifications\CrmCampaign::RATE)) }} ثانیه</p>
                <p>کل نتایج: {{ \App\Support\PersianCalendar::number((string) $campaignPreview['total']) }}</p>
                <p>تماس معتبر بات فروش: {{ \App\Support\PersianCalendar::number((string) $campaignPreview['eligible']) }}</p>
                <p>غیرفعال: {{ \App\Support\PersianCalendar::number((string) $campaignPreview['inactive']) }} | بدون تماس معتبر: {{ \App\Support\PersianCalendar::number((string) $campaignPreview['unreachable']) }}</p>
                <p class="text-xs text-base-content/70">تماس معتبر به معنی رضایت تبلیغاتی نیست.</p>
                <div class="rounded-xl bg-[#dae7df] p-4" dir="rtl">
                    <div class="max-w-md space-y-1">
                        <div class="rounded-2xl rounded-br-sm bg-white px-4 py-3 text-slate-900 shadow-sm">
                            <p class="mb-1 text-xs font-bold text-teal-700">دناگیت</p>
                            <p class="max-h-64 overflow-auto whitespace-pre-wrap break-words leading-7" dir="auto">{{ $campaignPreview['text'] }}</p>
                        </div>
                        @if ($campaignPreview['actionLabel'] !== null)
                            @php($tone = match ($campaignPreview['style']) { 'success' => 'bg-emerald-700', 'danger' => 'bg-red-700', default => 'bg-blue-700' })
                            <div class="{{ $tone }} rounded-lg p-2 text-center font-semibold text-white" role="img" aria-label="دکمهٔ پیش‌نمایش: {{ $campaignPreview['actionLabel'] }}">{{ $campaignPreview['actionLabel'] }}</div>
                        @endif
                    </div>
                </div>
            </div>
            @if ($campaignPreview['eligible'] > 0 && $campaignPreview['schedule'] === null && ! ($progress['pending'] ?? false))
                <p class="text-sm" wire:dirty wire:target="campaignText,campaignColor,campaignAudience,campaignSchedule,campaignCooldownDays">پیام تغییر کرده است. دوباره پیش‌نمایش بگیرید.</p>
                @php($recipientCount = \App\Support\PersianCalendar::number((string) $campaignPreview['eligible']))
                <x-button type="button" class="btn-success w-full" wire:dirty.attr="disabled" wire:target="campaignText,campaignColor,campaignAudience,campaignSchedule,campaignCooldownDays,confirmCampaign" label="تأیید ارسال به {{ $recipientCount }} نفر"
                    wire:key="send-{{ $campaignPreview['nonce'] }}" wire:click="confirmCampaign" wire:loading.attr="disabled"
                    wire:confirm="پیام پیش‌نمایش به {{ $recipientCount }} نفر از {{ $audienceLabel }} ارسال شود؟" />
            @elseif ($campaignPreview['eligible'] === 0)
                <p class="text-sm">گیرنده معتبری برای ارسال وجود ندارد.</p>
            @endif
        @endif
        <details class="text-sm text-base-content/70">
            <summary class="cursor-pointer">ابزارهای آزمایشی (بدون ارسال)</summary>
            <x-select label="موعد نمونه" :options="$options(['none' => 'بدون زمان‌بندی', 'now' => 'همین حالا', 'in_24h' => '۲۴ ساعت دیگر', 'stopped' => 'متوقف'])" wire:model="campaignSchedule" />
            <x-select label="حداقل فاصله بین پیام‌ها" :options="$options(['1' => '۱ روز', '3' => '۳ روز', '7' => '۷ روز'])" wire:model="campaignCooldownDays" />
            <p class="text-xs text-base-content/70">فقط روی سابقهٔ ساختگی امتحان می‌شود و هیچ برنامه‌ای ذخیره نمی‌شود.</p>
            @if ($campaignPreview !== null)
                <x-button type="button" label="آزمون داخلی بدون ارسال" wire:click="simulateCampaignPreview" wire:loading.attr="disabled" class="btn-outline btn-sm" />
                @if ($campaignSimulated)
                    <p class="text-sm text-success" role="status">آزمون پیش‌نمایش انجام شد؛ هیچ پیامی ارسال نشد.</p>
                    @if ($scheduleSample = $this->campaignScheduleSample)
                        <div class="space-y-1 rounded-lg border border-base-300 p-3" aria-label="نتیجهٔ زمان‌بندی آزمایشی">
                            <p class="font-semibold">نتیجهٔ زمان‌بندی با دادهٔ ساختگی</p>
                            @if ($scheduleSample['state'] === 'stopped')
                                <p>سناریو متوقف است؛ هیچ مخاطبی انتخاب نمی‌شود.</p>
                            @else
                                <p>{{ $scheduleSample['state'] === 'not_due' ? 'موعد فرضی هنوز نرسیده است.' : 'موعد فرضی رسیده است.' }}</p>
                                <p>در موعد فرضی: {{ \App\Support\PersianCalendar::number((string) $scheduleSample['eligible']) }} نفر خارج از محدودیت تکرار، {{ \App\Support\PersianCalendar::number((string) $scheduleSample['coolingDown']) }} نفر در محدودیت تکرار</p>
                            @endif
                        </div>
                    @endif
                    @if ($sampleReport = $this->campaignAttributionSample)
                        <div class="space-y-1 rounded-lg border border-base-300 p-3" aria-label="نمونهٔ گزارش کمپین">
                            <p class="font-semibold">نمونهٔ گزارش کمپین با دادهٔ ساختگی</p>
                            <p>مخاطبان نمونه: {{ \App\Support\PersianCalendar::number((string) $sampleReport['total']) }}</p>
                            <p>ارسال تأییدشده: {{ \App\Support\PersianCalendar::number((string) $sampleReport['delivered']) }} | در صف: {{ \App\Support\PersianCalendar::number((string) $sampleReport['queued']) }} | ناموفق: {{ \App\Support\PersianCalendar::number((string) $sampleReport['failed']) }} | نامشخص: {{ \App\Support\PersianCalendar::number((string) $sampleReport['unknown']) }}</p>
                            <p>افراد کلیک‌کننده: {{ \App\Support\PersianCalendar::number((string) $sampleReport['clicked']) }} | خریداران منتسب: {{ \App\Support\PersianCalendar::number((string) $sampleReport['converted']) }}</p>
                            <p class="text-xs text-base-content/70">بازهٔ انتساب: {{ \App\Support\PersianCalendar::number((string) \App\Modules\Identity\Application\SummarizeCrmCampaignAttribution::WINDOW_DAYS) }} روز پس از ارسال. خرید پس از کلیک شمرده می‌شود؛ این گزارش اثر علّی پیام را ثابت نمی‌کند.</p>
                        </div>
                    @endif
                @endif
            @endif
        </details>
    </form>
</x-modal>
