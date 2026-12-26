<?php

declare(strict_types=1);

use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ManageResellerWhiteLabel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

const WL_TEST_TABLE = 'provisioning_reseller_external_squads';

beforeEach(function (): void {
    config()->set('denagate_live.enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('services.remnawave.url', 'https://wl.example.test');
    config()->set('services.remnawave.token', 'fake-token');
    Role::findOrCreate('member', 'web');
    Role::findOrCreate('reseller', 'web');
    Http::preventStrayRequests();
});

function wlReseller(): User
{
    $user = User::factory()->create();
    $user->syncRoles(['reseller']);

    return $user;
}

/** @return array<string, mixed> */
function wlRemoteSquad(string $uuid, string $name): array
{
    return ['uuid' => $uuid, 'name' => $name, 'responseHeadersAdd' => ['profile-update-interval' => '12'],
        'responseHeadersRemove' => ['announce']];
}

it('isolates two reseller mappings, verifies writes, and makes repeated saves read only', function (): void {
    $one = wlReseller();
    $two = wlReseller();
    $this->actingAs($one)->withSession(['denagate_live.user_id' => $one->id]);
    $squads = [];
    $writes = 0;
    $action = app(ManageResellerWhiteLabel::class);
    $viewer = SubscriptionViewer::web();

    Http::fake(function (Request $request) use (&$squads, &$writes, $action, $viewer) {
        if ($request->method() === 'POST') {
            $writes++;
            // An overlapping save cannot reserve another write.
            expect(fn () => $action->save($viewer, 'concurrent', null))->toThrow(RuntimeException::class);
            $uuid = '550e8400-e29b-41d4-a716-44665544000'.count($squads);
            $squads[$uuid] = wlRemoteSquad($uuid, $request['name']);

            return Http::response(['response' => $squads[$uuid]]);
        }
        if ($request->method() === 'PATCH') {
            $writes++;
            $payload = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);
            $uuid = $payload['uuid'];
            $squads[$uuid]['responseHeadersAdd'] = $payload['responseHeadersAdd'];
            $squads[$uuid]['responseHeadersRemove'] = $payload['responseHeadersRemove'];

            return Http::response(['response' => $squads[$uuid]]);
        }
        if (str_ends_with($request->url(), '/external-squads')) {
            return Http::response(['response' => ['total' => count($squads), 'externalSquads' => array_values($squads)]]);
        }

        return Http::response(['response' => $squads[basename($request->url())]]);
    });
    $action->save($viewer, 'نماینده اول', 'https://support.example.test');
    expect($action->read($viewer))->toBe(['title' => 'نماینده اول', 'supportUrl' => 'https://support.example.test', 'state' => 'ready']);
    $action->save($viewer, 'نماینده اول', 'https://support.example.test');
    expect($writes)->toBe(2);

    $this->actingAs($two)->withSession(['denagate_live.user_id' => $two->id]);
    $action->save($viewer, 'نماینده دوم', null);
    expect($action->read($viewer)['title'])->toBe('نماینده دوم')
        ->and(DB::table(WL_TEST_TABLE)->distinct()->count('remote_uuid'))->toBe(2)
        ->and($writes)->toBe(4);

    $this->actingAs($one)->withSession(['denagate_live.user_id' => $one->id]);
    $action->save($viewer, null, null);
    expect($action->read($viewer))->toBe(['title' => null, 'supportUrl' => null, 'state' => 'ready'])
        ->and($squads['550e8400-e29b-41d4-a716-446655440000']['responseHeadersRemove'])->toBe(['announce', 'support-url'])
        ->and($squads['550e8400-e29b-41d4-a716-446655440001']['responseHeadersAdd']['profile-title'])->toBe('base64:'.base64_encode('نماینده دوم'));
});

it('blocks duplicate create after an uncertain provider response', function (): void {
    $actor = wlReseller();
    $this->actingAs($actor)->withSession(['denagate_live.user_id' => $actor->id]);
    $action = app(ManageResellerWhiteLabel::class);
    $posts = 0;
    Http::fake(function (Request $request) use (&$posts) {
        if ($request->method() === 'POST') {
            $posts++;
            throw new ConnectionException('simulated transport failure');
        }

        return Http::response(['response' => ['total' => 0, 'externalSquads' => []]]);
    });
    $viewer = SubscriptionViewer::web();

    expect(fn () => $action->save($viewer, 'name', null))->toThrow(RuntimeException::class)
        ->and($action->read($viewer)['state'])->toBe('needs_review')
        ->and(fn () => $action->save($viewer, 'name', null))->toThrow(RuntimeException::class)
        ->and(fn () => $action->reconcile($viewer))->toThrow(RuntimeException::class);
    expect($posts)->toBe(1)->and(DB::table(WL_TEST_TABLE)->count())->toBe(1);
});

it('requires current reseller session and write gate before contacting provider', function (): void {
    $actor = wlReseller();
    $this->actingAs($actor)->withSession(['denagate_live.user_id' => $actor->id + 1]);
    Http::fake();
    $action = app(ManageResellerWhiteLabel::class);
    $viewer = SubscriptionViewer::web();
    expect(fn () => $action->save($viewer, 'name', null))->toThrow(AuthorizationException::class);

    $this->withSession(['denagate_live.user_id' => $actor->id]);
    config()->set('services.remnawave.writes_enabled', false);
    expect(fn () => $action->save($viewer, 'name', null))->toThrow(AuthorizationException::class);
    config()->set('services.remnawave.writes_enabled', true);
    $actor->syncRoles(['member']);
    expect(fn () => $action->save($viewer, 'name', null))->toThrow(AuthorizationException::class);
    Http::assertNothingSent();
});

