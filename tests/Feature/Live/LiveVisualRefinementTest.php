<?php

declare(strict_types=1);

use App\Interfaces\Web\Live\Dashboard;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    config()->set('denagate_live.enabled', true);
    Role::findOrCreate('reseller', 'web');
});

it('renders the P0 visual primitives on overview, shopping and credit without business writes', function (): void {
    $buyer = User::factory()->create();
    $buyer->assignRole('reseller');
    TelegramAccount::query()->create([
        'user_id' => $buyer->id,
        'telegram_user_id' => 996623,
    ]);

    $this->actingAs($buyer)->withSession(['denagate_live.user_id' => $buyer->id]);

    Livewire::test(Dashboard::class)
        ->assertSee('dg-card-accent')
        ->assertSee('dg-stat')
        ->assertSee('dg-btn-primary')
        ->assertSee('dg-btn-secondary')
        ->assertSee('dg-heading')
        ->call('showSection', 'shop')
        ->assertSee('dg-heading')
        ->assertSee('dg-empty')
        ->assertSee('خرید سرویس')
        ->call('showSection', 'credit')
        ->assertSee('dg-card-accent')
        ->assertSee('dg-stat')
        ->assertSee('dg-btn-secondary')
        ->assertSee('dg-empty')
        ->assertSee('درخواست‌های اخیر شارژ');

    $this->assertDatabaseCount('sales_orders', 0);
    $this->assertDatabaseCount('billing_journals', 0);
    $this->assertDatabaseCount('provisioning_operations', 0);
});

it('limits visual changes to P2A screens and keeps Livewire bindings and compact list controls intact', function (): void {
    $template = file_get_contents(resource_path('views/live/dashboard.blade.php'))
        .file_get_contents(resource_path('views/live/partials/shop-catalog.blade.php'));
    $layout = file_get_contents(resource_path('views/live/layout.blade.php'));
    $entry = file_get_contents(resource_path('views/live/entry.blade.php'));

    expect($template)->toBeString()
        ->toContain('class="dg-field min-h-12 px-4"')
        ->toContain('type="range" name="duration_days"')
        ->toContain('type="range" name="volume_gb"')
        ->toContain('x-model.number="value"')
        ->toContain('x-on:click="$wire.$island(\'shop-catalog\').chooseBuilderVolume(value)"')
        ->toContain('x-on:click="$wire.$island(\'shop-catalog\').chooseBuilderDays(value)"')
        ->toContain('wire:model="customerUsername"')
        ->toContain('wire:click="previewQuote"')
        ->toContain('x-on:click="$wire.confirmOrder()"')
        ->toContain('wire:click="prepareWalletPayment"')
        ->toContain('wire:click="confirmWalletPayment"')
        ->toContain('wire:click="cancelWalletPayment"')
        ->toContain('x-on:click="$wire.openOrder(')
        ->toContain('wire:click="$refresh"')
        ->toContain('min-h-11 w-full items-center justify-between')
        ->and(file_get_contents(resource_path('views/live/partials/credit-wallet.blade.php')))->toContain('dg-status" data-tone="{{ match ($topup[\'status\'])')
        ->and(file_get_contents(resource_path('views/live/partials/service-directory.blade.php')))->toContain('wire:click="nextServices(')
        ->toContain('wire:click="firstServices"')
        ->and($layout)->toContain('@livewireScriptConfig')
        ->and($entry)->toContain('id="telegram-login"')
        ->not->toContain('@vite(');
});

it('uses opt-in compact plan styling shared with the read-only demo without changing operational controls', function (): void {
    $css = file_get_contents(resource_path('css/app.css'));
    $live = file_get_contents(resource_path('views/live/dashboard.blade.php'))
        .file_get_contents(resource_path('views/live/partials/shop-catalog.blade.php'));
    $demo = file_get_contents(resource_path('views/live/demo-preview.blade.php'));

    expect($css)->toContain('.denagate-live .dg-plan-card {')
        ->toContain('max-width: 23.5rem')
        ->toContain('.denagate-live .dg-plan-card[data-tone="blue"]')
        ->toContain('.denagate-live .dg-plan-card[data-tone="sand"]')
        ->toContain('.denagate-live .dg-plan-card[data-tone="builder"]')
        ->and($live)->toContain('data-tone="{{ [\'teal\', \'blue\', \'sand\'][$loop->index % 3] }}"')
        ->toContain('dg-card dg-plan-card')
        ->toContain('justify-items-center gap-3 sm:grid-cols-2')
        ->toContain('text-sm font-extrabold leading-7 text-[#354C58]')
        ->and(file_get_contents(resource_path('views/live/partials/service-directory.blade.php')))->toContain('text-center text-2xl sm:text-3xl')
        ->and($live)->toContain('wire:click="selectPlan({{ $item->plan->id }})"')
        ->toContain('wire:click="selectPlan({{ $builder->id }})"')
        ->toContain('wire:click="prepareWalletPayment"')
        ->toContain('wire:click="confirmWalletPayment"')
        ->and($demo)->toContain('dg-card dg-plan-card flex flex-col p-4 sm:p-5')
        ->toContain('data-tone="{{ [\'teal\', \'blue\', \'sand\'][$loop->index % 3] }}"')
        ->toContain('justify-items-center gap-3 sm:grid-cols-2')
        ->toContain('text-sm font-extrabold leading-7 text-[#354C58]')
        ->toContain('dg-stat block w-full text-center text-2xl sm:text-3xl')
        ->not->toContain('wire:click')
        ->not->toContain('wire:submit');
});

