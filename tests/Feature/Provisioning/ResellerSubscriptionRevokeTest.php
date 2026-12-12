<?php

declare(strict_types=1);

use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ManageResellerSubscriptionRevoke;
use App\Modules\Provisioning\Application\ManageResellerSubscriptionStatus;
use App\Modules\Provisioning\Application\RemnawaveSubscriptionLifecycle;
use App\Modules\Sales\Application\CalculatePlanQuote;
use App\Modules\Sales\Application\ConfigureProduct;
use App\Modules\Sales\Application\CreatePendingPlanOrder;
use App\Modules\Sales\Application\ManagePlanPricing;
use App\Modules\Sales\Application\ManagePlans;
use App\Modules\Sales\Application\PlanDefinition;
use App\Modules\Sales\Application\PlanPricingDefinition;
use App\Settings\ResellerServiceStatusSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->startOfSecond());
    config()->set('telegram.sales.enabled', true);
    config()->set('denagate_live.enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('services.remnawave.url', 'https://revoke-only.test');
    config()->set('services.remnawave.token', 'fake-revoke-token');
    config()->set('services.remnawave.squad_bindings_live_verified', true);
    config()->set('super_admin.telegram_ids', ['997651', '997654']);
    Role::findOrCreate('super-admin', 'web');
    Role::findOrCreate('member', 'web');
    Role::findOrCreate('reseller', 'web');
    Http::preventStrayRequests();
});

