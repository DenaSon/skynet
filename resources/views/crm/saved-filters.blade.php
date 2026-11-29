<div class="space-y-3">
    @php
        $selectedSavedFilter = is_array($savedFilters) ? collect($savedFilters)->firstWhere('id', $savedFilterId) : null;
        $selectedSavedFilterName = $selectedSavedFilter['name'] ?? null;
        $hasSelectedSavedFilter = $selectedSavedFilterName !== null;
    @endphp
    <h2 class="text-sm font-semibold text-dg-navy">فیلترهای ذخیره‌شده</h2>
    @if ($savedFilters === null)
        <p class="mt-2 text-sm text-base-content/70">ذخیره فیلترها در حال حاضر در دسترس نیست. فیلترهای عادی همچنان قابل استفاده‌اند.</p>
    @else
        <p class="mt-1 text-xs text-base-content/70">انتخاب فیلتر فقط نام آن را بارگذاری می‌کند و معیارهای فعلی را تغییر نمی‌دهد؛ برای اعمال معیارها، «اعمال فیلتر» را بزنید. متن جست‌وجو ذخیره نمی‌شود.</p>
        <div class="mt-4 grid items-end gap-3 sm:grid-cols-2">
            <x-select label="فیلتر ذخیره‌شده" :options="$savedFilters" placeholder="انتخاب فیلتر" wire:model.live="savedFilterId" />
            <x-input label="نام فیلتر" maxlength="80" wire:model="savedFilterName" placeholder="مثلاً گروه آماده پیگیری" />
        </div>
        <div class="mt-3 flex flex-wrap gap-2">
            <x-button label="اعمال فیلتر" icon="o-funnel" wire:click="applySavedFilter" :disabled="! $hasSelectedSavedFilter" class="btn-primary btn-sm" />
            <x-button label="ذخیره فیلتر جدید" icon="o-plus" wire:click="createSavedFilter" :disabled="count($savedFilters) >= 30" class="btn-outline btn-sm" />
            <x-dropdown label="مدیریت" class="btn-outline btn-sm" right no-x-anchor>
                <li><x-button label="به‌روزرسانی" icon="o-pencil-square" wire:click="updateSavedFilter" :disabled="! $hasSelectedSavedFilter" wire:confirm="نام و معیارهای فعلی برای فیلتر «{{ $selectedSavedFilterName ?? 'انتخاب‌شده' }}» جایگزین شوند؟" class="btn-ghost btn-sm" /></li>
                <li><x-button label="حذف" icon="o-trash" wire:click="deleteSavedFilter" :disabled="! $hasSelectedSavedFilter" wire:confirm="فیلتر «{{ $selectedSavedFilterName ?? 'انتخاب‌شده' }}» حذف شود؟" class="btn-ghost btn-sm text-error" /></li>
            </x-dropdown>
        </div>
        <p class="mt-2 text-xs text-base-content/70">{{ \App\Support\PersianCalendar::number((string) count($savedFilters)) }} فیلتر در این بخش؛ حداکثر ۳۰ فیلتر شخصی در مجموع دو بخش</p>
        @if ($savedFilterMessage !== '')
            <p class="mt-2 text-sm text-success" role="status">{{ $savedFilterMessage }}</p>
        @endif
        @error('savedFilter')
            <p class="mt-2 text-sm text-error" role="alert">{{ $message }}</p>
        @enderror
    @endif
</div>
