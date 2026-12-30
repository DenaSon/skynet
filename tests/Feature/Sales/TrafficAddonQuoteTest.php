<?php

declare(strict_types=1);

use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Sales\Application\CalculatePlanQuote;
use App\Modules\Sales\Application\ConfigureProduct;
use App\Modules\Sales\Application\CreatePendingPlanOrder;
use App\Modules\Sales\Application\ManagePlanPricing;
use App\Modules\Sales\Application\ManagePlans;
use App\Modules\Sales\Application\PlanDefinition;
use App\Modules\Sales\Application\PlanPricingDefinition;
use App\Modules\Sales\Application\QuoteTrafficAddon;
use App\Settings\TrafficAddonSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const ADDON_SQUAD = '123e4567-e89b-12d3-a456-426614174000';

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['997920', '997921']);
    Role::findOrCreate('reseller', 'web');
    config()->set('services.remnawave.url', 'https://addon.test');
    config()->set('services.remnawave.token', 'test-only');
    config()->set('services.remnawave.writes_enabled', false);
    config()->set('services.remnawave.squad_bindings_live_verified', true);
    Http::preventStrayRequests();
    Http::fake([]);
    app(ConfigureProduct::class)->handle('addon-plan', 'محصول تست');
});

function addonRate(int $rate): void
{
    $settings = TrafficAddonSettings::current();
    $settings->per_gb_toman = $rate;
    $settings->save();
}

