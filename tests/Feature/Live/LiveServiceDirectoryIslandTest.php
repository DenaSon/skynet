<?php

declare(strict_types=1);

use App\Interfaces\Web\Live\Dashboard;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

it('keeps list interactions in the directory Island and detail navigation on the root', function (): void {
    $directory = file_get_contents(resource_path('views/live/partials/service-directory.blade.php'));
    $dashboard = file_get_contents(resource_path('views/live/dashboard.blade.php'));

    expect($directory)->toContain("@island(name: 'service-directory', always: true)")
        ->toContain('$directory = $this->serviceDirectory;')
        ->toContain('wire:submit="searchServices"')
        ->toContain('wire:click="clearServiceSearch"')
        ->toContain('wire:click="nextServices(')
        ->toContain('wire:click="firstServices"')
        ->toContain('wire:click="checkServiceExpiries"')
        ->toContain('x-on:click="$wire.openService(')
        ->not->toContain('wire:click="openService(')
        ->not->toContain('confirmRenewalPayment')
        ->not->toContain('confirmServiceStatus')
        ->and($dashboard)->toContain("@include('live.partials.service-directory')")
        ->toContain('wire:click="backToServices"')
        ->toContain('wire:click="buySimilarService"');

    expect((new ReflectionMethod(Dashboard::class, 'serviceDirectory'))->getAttributes(Computed::class))
        ->toHaveCount(1);
});

it('shows the directory only on services and preserves the local search flow without provider calls', function (): void {
    $owner = User::factory()->create();
    $owner->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $owner->id, 'telegram_user_id' => 989453]);

    $this->actingAs($owner)->withSession(['denagate_live.user_id' => $owner->id]);

    Livewire::test(Dashboard::class)
        ->assertDontSee('جست‌وجو با نام مشتری')
        ->call('showSection', 'services')
        ->assertSee('جست‌وجو با نام مشتری')
        ->assertSee('هنوز سرویسی برای نمایش ندارید.')
        ->set('serviceSearchInput', 'sample')
        ->call('searchServices')
        ->assertSet('serviceSearchTerm', 'sample')
        ->assertSee('سرویسی با این نام پیدا نشد')
        ->call('clearServiceSearch')
        ->assertSet('serviceSearchTerm', '')
        ->assertSee('هنوز سرویسی برای نمایش ندارید.')
        ->call('showSection', 'credit')
        ->assertDontSee('جست‌وجو با نام مشتری')
        ->call('showSection', 'services')
        ->assertSee('جست‌وجو با نام مشتری');

    Http::assertNothingSent();
});
