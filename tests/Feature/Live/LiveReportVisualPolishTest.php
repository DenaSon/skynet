<?php

declare(strict_types=1);

use App\Interfaces\Web\Live\Dashboard;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Attributes\Computed;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    config()->set('denagate_live.enabled', true);
    Role::findOrCreate('reseller', 'web');
    Http::preventStrayRequests();
});

it('renders six compact report cards in one grid and updates the selected reporting window without writes', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $owner->id, 'telegram_user_id' => 989451]);

    $this->actingAs($owner)->withSession(['denagate_live.user_id' => $owner->id]);

    Livewire::test(Dashboard::class)
        ->call('showSection', 'reports')
        ->assertSee('گزارش فروش')
        ->assertDontSee('وضعیت اینترنت ایران')
        ->assertDontSee('اپراتورهای اینترنت')
        ->assertDontSee('getNetworkStatus')
        ->assertSee('مجموع خرید و تمدید از دناگیت')
        ->assertSee('شاخص‌های فروش و حساب')
        ->assertSee('وضعیت فعلی حساب')
        ->assertSee('خریدهای جدید')
        ->assertSee('تمدیدها')
        ->assertSee('تراکنش‌های تأییدشده')
        ->assertSee('سفارش‌های در انتظار پرداخت')
        ->assertSee('کل سرویس‌های ثبت‌شده')
        ->assertSee('سرویس‌های دارای نام')
        ->assertSee('بازه گزارش')
        ->assertSee('۷ روز')
        ->assertSee('۳۰ روز')
        ->assertSee('از ابتدا')
        ->assertSee('aria-labelledby="report-revenue-title"', false)
        ->assertSee('aria-label="شاخص‌های فروش و حساب"', false)
        ->assertSee('grid grid-cols-3', false)
        ->assertSee('data-surface="report-summary"', false)
        ->assertSee('data-surface="report-period"', false)
        ->assertSee('data-layout="report-metrics"', false)
        ->assertSee('data-period="range"', false)
        ->assertSee('data-period="current"', false)
        ->assertSee('min-h-28', false)
        ->assertSee('text-center text-2xl', false)
        ->assertDontSee('report-sales-metrics-title')
        ->assertDontSee('report-account-metrics-title')
        ->assertSee('role="group"', false)
        ->assertSee('aria-pressed="true"', false)
        ->assertSee('بازه ۳۰ روزه')
        ->call('selectReportDays', 7)
        ->assertSet('reportDays', 7)
        ->assertSee('بازه ۷ روزه')
        ->call('selectReportDays', 30)
        ->assertSet('reportDays', 30)
        ->assertSee('بازه ۳۰ روزه')
        ->call('selectReportDays', 0)
        ->assertSet('reportDays', 0)
        ->assertSee('از ابتدا')
        ->call('selectReportDays', 30)
        ->assertSet('reportDays', 30);

    expect(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('sales_orders')->count())->toBe(0);

    Http::assertNothingSent();
});