/** @return array{order:int,plan:int,buyer:User,telegram:int} */
function addonFixture(bool $reseller = false, bool $unlimited = false): array
{
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 997920]);
    $buyer = User::factory()->create();
    if ($reseller) {
        $buyer->syncRoles(['reseller']);
    }
    $telegram = 997930 + $buyer->id;
    TelegramAccount::query()->create(['user_id' => $buyer->id, 'telegram_user_id' => $telegram]);

    $plans = app(ManagePlans::class);
    $plan = $plans->create($root->id, new PlanDefinition(
        'addon-plan', 'addon-service', 'اشتراک تست',
        $unlimited ? 'time' : 'hybrid', 'preset', 'both',
        $unlimited ? null : 20, 30, $unlimited ? null : 1, $unlimited ? null : 100, 15, 90,
    ));
    $plans->confirmChange($root->id, $plans->requestChange($root->id, $plan->id, 1, 'activate'));
    $prices = app(ManagePlanPricing::class);
    $revision = $prices->configure($root->id, $plan->id, 2, 0,
        new PlanPricingDefinition('fixed', 1_000_000, 0, 0, 0, 35, 100_000));
    $prices->confirmChange($root->id, $prices->requestChange($root->id, $plan->id, 2, $revision, 'activate'));

    DB::table('sales_plan_internal_squad_bindings')->insert([
        'plan_id' => $plan->id, 'plan_revision' => 2,
        'internal_squad_uuid' => ADDON_SQUAD,
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $quote = app(CalculatePlanQuote::class)->handle($buyer->id, $plan->id, 30, $unlimited ? null : 20);
    $order = app(CreatePendingPlanOrder::class)->handle($buyer->id, $quote, bin2hex(random_bytes(16)))->id;
    DB::table('sales_orders')->where('id', $order)->update(['status' => 'fulfilled']);
    $reference = 'sales-order:'.$order;
    $sub = DB::table('provisioning_subscriptions')->insertGetId([
        'reference' => $reference,
        'remote_username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'remote_user_id' => 52,
        'state' => 'active',
        'last_operation_key' => $reference.':create',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('provisioning_order_links')->insert([
        'sales_order_id' => $order, 'provisioning_subscription_id' => $sub, 'created_at' => now(),
    ]);

    return ['order' => $order, 'plan' => $plan->id, 'buyer' => $buyer, 'telegram' => $telegram];
}

/** @return array<string,mixed> */
function addonRemote(int $order): array
{
    $reference = 'sales-order:'.$order;

    return [
        'id' => 52,
        'shortUuid' => 'addon-short',
        'username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'status' => 'ACTIVE',
        'expireAt' => now()->addDays(3)->toIso8601String(),
        'trafficLimitBytes' => 20 * 1073741824,
        'trafficLimitStrategy' => 'NO_RESET',
        'subscriptionUrl' => 'https://private.example.test/credential',
        'userTraffic' => ['usedTrafficBytes' => 18 * 1073741824],
        'description' => 'SkyNetwork ref:'.hash('sha256', $reference),
        'activeInternalSquads' => [['uuid' => ADDON_SQUAD, 'name' => 'Staging']],
    ];
}

it('quotes a bounded extra-volume purchase in integer rials without creating orders, payments or writes', function (bool $reseller, int $discount, int $total): void {
    addonRate(6000);
    $data = addonFixture($reseller);
    $remote = addonRemote($data['order']);
    Http::fake(['https://addon.test/api/users/52' => Http::response(['response' => $remote])]);

    $action = app(QuoteTrafficAddon::class);
    $viewer = SubscriptionViewer::telegram($data['telegram']);
    $quote = $action->handle($viewer, $data['order'], 10);

    expect($quote->buyerUserId)->toBe($data['buyer']->id)
        ->and($quote->sourceOrderId)->toBe($data['order'])
        ->and($quote->trafficGb)->toBe(10)
        ->and($quote->perGbRials)->toBe(60_000)
        ->and($quote->publicPriceRials)->toBe(600_000)
        ->and($quote->discountPercent)->toBe($discount)
        ->and($quote->discountRials)->toBe(600_000 - $total)
        ->and($quote->totalPriceRials)->toBe($total)
        ->and($quote->expireAt)->toBe($remote['expireAt'])
        ->and($quote->currentLimitBytes)->toBe(20 * 1073741824)
        ->and($quote->usedBytes)->toBe(18 * 1073741824)
        ->and(json_encode($quote))->not->toContain('credential');

    expect(DB::table('sales_orders')->count())->toBe(1)
        ->and(DB::table('sales_order_settlements')->count())->toBe(0)
        ->and(DB::table('billing_journals')->count())->toBe(0)
        ->and(DB::table('sales_fulfillment_outbox')->count())->toBe(0)
        ->and(DB::table('provisioning_order_links')->count())->toBe(1);
    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([[false, 0, 600_000], [true, 35, 390_000]]);

it('reads the current tariff, rate and buyer category rather than an old order or cached discount', function (): void {
    addonRate(6000);
    $data = addonFixture(true);
    Http::fake(['https://addon.test/api/users/52' => Http::response(['response' => addonRemote($data['order'])])]);
    $action = app(QuoteTrafficAddon::class);
    $viewer = SubscriptionViewer::telegram($data['telegram']);

    expect($action->handle($viewer, $data['order'], 10)->totalPriceRials)->toBe(390_000);
    DB::table('sales_plan_prices')->where('plan_id', $data['plan'])->update(['reseller_discount_percent' => 50]);
    addonRate(8000);
    expect($action->handle($viewer, $data['order'], 10)->totalPriceRials)->toBe(400_000);
    $data['buyer']->syncRoles(['member']);
    expect($action->handle($viewer, $data['order'], 10)->discountPercent)->toBe(0)
        ->and($action->handle($viewer, $data['order'], 10)->totalPriceRials)->toBe(800_000);
});

it('allows volume exhaustion only while time remains and denies incompatible remote states', function (string $case, bool $allowed): void {
    addonRate(6000);
    $data = addonFixture();
    $remote = addonRemote($data['order']);
    $remote = match ($case) {
        'limited' => array_replace($remote, ['status' => 'LIMITED', 'userTraffic' => ['usedTrafficBytes' => $remote['trafficLimitBytes']]]),
        'limited-not-exhausted' => array_replace($remote, ['status' => 'LIMITED']),
        'expired' => array_replace($remote, ['status' => 'EXPIRED']),
        'elapsed' => array_replace($remote, ['expireAt' => now()->subSecond()->toIso8601String()]),
        'bad-expiry' => array_replace($remote, ['expireAt' => 'tomorrow']),
        'disabled' => array_replace($remote, ['status' => 'DISABLED']),
        'unlimited' => array_replace($remote, ['trafficLimitBytes' => 0]),
        'reset' => array_replace($remote, ['trafficLimitStrategy' => 'MONTH']),
        'squad-drift' => array_replace($remote, ['activeInternalSquads' => []]),
        'overflow' => array_replace($remote, ['trafficLimitBytes' => 9007199254740991]),
        'insufficient' => array_replace($remote, ['status' => 'LIMITED', 'userTraffic' => ['usedTrafficBytes' => 40 * 1073741824]]),
        default => $remote,
    };
    Http::fake(['https://addon.test/api/users/52' => Http::response(['response' => $remote])]);

    $quote = fn () => app(QuoteTrafficAddon::class)->handle(SubscriptionViewer::telegram($data['telegram']), $data['order'], 10);
    if ($allowed) {
        expect($quote()->trafficGb)->toBe(10);
    } else {
        expect($quote)->toThrow(ValidationException::class);
    }
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    ['limited', true], ['limited-not-exhausted', false], ['expired', false],
    ['elapsed', false], ['bad-expiry', false], ['disabled', false], ['unlimited', false],
    ['reset', false], ['squad-drift', false], ['overflow', false], ['insufficient', false],
]);

it('denies foreign, unconfigured, inactive or invalid local requests before any remote call', function (): void {
    $data = addonFixture();
    $action = app(QuoteTrafficAddon::class);
    $viewer = SubscriptionViewer::telegram($data['telegram']);
    expect(TrafficAddonSettings::current()->per_gb_toman)->toBe(0)
        ->and(fn () => $action->handle($viewer, $data['order'], 10))->toThrow(ValidationException::class);
    addonRate(6000);

    foreach ([0, -1, 501] as $gb) {
        expect(fn () => $action->handle($viewer, $data['order'], $gb))->toThrow(ValidationException::class);
    }

    $other = User::factory()->create();
    TelegramAccount::query()->create(['user_id' => $other->id, 'telegram_user_id' => 998000]);
    expect(fn () => $action->handle(SubscriptionViewer::telegram(998000), $data['order'], 10))->toThrow(ValidationException::class);
    $data['buyer']->forceFill(['is_active' => false])->save();
    expect(fn () => $action->handle($viewer, $data['order'], 10))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('rejects a time-only purchased plan before requesting the provider', function (): void {
    addonRate(6000);
    $data = addonFixture(unlimited: true);
    expect(fn () => app(QuoteTrafficAddon::class)->handle(SubscriptionViewer::telegram($data['telegram']), $data['order'], 10))
        ->toThrow(ValidationException::class);
    Http::assertNothingSent();
});

it('denies a missing active price without any writes', function (): void {
    addonRate(6000);
    $data = addonFixture();
    Http::fake(['https://addon.test/api/users/52' => Http::response(['response' => addonRemote($data['order'])])]);
    DB::table('sales_plan_prices')->where('plan_id', $data['plan'])->update(['status' => 'inactive']);
    $quote = fn () => app(QuoteTrafficAddon::class)->handle(SubscriptionViewer::telegram($data['telegram']), $data['order'], 10);
    expect($quote)->toThrow(ValidationException::class);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

it('rechecks identity after the provider request and does not expose a quote after revocation', function (): void {
    addonRate(6000);
    $data = addonFixture(true);
    Http::fake(['https://addon.test/api/users/52' => function () use ($data) {
        $data['buyer']->forceFill(['is_active' => false])->save();

        return Http::response(['response' => addonRemote($data['order'])]);
    }]);
    expect(fn () => app(QuoteTrafficAddon::class)->handle(SubscriptionViewer::telegram($data['telegram']), $data['order'], 10))
        ->toThrow(AuthorizationException::class);
    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

it('fails closed on provider outage and on a missing rate setting', function (): void {
    addonRate(6000);
    $data = addonFixture();
    Http::fake(['https://addon.test/api/users/52' => Http::response([], 503)]);
    $quote = fn () => app(QuoteTrafficAddon::class)->handle(SubscriptionViewer::telegram($data['telegram']), $data['order'], 10);
    expect($quote)->toThrow(RuntimeException::class);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    DB::table('settings')->where('group', 'traffic_addon')->delete();
    expect($quote)->toThrow(ValidationException::class);
    expect(DB::table('sales_orders')->count())->toBe(1)
        ->and(DB::table('billing_journals')->count())->toBe(0);
});
