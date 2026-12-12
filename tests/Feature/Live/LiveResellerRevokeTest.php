<?php

declare(strict_types=1);

use App\Interfaces\Web\Live\Dashboard;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ManageResellerSubscriptionRevoke;
use App\Modules\Provisioning\Jobs\RevokeResellerSubscriptionJob;
use App\Modules\Sales\Application\CalculatePlanQuote;
use App\Modules\Sales\Application\ConfigureProduct;
use App\Modules\Sales\Application\CreatePendingPlanOrder;
use App\Modules\Sales\Application\ManagePlanPricing;
use App\Modules\Sales\Application\ManagePlans;
use App\Modules\Sales\Application\PlanDefinition;
use App\Modules\Sales\Application\PlanPricingDefinition;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    $this->travelTo(now()->startOfSecond());
    config()->set('denagate_live.enabled', true);
    config()->set('denagate_live.revoke_enabled', true);
    config()->set('telegram.sales.enabled', true);
    config()->set('telegram.sales.revoke_enabled', false);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('services.remnawave.url', 'https://live-revoke.test');
    config()->set('services.remnawave.token', 'fake-live-revoke-token');
    config()->set('services.remnawave.squad_bindings_live_verified', true);
    config()->set('super_admin.telegram_ids', ['998651', '998654']);
    Role::findOrCreate('super-admin', 'web');
    Role::findOrCreate('member', 'web');
    Role::findOrCreate('reseller', 'web');
    Http::preventStrayRequests();
});