it('keeps all original report fields inside the named Island partial and navigation outside it', function (): void {
    $dashboard = file_get_contents(resource_path('views/live/dashboard.blade.php'));
    $view = file_get_contents(resource_path('views/live/partials/sales-report.blade.php'));
    $start = strpos($view, "@island(name: 'sales-report', always: true)");
    $end = strpos($view, '@endisland', $start);

    expect($start)->not->toBeFalse()
        ->and($end)->not->toBeFalse();

    $reports = substr($view, $start, $end - $start);
    foreach (['revenueRials', 'from', 'to', 'sales', 'renewals', 'transactions', 'pending', 'services', 'namedServices'] as $field) {
        expect(substr_count($reports, "\$report['".$field."']"))->toBe(1);
    }

    expect($reports)->toContain("number_format(intdiv(\$report['revenueRials'], 10))")
        ->toContain("\\App\\Support\\PersianCalendar::date(\$report['from'])")
        ->toContain("\\App\\Support\\PersianCalendar::date(\$report['to'])")
        ->toContain('wire:click="selectReportDays({{ $days }})"')
        ->toContain('wire:loading.attr="disabled"')
        ->toContain('wire:loading.delay wire:target="selectReportDays" role="status"')
        ->toContain("aria-pressed=\"{{ \$report['days'] === \$days ? 'true' : 'false' }}\"")
        ->toContain('dg-card-accent')
        ->toContain('dg-stat')
        ->toContain('dg-report-revenue')
        ->toContain('data-value="report-total"')
        ->not->toContain('bg-gradient-to-bl')
        ->toContain('grid grid-cols-3')
        ->toContain('<x-live.report-metric :label="$label" :value="$value" :historical="$isHistorical" />')
        ->not->toContain('grid-cols-2')
        ->not->toContain('report-sales-metrics-title')
        ->not->toContain('report-account-metrics-title')
        ->not->toContain('sales_orders')
        ->not->toContain('provisioning_operations')
        ->not->toContain('Radar')
        ->not->toContain('radar')
        ->not->toContain('getNetworkStatus')
        ->not->toContain('x-intersect')
        ->not->toContain('showSection')
        ->toContain("@if (\$this->section === 'reports')")
        ->toContain('$report = $this->report;')
        ->toContain('wire:click="$refresh"')
        ->toContain('تلاش دوباره');

    $includePosition = strpos($dashboard, "@include('live.partials.sales-report')");
    $footerPosition = strpos($dashboard, '@if ($salesBotUrl !== null', $includePosition);
    expect($includePosition)->not->toBeFalse()
        ->and($footerPosition)->toBeGreaterThan($includePosition);

    expect(method_exists(Dashboard::class, 'getNetworkStatus'))->toBeFalse();

    $metric = file_get_contents(resource_path('views/components/live/report-metric.blade.php'));
    expect($metric)->toContain('min-h-28')
        ->toContain('rounded-[18px]')
        ->toContain('w-full text-center text-2xl')
        ->toContain('sm:text-3xl')
        ->toContain('number_format($value)');

    expect(substr_count($reports, 'wire:loading.delay wire:target="selectReportDays"'))->toBe(1)
        ->and(substr_count($reports, 'grid grid-cols-3'))->toBe(1)
        ->and(substr_count($reports, 'as [$label, $value, $isHistorical]'))->toBe(1);
});

it('memoizes the report per request and avoids report queries on unrelated section updates', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $owner->id, 'telegram_user_id' => 989452]);

    $this->actingAs($owner)->withSession(['denagate_live.user_id' => $owner->id]);

    $reportMethod = new ReflectionMethod(Dashboard::class, 'report');
    expect($reportMethod->getAttributes(Computed::class))->toHaveCount(1);

    $component = Livewire::test(Dashboard::class);

    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        $component->call('showSection', 'services');
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    $reportQueries = array_filter(
        $queries,
        static fn (array $query): bool => str_contains($query['query'], 'sales_bank_settlements')
            || str_contains($query['query'], 'sales_order_settlements'),
    );

    expect($reportQueries)->toBe([]);

    foreach ([7, 30, 0] as $days) {
        $component->call('showSection', 'reports');
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $component->call('selectReportDays', $days);
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $settlementQueries = array_filter(
            $queries,
            static fn (array $query): bool => str_contains($query['query'], 'sales_order_settlements'),
        );

        expect($settlementQueries)->toHaveCount(1);
    }
});

it('shares report visual surfaces with the isolated demo while retaining real report bindings', function (): void {
    $report = file_get_contents(resource_path('views/live/partials/sales-report.blade.php'));
    $demo = file_get_contents(resource_path('views/live/demo-preview.blade.php'));
    $metric = file_get_contents(resource_path('views/components/live/report-metric.blade.php'));
    $css = file_get_contents(resource_path('css/app.css'));

    foreach (['data-surface="report-summary"', 'data-surface="report-period"', 'data-layout="report-metrics"', 'data-value="report-total"'] as $surface) {
        expect($report)->toContain($surface)
            ->and($demo)->toContain($surface);
    }

    expect($metric)->toContain('data-surface="report-metric"')
        ->toContain('data-period="{{ $historical ? \'range\' : \'current\' }}"')
        ->and($demo)->toContain('data-period="range"')
        ->not->toContain('wire:click')
        ->and($css)->toContain('.denagate-live .dg-card[data-surface="report-summary"]')
        ->toContain('.denagate-live .dg-card[data-surface="report-metric"][data-period="range"]')
        ->toContain('.denagate-live .dg-card[data-surface="report-metric"][data-period="current"]');
});