it('reconciles an ambiguous update by GET only after matching the reserved header hash', function (): void {
    $actor = wlReseller();
    $this->actingAs($actor)->withSession(['denagate_live.user_id' => $actor->id]);
    $uuid = '550e8400-e29b-41d4-a716-446655440000';
    $remote = wlRemoteSquad($uuid, 'dg-wl-test');
    DB::table(WL_TEST_TABLE)->insert([
        'reseller_user_id' => $actor->id, 'remote_name' => 'dg-wl-test', 'remote_uuid' => $uuid,
        'state' => 'ready', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $patches = 0;
    Http::fake(function (Request $request) use (&$remote, &$patches) {
        if ($request->method() === 'PATCH') {
            $patches++;
            $payload = json_decode($request->body(), true, 512, JSON_THROW_ON_ERROR);
            $remote['responseHeadersAdd'] = $payload['responseHeadersAdd'];
            $remote['responseHeadersRemove'] = $payload['responseHeadersRemove'];
            throw new ConnectionException('simulated response loss');
        }

        return Http::response(['response' => $remote]);
    });

    $action = app(ManageResellerWhiteLabel::class);
    $viewer = SubscriptionViewer::web();
    expect(fn () => $action->save($viewer, 'updated', null))->toThrow(RuntimeException::class)
        ->and($action->read($viewer)['title'])->toBeNull()
        ->and($action->read($viewer)['state'])->toBe('needs_review');
    $action->reconcile($viewer);
    expect($action->read($viewer)['title'])->toBe('updated')
        ->and($action->read($viewer)['state'])->toBe('ready')
        ->and($patches)->toBe(1);
});

it('checks immutable reseller order ownership and rejects unknown or unrelated membership without writes', function (): void {
    $actor = wlReseller();
    $other = wlReseller();
    $this->actingAs($actor)->withSession(['denagate_live.user_id' => $actor->id]);
    $uuid = '550e8400-e29b-41d4-a716-446655440000';
    DB::table(WL_TEST_TABLE)->insert([
        'reseller_user_id' => $actor->id, 'remote_name' => 'dg-wl-test', 'remote_uuid' => $uuid,
        'state' => 'ready', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $order = DB::table('sales_orders')->insertGetId([
        'buyer_user_id' => $actor->id, 'buyer_category' => 'reseller', 'idempotency_key' => 'wl-order',
        'product_slug' => 'wl', 'product_name' => 'test', 'duration_days' => 30, 'traffic_gb' => 10,
        'public_price_rials' => 1000, 'discount_percent' => 0, 'discount_rials' => 0, 'total_price_rials' => 1000,
        'status' => 'fulfilled', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $reference = 'sales-order:'.$order;
    $username = 'sk_'.substr(hash('sha256', $reference), 0, 24);
    $sub = DB::table('provisioning_subscriptions')->insertGetId([
        'reference' => $reference, 'remote_username' => $username, 'remote_user_id' => 52,
        'state' => 'active', 'last_operation_key' => 'wl-original', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('provisioning_order_links')->insert(['sales_order_id' => $order, 'provisioning_subscription_id' => $sub]);
    DB::table('sales_fulfillment_outbox')->insert([
        'sales_order_id' => $order, 'event_key' => 'wl-fulfilled', 'state' => 'completed',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $remote = [
        'id' => 52, 'username' => $username, 'description' => 'SkyNetwork ref:'.hash('sha256', $reference),
        'shortUuid' => 'test-short', 'subscriptionUrl' => 'https://subscriptions.example.test/test-short',
        'status' => 'ACTIVE', 'trafficLimitBytes' => 10737418240, 'trafficLimitStrategy' => 'NO_RESET',
        'expireAt' => now()->addDays(30)->toISOString(), 'activeInternalSquads' => [],
        'userTraffic' => ['usedTrafficBytes' => 0], 'externalSquadUuid' => null,
    ];
    Http::fake(function (Request $request) use (&$remote, $uuid) {
        expect($request->method())->toBe('GET');

        return Http::response(['response' => str_contains($request->url(), '/external-squads/')
            ? wlRemoteSquad($uuid, 'dg-wl-test') : $remote]);
    });

    $action = app(ManageResellerWhiteLabel::class);
    $viewer = SubscriptionViewer::web();
    $action->assertAssignmentEligible($viewer, $order);
    $remote['externalSquadUuid'] = $uuid;
    $action->assertAssignmentEligible($viewer, $order);
    $remote['externalSquadUuid'] = '550e8400-e29b-41d4-a716-446655440001';
    expect(fn () => $action->assertAssignmentEligible($viewer, $order))->toThrow(AuthorizationException::class);
    unset($remote['externalSquadUuid']);
    expect(fn () => $action->assertAssignmentEligible($viewer, $order))->toThrow(AuthorizationException::class);
    DB::table('sales_orders')->where('id', $order)->update(['buyer_category' => 'member']);
    expect(fn () => $action->assertAssignmentEligible($viewer, $order))->toThrow(AuthorizationException::class);
    $this->actingAs($other)->withSession(['denagate_live.user_id' => $other->id]);
    expect(fn () => $action->assertAssignmentEligible($viewer, $order))->toThrow(AuthorizationException::class);
});