function liveRevokeFixture(): array
{
    $root = User::factory()->create();
    $root->assignRole('super-admin');
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 998651]);
    $buyer = User::factory()->create();
    $buyer->assignRole('reseller');
    TelegramAccount::query()->create(['user_id' => $buyer->id, 'telegram_user_id' => 998652]);

    app(ConfigureProduct::class)->handle('live-revoke-control-test', 'سرویس آزمایشی');
    $plans = app(ManagePlans::class);
    $plan = $plans->create($root->id, new PlanDefinition(
        'live-revoke-control-test', 'live-revoke-control-30d', 'پلن تعویض', 'hybrid', 'preset', 'reseller',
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
        'sales_order_id' => $orderId, 'event_key' => 'live-revoke-control:'.$orderId,
        'state' => 'completed', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $reference = 'sales-order:'.$orderId;
    $subId = DB::table('provisioning_subscriptions')->insertGetId([
        'reference' => $reference,
        'remote_username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'remote_user_id' => 52, 'state' => 'active',
        'last_operation_key' => 'live-revoke-control:original',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('provisioning_order_links')->insert([
        'sales_order_id' => $orderId, 'provisioning_subscription_id' => $subId,
        'created_at' => now(),
    ]);

    return ['root' => $root, 'buyer' => $buyer, 'order' => $orderId, 'sub' => $subId];
}

/** @return array<string,mixed> */
function liveRevokeRemote(int $orderId, string $status): array
{
    $reference = 'sales-order:'.$orderId;

    return [
        'id' => 52,
        'shortUuid' => 'live-old-private-short',
        'username' => 'sk_'.substr(hash('sha256', $reference), 0, 24),
        'description' => 'SkyNetwork ref:'.hash('sha256', $reference),
        'status' => $status,
        'expireAt' => now()->addDays(10)->utc()->format('Y-m-d\TH:i:s\Z'),
        'trafficLimitBytes' => 20 * 1073741824,
        'trafficLimitStrategy' => 'NO_RESET',
        'subscriptionUrl' => 'https://secret.test/live-old-private-link',
        'userTraffic' => ['usedTrafficBytes' => 1073741824],
        'activeInternalSquads' => [],
    ];
}

function liveRevokeRotated(array $remote): array
{
    return [...$remote, 'shortUuid' => 'live-new-private-short', 'subscriptionUrl' => 'https://secret.test/live-new-private-link'];
}

it('offers link rotation only on explicitly revealed eligible services when the Live gate is enabled', function (): void {
    $d = liveRevokeFixture();
    $this->actingAs($d['buyer'])->withSession(['denagate_live.user_id' => $d['buyer']->id]);
    Http::fake(['https://live-revoke.test/api/users/52' => Http::response(['response' => liveRevokeRemote($d['order'], 'ACTIVE')])]);
    config()->set('denagate_live.revoke_enabled', false);
    $page = Livewire::test(Dashboard::class)->call('showSection', 'services')->call('openService', $d['order'])
        ->assertDontSee('تعویض لینک اشتراک');
    Http::assertNothingSent();
    $page->call('revealServiceConnection')->assertSee('live-old-private-link')->assertDontSee('تعویض لینک اشتراک');
    config()->set('denagate_live.revoke_enabled', true);
    $page->call('hideServiceConnection')->assertDontSee('تعویض لینک اشتراک')
        ->call('revealServiceConnection')->assertSee('تعویض لینک اشتراک');
    Http::assertSentCount(2);
    expect(app(ManageResellerSubscriptionRevoke::class)->enabled())->toBeFalse()
        ->and(app(ManageResellerSubscriptionRevoke::class)->liveEnabled())->toBeTrue();
});

it('queues one confirmed rotation, clears the old credential, and reuses the verified link and QR card', function (): void {
    $d = liveRevokeFixture();
    $this->actingAs($d['buyer'])->withSession(['denagate_live.user_id' => $d['buyer']->id]);
    Queue::fake();
    $remote = liveRevokeRemote($d['order'], 'ACTIVE');
    $posts = 0;
    Http::fake(function (Request $request) use (&$remote, &$posts) {
        if ($request->method() === 'POST') {
            $posts++;
            expect($request->url())->toBe('https://live-revoke.test/api/users/52/actions/revoke')
                ->and($request->data())->toBe(['revokeOnlyPasswords' => false]);
            $remote = liveRevokeRotated($remote);
        }

        return Http::response(['response' => $remote]);
    });

    $page = Livewire::test(Dashboard::class)->call('showSection', 'services')->call('openService', $d['order'])
        ->call('revealServiceConnection')->assertSee('live-old-private-link')
        ->call('prepareServiceRevoke')
        ->assertSee('تأیید تعویض لینک اشتراک')
        ->assertSee('حجم و مدت اعتبار سرویس تغییر نمی‌کند')
        ->assertSet('serviceSubscriptionUrl', null)->assertSet('serviceQrDataUri', null)
        ->assertDontSee('live-old-private-link')->assertDontSee('live-new-private-link');
    Queue::assertNothingPushed();
    $token = $page->get('serviceRevokeConfirmToken');
    $cacheKey = 'denagate-live:revoke:'.$d['buyer']->id.':'.$d['order'].':'.hash('sha256', session()->getId()).':'.$token;
    expect(Cache::has($cacheKey))->toBeTrue()
        ->and(json_encode(Cache::get($cacheKey), JSON_THROW_ON_ERROR))->not->toContain('live-old-private-link', 'live-old-private-short');

    $page->call('confirmServiceRevoke')->assertSee('درخواست ثبت شد')->assertSee('بررسی نتیجه')
        ->assertSet('serviceRevokeConfirmToken', null)
        ->assertSet('serviceRevokeReceipt', $token)
        ->assertDontSee('تأیید و تعویض لینک')
        ->assertSet('serviceSubscriptionUrl', null);
    expect(Cache::has($cacheKey))->toBeFalse();
    $page->call('confirmServiceRevoke');
    Queue::assertPushed(RevokeResellerSubscriptionJob::class, 1);
    $job = Queue::pushed(RevokeResellerSubscriptionJob::class)->first();
    expect($job->fromLive)->toBeTrue()->and($job->telegramId)->toBeNull()
        ->and($job->operationKey)->toBe('live:revoke:'.$d['order'].':'.$d['buyer']->id.':'.$token)
        ->and($job->tries)->toBe(1)
        ->and($posts)->toBe(0);
    $page->call('checkServiceRevoke')->assertSet('serviceSubscriptionUrl', null)
        ->call('revealServiceConnection')->assertSet('serviceSubscriptionUrl', null);
    // Worker does not inherit the web authentication/session.
    Auth::logout();
    $job->handle(app(ManageResellerSubscriptionRevoke::class));
    $this->actingAs($d['buyer'])->withSession(['denagate_live.user_id' => $d['buyer']->id]);
    $page->call('checkServiceRevoke')->assertSee('لینک اشتراک با موفقیت تعویض شد')
        ->assertSet('serviceRevokeReceipt', null)
        ->assertSet('serviceSubscriptionUrl', $remote['subscriptionUrl'])
        ->assertSee('کپی لینک')->assertSee('کد QR اتصال سرویس')
        ->assertDontSee('live-old-private-link');
    expect($page->get('serviceQrDataUri'))->toStartWith('data:image/png;base64,')
        ->and($posts)->toBe(1)
        ->and(DB::table('provisioning_operations')->where('idempotency_key', $job->operationKey)->value('state'))->toBe('completed')
        ->and(DB::table('billing_journals')->count())->toBe(0);
});

it('retires unsubmitted confirmation on cancellation, hiding, navigation or expiration', function (string $navigation, array $args): void {
    $d = liveRevokeFixture();
    $this->actingAs($d['buyer'])->withSession(['denagate_live.user_id' => $d['buyer']->id]);
    Queue::fake();
    Http::fake(['https://live-revoke.test/api/users/52' => Http::response(['response' => liveRevokeRemote($d['order'], 'ACTIVE')])]);
    $page = Livewire::test(Dashboard::class)->call('showSection', 'services')->call('openService', $d['order'])
        ->call('revealServiceConnection')->call('prepareServiceRevoke');
    $token = $page->get('serviceRevokeConfirmToken');
    $cacheKey = 'denagate-live:revoke:'.$d['buyer']->id.':'.$d['order'].':'.hash('sha256', session()->getId()).':'.$token;
    expect(Cache::has($cacheKey))->toBeTrue();
    if ($navigation === 'expired') {
        $this->travel(4)->minutes();
        $page->call('confirmServiceRevoke');
    } else {
        $page->call($navigation, ...$args);
    }
    $page->assertSet('serviceRevokeConfirmToken', null)->assertSet('serviceSubscriptionUrl', null);
    expect(Cache::has($cacheKey))->toBeFalse();
    $page->call('confirmServiceRevoke');
    Queue::assertNothingPushed();
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
})->with([
    'cancel' => ['cancelServiceRevoke', []],
    'hide' => ['hideServiceConnection', []],
    'back' => ['backToServices', []],
    'section' => ['showSection', ['credit']],
    'pagination' => ['firstServices', []],
    'expired' => ['expired', []],
]);

it('rejects a stale displayed link, foreign ownership and non-Live web session before any write', function (): void {
    $d = liveRevokeFixture();
    $this->actingAs($d['buyer'])->withSession(['denagate_live.user_id' => $d['buyer']->id]);
    $remote = liveRevokeRemote($d['order'], 'ACTIVE');
    Queue::fake();
    Http::fake(function (Request $request) use (&$remote) {
        expect($request->method())->toBe('GET');

        return Http::response(['response' => $remote]);
    });
    $page = Livewire::test(Dashboard::class)->call('showSection', 'services')->call('openService', $d['order'])
        ->call('revealServiceConnection');
    $remote = liveRevokeRotated($remote);
    $page->call('prepareServiceRevoke')->assertSet('serviceRevokeConfirmToken', null)
        ->assertSet('serviceSubscriptionUrl', null)->assertSee('تعویض لینک فعلاً ممکن نیست');
    $other = User::factory()->create();
    $other->assignRole('reseller');
    $this->actingAs($other)->withSession(['denagate_live.user_id' => $other->id]);
    $action = app(ManageResellerSubscriptionRevoke::class);
    expect(fn () => $action->authorizeChange(SubscriptionViewer::web(), $d['order']))->toThrow(AuthorizationException::class);
    $this->actingAs($d['buyer'])->withSession(['denagate_live.user_id' => $other->id]);
    expect(fn () => $action->authorizeChange(SubscriptionViewer::web(), $d['order']))->toThrow(AuthorizationException::class);
    Queue::assertNothingPushed();
    expect(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertSentCount(2);
});

it('binds confirmation to its original web session, rejects replay after session regeneration', function (): void {
    $d = liveRevokeFixture();
    $this->actingAs($d['buyer'])->withSession(['denagate_live.user_id' => $d['buyer']->id]);
    Queue::fake();
    Http::fake(['https://live-revoke.test/api/users/52' => Http::response(['response' => liveRevokeRemote($d['order'], 'ACTIVE')])]);
    $page = Livewire::test(Dashboard::class)->call('showSection', 'services')->call('openService', $d['order'])
        ->call('revealServiceConnection')->call('prepareServiceRevoke');
    $oldSession = session()->getId();
    session()->regenerate();
    expect(session()->getId())->not->toBe($oldSession);
    $page->call('confirmServiceRevoke')->assertSet('serviceRevokeReceipt', null);
    Queue::assertNothingPushed();
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
});

it('rejects a queued request after role, gate, ownership or version changes and after its deadline', function (string $race): void {
    $d = liveRevokeFixture();
    $this->actingAs($d['buyer'])->withSession(['denagate_live.user_id' => $d['buyer']->id]);
    Queue::fake();
    $remote = liveRevokeRemote($d['order'], 'ACTIVE');
    Http::fake(function (Request $request) use (&$remote) {
        expect($request->method())->toBe('GET');

        return Http::response(['response' => $remote]);
    });
    Livewire::test(Dashboard::class)->call('showSection', 'services')->call('openService', $d['order'])
        ->call('revealServiceConnection')->call('prepareServiceRevoke')->call('confirmServiceRevoke');
    $job = Queue::pushed(RevokeResellerSubscriptionJob::class)->first();
    match ($race) {
        'role' => $d['buyer']->syncRoles(['member']),
        'gate' => config()->set('denagate_live.revoke_enabled', false),
        'owner' => DB::table('sales_orders')->where('id', $d['order'])->update(['buyer_user_id' => $d['root']->id]),
        'credential' => $remote = liveRevokeRotated($remote),
        'operation' => DB::table('provisioning_subscriptions')->where('id', $d['sub'])->update(['last_operation_key' => 'sales:concurrent']),
        'deadline' => $this->travel(4)->minutes(),
    };
    $job->handle(app(ManageResellerSubscriptionRevoke::class));
    expect(DB::table('provisioning_operations')->count())->toBe(0);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
})->with(['role', 'gate', 'owner', 'credential', 'operation', 'deadline']);

it('shares the reservation and version fence between Sales Bot and Live and distinguishes journal sources', function (): void {
    $d = liveRevokeFixture();
    $this->actingAs($d['buyer'])->withSession(['denagate_live.user_id' => $d['buyer']->id]);
    config()->set('telegram.sales.revoke_enabled', true);
    $remote = liveRevokeRemote($d['order'], 'ACTIVE');
    $posts = 0;
    Http::fake(function (Request $request) use (&$remote, &$posts) {
        if ($request->method() === 'POST') {
            $posts++;
            $remote = liveRevokeRotated($remote);
        }

        return Http::response(['response' => $remote]);
    });
    $action = app(ManageResellerSubscriptionRevoke::class);
    $web = SubscriptionViewer::web();
    $sales = SubscriptionViewer::telegram(998652);
    $webKey = 'live:revoke:'.$d['order'].':'.$d['buyer']->id.':'.str_repeat('a', 32);
    $salesKey = 'sales:revoke:'.$d['order'].':'.$d['buyer']->id.':'.str_repeat('b', 32);
    $version = $action->authorizeChange($web, $d['order']);
    $salesVersion = $action->authorizeChange($sales, $d['order']);
    $action->change($sales, $d['order'], $salesKey, $salesVersion);
    expect(fn () => $action->changeForLive($d['buyer']->id, $d['order'], $webKey, $version))->toThrow(ValidationException::class)
        ->and(fn () => $action->result($web, $d['order'], $salesKey))->toThrow(ValidationException::class)
        ->and($action->result($sales, $d['order'], $salesKey)->subscriptionUrl)->toBe($remote['subscriptionUrl'])
        ->and($posts)->toBe(1)
        ->and(DB::table('provisioning_operations')->count())->toBe(1);
});

it('never returns credentials or resubmits after an ambiguous provider result', function (): void {
    $d = liveRevokeFixture();
    $this->actingAs($d['buyer'])->withSession(['denagate_live.user_id' => $d['buyer']->id]);
    Queue::fake();
    $posts = 0;
    Http::fake(function (Request $request) use ($d, &$posts) {
        if ($request->method() === 'POST') {
            $posts++;

            return Http::response(['message' => 'sensitive-upstream-error'], 503);
        }

        return Http::response(['response' => liveRevokeRemote($d['order'], 'ACTIVE')]);
    });
    $page = Livewire::test(Dashboard::class)->call('showSection', 'services')->call('openService', $d['order'])
        ->call('revealServiceConnection')->call('prepareServiceRevoke')->call('confirmServiceRevoke');
    $job = Queue::pushed(RevokeResellerSubscriptionJob::class)->first();
    $job->handle(app(ManageResellerSubscriptionRevoke::class));
    $page->call('checkServiceRevoke')->assertSee('نامشخص است و نیازمند بررسی پشتیبانی است')
        ->assertSet('serviceSubscriptionUrl', null)->assertSet('serviceQrDataUri', null)
        ->assertDontSee('sensitive-upstream-error')->assertDontSee('live-old-private-link')
        ->call('checkServiceRevoke')->call('confirmServiceRevoke');
    Queue::assertPushed(RevokeResellerSubscriptionJob::class, 1);
    expect($posts)->toBe(1)
        ->and(DB::table('provisioning_operations')->where('idempotency_key', $job->operationKey)->value('state'))->toBe('needs_review');
});