function rev02Fixture(): array
{
    $root = User::factory()->create();
    $root->assignRole('super-admin');
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 997651]);
    $buyer = User::factory()->create();
    $buyer->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $buyer->id, 'telegram_user_id' => 997652]);

    app(ConfigureProduct::class)->handle('revoke-control-test', 'سرویس آزمایشی');
    $plans = app(ManagePlans::class);
    $plan = $plans->create($root->id, new PlanDefinition(
        'revoke-control-test', 'revoke-control-30d', 'پلن تعویض', 'hybrid', 'preset', 'reseller',
        20, 30, 1, 100, 15, 90,
    ));
    $plans->confirmChange($root->id, $plans->requestChange($root->id, $plan->id, 1, 'activate'));
    $prices = app(ManagePlanPricing::class);
    $rev = $prices->configure($root->id, $plan->id, 2, 0,
        new PlanPricingDefinition('fixed', 1_000_000, 0, 0, 0, 35, 1));
    $prices->confirmChange($root->id, $prices->requestChange($root->id, $plan->id, 2, $rev, 'activate'));
    DB::table('sales_plan_internal_squad_bindings')->insert([
        'plan_id' => $plan->id, 'plan_revision' => 2,
        'internal_squad_uuid' => '123e4567-e89b-12d3-a456-426614174000',
        'verified_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $quote = app(CalculatePlanQuote::class)->handle($buyer->id, $plan->id, 30, 20);
    $orderId = app(CreatePendingPlanOrder::class)->handle(
        $buyer->id, $quote, bin2hex(random_bytes(16)),
    )->id;
    DB::table('sales_orders')->where('id', $orderId)->update(['status' => 'fulfilled']);
    DB::table('sales_fulfillment_outbox')->insert([
        'sales_order_id' => $orderId, 'event_key' => 'revoke-control:'.$orderId,
        'state' => 'completed', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $reference = 'sales-order:'.$orderId;
    $subId = DB::table('provisioning_subscriptions')->insertGetId([
        'reference' => $reference,
        'remote_username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'remote_user_id' => 52, 'state' => 'active',
        'last_operation_key' => 'revoke-control:original',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('provisioning_order_links')->insert([
        'sales_order_id' => $orderId, 'provisioning_subscription_id' => $subId,
        'created_at' => now(),
    ]);

    return ['root' => $root, 'buyer' => $buyer, 'order' => $orderId, 'sub' => $subId];
}

/** @return array<string,mixed> */
function rev02Remote(int $orderId, string $status): array
{
    $reference = 'sales-order:'.$orderId;

    return [
        'id' => 52,
        'shortUuid' => 'old-private-short',
        'username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'description' => 'SkyNetwork ref:'.hash('sha256', $reference),
        'status' => $status,
        'expireAt' => now()->addDays(10)->utc()->format('Y-m-d\TH:i:s\Z'),
        'trafficLimitBytes' => 20 * 1073741824,
        'trafficLimitStrategy' => 'NO_RESET',
        'subscriptionUrl' => 'https://secret.test/old-private-link',
        'userTraffic' => ['usedTrafficBytes' => 1073741824],
        'activeInternalSquads' => [],
    ];
}

function rev02Key(array $d, string $suffix = 'a'): string
{
    return 'sales:revoke:'.$d['order'].':'.$d['buyer']->id.':'.str_repeat($suffix, 32);
}

function rev02Viewer(): SubscriptionViewer
{
    return SubscriptionViewer::telegram(997652);
}

function rev02Rotate(array $remote): array
{
    return [...$remote, 'shortUuid' => 'new-private-short', 'subscriptionUrl' => 'https://secret.test/new-private-link'];
}

it('records one verified full revoke and returns the fresh link only to its current owner', function (): void {
    $d = rev02Fixture();
    $remote = rev02Remote($d['order'], 'ACTIVE');
    $posts = 0;
    Http::fake(function (Request $request) use (&$remote, &$posts) {
        if ($request->method() === 'POST') {
            $posts++;
            expect($request->url())->toBe('https://revoke-only.test/api/users/52/actions/revoke')
                ->and($request->data())->toBe(['revokeOnlyPasswords' => false])
                ->and(DB::table('provisioning_operations')->where('kind', 'revoke')->value('state'))->toBe('reserved');
            $remote = rev02Rotate($remote);
            $remote['userTraffic']['usedTrafficBytes']++;
        }

        return Http::response(['response' => $remote]);
    });

    $action = app(ManageResellerSubscriptionRevoke::class);
    $key = rev02Key($d);
    $action->change(rev02Viewer(), $d['order'], $key);
    $operation = DB::table('provisioning_operations')->where('idempotency_key', $key)->first();
    expect($operation->kind)->toBe('revoke')
        ->and($operation->state)->toBe('completed')
        ->and((int) $operation->actor_user_id)->toBe($d['buyer']->id)
        ->and($operation->expected_payload)->not->toContain('old-private-short', 'old-private-link', 'new-private-link', 'new-private-short')
        ->and(DB::table('provisioning_subscriptions')->where('id', $d['sub'])->value('state'))->toBe('active')
        ->and($action->result(rev02Viewer(), $d['order'], $key)->subscriptionUrl)->toBe($remote['subscriptionUrl'])
        ->and(fn () => $action->change(rev02Viewer(), $d['order'], $key))->toThrow(ValidationException::class)
        ->and($posts)->toBe(1)
        ->and(DB::table('billing_journals')->count())->toBe(0);
    Http::assertSentCount(4);

    $remote = rev02Remote($d['order'], 'ACTIVE');
    expect(fn () => $action->result(rev02Viewer(), $d['order'], $key))->toThrow(RuntimeException::class, 'no longer verified');
    $d['buyer']->syncRoles(['member']);
    expect(fn () => $action->result(rev02Viewer(), $d['order'], $key))->toThrow(AuthorizationException::class);
    expect($posts)->toBe(1);
});

it('rejects forged ownership, member, web actor and disabled gates before provider access', function (): void {
    $d = rev02Fixture();
    $other = User::factory()->create();
    $other->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $other->id, 'telegram_user_id' => 997653]);
    Http::fake();

    $action = app(ManageResellerSubscriptionRevoke::class);
    expect(fn () => $action->authorizeChange(SubscriptionViewer::telegram(997653), $d['order']))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->change(rev02Viewer(), $d['order'], 'forged'))->toThrow(ValidationException::class)
        ->and(fn () => $action->authorizeChange(SubscriptionViewer::web(), $d['order']))->toThrow(AuthorizationException::class);
    config()->set('services.remnawave.writes_enabled', false);
    expect(fn () => $action->authorizeChange(rev02Viewer(), $d['order']))->toThrow(AuthorizationException::class);
    config()->set('services.remnawave.writes_enabled', true);
    $d['buyer']->syncRoles(['member']);
    expect(fn () => $action->authorizeChange(rev02Viewer(), $d['order']))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('refuses disabled expired exhausted or foreign remote services before reserving', function (array $override): void {
    $d = rev02Fixture();
    Http::fake(['https://revoke-only.test/api/users/52' => Http::response(['response' => [...rev02Remote($d['order'], 'ACTIVE'), ...$override]])]);
    expect(fn () => app(ManageResellerSubscriptionRevoke::class)->change(rev02Viewer(), $d['order'], rev02Key($d)))
        ->toThrow(ValidationException::class);
    expect(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertSentCount(1);
})->with([
    'disabled' => [['status' => 'DISABLED']],
    'expired' => [['expireAt' => '2020-01-01T00:00:00Z']],
    'limited' => [['status' => 'LIMITED']],
    'exhausted' => [['userTraffic' => ['usedTrafficBytes' => 20 * 1073741824]]],
    'wrong identity' => [['description' => 'different ownership']],
    'wrong remote id' => [['id' => 99]],
]);

it('rejects changed local operation or revoked role during the provider preflight', function (string $race): void {
    $d = rev02Fixture();
    Http::fake(function (Request $request) use ($d, $race) {
        expect($request->method())->toBe('GET');
        if ($race === 'role') {
            $d['buyer']->syncRoles(['member']);
        } else {
            DB::table('provisioning_subscriptions')->where('id', $d['sub'])->update(['last_operation_key' => 'concurrent-update']);
        }

        return Http::response(['response' => rev02Remote($d['order'], 'ACTIVE')]);
    });
    expect(fn () => app(ManageResellerSubscriptionRevoke::class)->change(rev02Viewer(), $d['order'], rev02Key($d)))
        ->toThrow(AuthorizationException::class);
    expect(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertSentCount(1);
})->with(['role', 'key']);

it('holds uncertain revoke without replay or link delivery and requires explicit verified operator review', function (string $failure): void {
    $d = rev02Fixture();
    $remote = rev02Remote($d['order'], 'ACTIVE');
    $posts = 0;
    Http::fake(function (Request $request) use (&$remote, &$posts, $failure) {
        if ($request->method() === 'POST') {
            $posts++;
            if ($failure === 'timeout') {
                throw new ConnectionException('private-provider-timeout');
            }
            if ($failure === 'http') {
                return Http::response(['message' => 'private-provider-error'], 503);
            }
            if ($failure === 'changed quota') {
                return Http::response(['response' => [...rev02Rotate($remote), 'trafficLimitBytes' => 1]]);
            }

            return Http::response(['response' => $failure === 'post-read mismatch' ? rev02Rotate($remote) : $remote]);
        }

        return Http::response(['response' => $remote]);
    });
    Log::spy();
    $action = app(ManageResellerSubscriptionRevoke::class);
    $key = rev02Key($d);
    expect(fn () => $action->change(rev02Viewer(), $d['order'], $key))
        ->toThrow(RuntimeException::class, 'Remnawave revoke outcome is uncertain; reconciliation required.');
    expect(DB::table('provisioning_subscriptions')->where('id', $d['sub'])->value('state'))->toBe('needs_review')
        ->and(DB::table('provisioning_operations')->where('idempotency_key', $key)->value('state'))->toBe('needs_review')
        ->and(fn () => $action->change(rev02Viewer(), $d['order'], $key))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->change(rev02Viewer(), $d['order'], rev02Key($d, 'b')))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->result(rev02Viewer(), $d['order'], $key))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->reconcile($d['buyer']->id, $d['order'], $key))->toThrow(AuthorizationException::class)
        ->and(fn () => $action->reconcile($d['root']->id, $d['order'], $key))->toThrow(RuntimeException::class, 'remains unverified');
    Log::shouldHaveReceived('error')->once()->with('denagate.operation.subscription_revoke', [
        'stage' => 'provider_update', 'reason_code' => 'provider_outcome_uncertain', 'user_id' => $d['buyer']->id, 'order_id' => $d['order'],
    ]);

    // Operator-established desired outcome; review performs GET only.
    $remote = rev02Rotate($remote);
    $action->reconcile($d['root']->id, $d['order'], $key);
    expect(DB::table('provisioning_operations')->where('idempotency_key', $key)->value('state'))->toBe('completed')
        ->and($action->result(rev02Viewer(), $d['order'], $key)->subscriptionUrl)->toBe($remote['subscriptionUrl'])
        ->and($posts)->toBe(1);
})->with(['timeout', 'http', 'changed quota', 'post-read mismatch', 'unchanged']);

it('preserves the existing pause resume and renewal lifecycle after a successful revoke', function (): void {
    $d = rev02Fixture();
    $settings = app(ResellerServiceStatusSettings::class);
    $settings->enabled = true;
    $settings->save();
    $remote = rev02Remote($d['order'], 'ACTIVE');
    Http::fake(function (Request $request) use (&$remote) {
        if ($request->method() === 'POST') {
            $remote = rev02Rotate($remote);
        } elseif ($request->method() === 'PATCH') {
            foreach (['status', 'expireAt', 'trafficLimitBytes'] as $field) {
                if (isset($request[$field])) {
                    $remote[$field] = $request[$field];
                }
            }
        }

        return Http::response(['response' => $remote]);
    });
    app(ManageResellerSubscriptionRevoke::class)->change(rev02Viewer(), $d['order'], rev02Key($d));
    $status = app(ManageResellerSubscriptionStatus::class);
    $key = 'live:status:'.$d['order'].':'.$d['buyer']->id.':';
    $status->change($d['buyer']->id, $d['order'], 'disable', $key.str_repeat('b', 32));
    expect($status->canResume($d['buyer']->id, $d['order']))->toBeTrue();
    expect(fn () => app(ManageResellerSubscriptionRevoke::class)->change(rev02Viewer(), $d['order'], rev02Key($d, 'c')))
        ->toThrow(ValidationException::class);
    expect($status->canResume($d['buyer']->id, $d['order']))->toBeTrue();
    $status->change($d['buyer']->id, $d['order'], 'enable', $key.str_repeat('d', 32));
    $expires = now()->addDays(20)->utc()->format('Y-m-d\TH:i:s\Z');
    app(RemnawaveSubscriptionLifecycle::class)->renew('sales-order:'.$d['order'], 'renew-rev02:'.$d['order'], $expires, 30 * 1073741824);
    expect($remote['status'])->toBe('ACTIVE')
        ->and($remote['expireAt'])->toBe($expires)
        ->and($remote['shortUuid'])->toBe('new-private-short')
        ->and(DB::table('provisioning_operations')->where('state', 'completed')->count())->toBe(4);
});