it('keeps the premium overview layout and all contextual destinations aligned with the read-only demo', function (): void {
    $live = file_get_contents(resource_path('views/live/dashboard.blade.php'));
    $demo = file_get_contents(resource_path('views/live/demo-preview.blade.php'));
    $css = file_get_contents(resource_path('css/app.css'));

    expect($live)->toContain('data-layout="overview-bento"')
        ->toContain('data-surface="wallet"')
        ->toContain('min-[360px]:grid-cols-2 lg:grid-cols-3')
        ->toContain("wire:click=\"showSection('shop')\"")
        ->toContain("wire:click=\"showSection('credit')\"")
        ->toContain("wire:click=\"showSection('services')\"")
        ->toContain("wire:click=\"showSection('reports')\"")
        ->toContain('بازگشت به بات فروش')
        ->toContain('$overviewReport = $this->report;')
        ->and($demo)->toContain('data-layout="overview-bento"')
        ->toContain('data-surface="wallet"')
        ->toContain('min-[360px]:grid-cols-2 lg:grid-cols-3')
        ->not->toContain('wire:click')
        ->and($css)->toContain('.denagate-live .dg-card[data-surface="wallet"]')
        ->toContain('background: var(--color-dg-ink);');
});

it('shares the compact service and wallet surfaces with demo while preserving operational boundaries', function (): void {
    $directory = file_get_contents(resource_path('views/live/partials/service-directory.blade.php'));
    $credit = file_get_contents(resource_path('views/live/partials/credit-wallet.blade.php'));
    $dashboard = file_get_contents(resource_path('views/live/dashboard.blade.php'));
    $demo = file_get_contents(resource_path('views/live/demo-preview.blade.php'));

    expect($directory)->toContain('data-layout="service-list"')
        ->toContain('data-surface="service-row"')
        ->toContain("@island(name: 'service-directory', always: true)")
        ->toContain('wire:submit="searchServices"')
        ->toContain('wire:click="checkServiceExpiries"')
        ->toContain('x-on:click="$wire.openService(')
        ->and($credit)->toContain('data-surface="wallet"')
        ->toContain('data-surface="topup-row"')
        ->toContain("@island(name: 'credit-wallet', always: true)")
        ->toContain('wire:click="$refresh"')
        ->toContain('$topupBotUrl')
        ->and($dashboard)->toContain('data-surface="service-detail"')
        ->toContain('wire:click="refreshServiceUsage"')
        ->toContain('wire:click="confirmRenewalPayment"')
        ->toContain('wire:click="confirmServiceStatus"')
        ->toContain('wire:click="revealServiceConnection"')
        ->and($demo)->toContain('data-surface="service-row"')
        ->toContain('data-surface="topup-row"')
        ->toContain('data-surface="wallet"')
        ->not->toContain('wire:click');
});

it('shares plan and native slider styling with demo without moving purchase or payment actions', function (): void {
    $shop = file_get_contents(resource_path('views/live/partials/shop-catalog.blade.php'));
    $dashboard = file_get_contents(resource_path('views/live/dashboard.blade.php'));
    $demo = file_get_contents(resource_path('views/live/demo-preview.blade.php'));
    $css = file_get_contents(resource_path('css/app.css'));

    expect($shop)->toContain('data-surface="plan"')
        ->toContain('data-value="plan-price"')
        ->toContain('data-surface="plan-selection"')
        ->toContain('data-surface="quote"')
        ->toContain('data-value="quote-total"')
        ->toContain('dg-builder-range')
        ->toContain("@island(name: 'shop-catalog', always: true)")
        ->toContain('type="range" name="volume_gb"')
        ->toContain('type="range" name="duration_days"')
        ->toContain('x-on:click="$wire.confirmOrder()"')
        ->not->toContain('wire:click="confirmWalletPayment"')
        ->and($dashboard)->toContain('data-surface="order-summary"')
        ->toContain('wire:click="prepareWalletPayment"')
        ->toContain('wire:click="confirmWalletPayment"')
        ->and($demo)->toContain('data-surface="plan"')
        ->toContain('data-value="plan-price"')
        ->toContain('dg-builder-range')
        ->not->toContain('wire:click')
        ->and($css)->toContain('.denagate-live input.dg-builder-range[type="range"]')
        ->toContain('accent-color: var(--color-dg-action);');
});

it('keeps the overview services shortcut short in Live and Demo', function (): void {
    $live = file_get_contents(resource_path('views/live/dashboard.blade.php'));
    $demo = file_get_contents(resource_path('views/live/demo-preview.blade.php'));

    expect($live)->toContain('wire:click="showSection(\'services\')" wire:target="showSection" wire:loading.attr="disabled" class="dg-btn-secondary w-full px-2">سرویس‌ها ←</button>')
        ->not->toContain('>فهرست سرویس‌ها ←</button>')
        ->and($demo)->toContain('x-on:click="demoSection = \'services\'" class="dg-btn-secondary w-full px-2">سرویس‌ها ←</button>')
        ->not->toContain('>فهرست سرویس‌ها ←</button>');
});
