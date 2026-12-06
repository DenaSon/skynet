<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ManageAdminArianetFloatingIps;
use App\Modules\Provisioning\Application\ManageSmartFloatingIpRotation;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteClient;
use App\Modules\Provisioning\Infrastructure\NodeSetup\FloatingIpv4Guest;
use App\Modules\Provisioning\Jobs\ContinueFloatingIpAssignmentJob;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['996501', '996502']);
    config()->set('services.arianet_cloud.read_token', 'fip02-fixture');
    config()->set('services.arianet_cloud.floating_operations_enabled', true);
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    config()->set('services.arianet_cloud.writes_enabled', false);
    config()->set('services.arianet_cloud.purchase_enabled', false);
    config()->set('services.arianet_cloud.operations_enabled', false);
    Http::preventStrayRequests();
});

function fip02Root(int $telegramId = 996501): User
{
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => $telegramId]);

    return $root;
}

function fip02Fake(): void
{
    $name = 'existing-fip';
    $assigned = config('fip02_fixture.initial_server');
    $deleted = false;
    $operation = 'create';
    Http::fake(static function (Request $request) use (&$name, &$assigned, &$deleted, &$operation) {
        $base = 'https://api.ariaservice.net/cloud/v1';
        $url = $request->url();
        if ($request->method() !== 'GET') {
            if (config('fip02_fixture.uncertain') === true) {
                return Http::response([], 503);
            }
            if (config('fip02_fixture.rejected') === true) {
                return Http::response(['code' => 'plan_sold_out'], 422);
            }
            if ($url === $base.'/floating-ips' && $request->method() === 'POST') {
                $name = $request['name'];
                $operation = 'create';

                return Http::response(['data' => ['id' => 81, 'name' => $name, 'type' => 'ipv4',
                    'datacenter' => 'ovh', 'server_id' => null], 'action_id' => 901], 201);
            }
            if ($url === $base.'/floating-ips/81/actions/assign' && $request->method() === 'POST') {
                $assigned = $request['server_id'];
                $operation = 'assign';

                return Http::response(['action_id' => 901], 202);
            }
            if ($url === $base.'/floating-ips/81/actions/unassign' && $request->method() === 'POST') {
                $assigned = null;
                $operation = 'unassign';

                return Http::response(['action_id' => 901], 202);
            }
            if ($url === $base.'/floating-ips/81' && $request->method() === 'DELETE') {
                $deleted = true;
                $operation = 'delete';

                return Http::response(['action_id' => 901], 202);
            }

            throw new RuntimeException('Unexpected fixture mutation.');
        }
        if ($url === $base.'/datacenters') {
            return Http::response(['data' => [['code' => 'ovh', 'name' => 'OVH', 'features' => ['floating_ips']]]]);
        }
        if ($url === $base.'/pricing') {
            return Http::response(['data' => [['sku' => 'floating_ipv4', 'datacenter' => 'ovh',
                'currency' => 'IRR', 'unit' => 'hour', 'is_active' => true,
                'hourly_price' => config('fip02_fixture.hourly', 137.5), 'monthly_price' => 100375]]]);
        }
        if ($url === $base.'/limits') {
            return Http::response(['data' => [['datacenter' => 'ovh', 'limits' => [
                ['resource' => 'floating_ips', 'used' => config('fip02_fixture.used', 1), 'limit' => 5],
            ]]]]);
        }
        if ($url === $base.'/floating-ips/81') {
            if (config('fip02_fixture.failed_resource') === 'unknown') {
                return Http::response([], 503);
            }
            if (config('fip02_fixture.failed_resource') === 'generic_404') {
                return Http::response([], 404);
            }

            return $deleted || config('fip02_fixture.failed_resource') === 'missing' ? Http::response(['code' => 'not_found'], 404) : Http::response(['data' => [
                'id' => 81, 'datacenter' => 'ovh', 'type' => 'ipv4', 'name' => $name,
                'ip' => '8.8.8.8', 'server_id' => config('fip03_fixture.server_override', $assigned), 'protection_delete' => config('fip02_fixture.protected', false),
            ]]);
        }
        if ($url === $base.'/floating-ips/81/actions') {
            return Http::response(['data' => config('fip02_fixture.running', false) ? [['status' => 'running']] : []]);
        }
        if ($url === $base.'/servers/90' || $url === $base.'/servers/91' || $url === $base.'/servers/92') {
            $id = (int) basename($url);

            return Http::response(['data' => ['id' => $id, 'name' => 'Fixture-'.$id, 'status' => 'running',
                'datacenter' => $id === 92 ? 'other' : 'ovh', 'ipv4' => config('fip03_fixture.primary', '9.9.9.9'), 'locked' => false]]);
        }
        if ($url === $base.'/actions/901') {
            return Http::response(['data' => ['id' => 901, 'command' => $operation,
                'status' => config('fip02_fixture.result', 'success'),
                'error' => config('fip02_fixture.error'),
                'resource' => ['type' => 'floating_ip', 'id' => config('fip02_fixture.resource', 81)]]]);
        }
        if (str_starts_with($url, $base.'/actions?')) {
            return Http::response(['data' => config('fip02_fixture.active_action', false) ? [['status' => 'running']] : []]);
        }

        return Http::response([], 404);
    });
}

function fip02Mutations(): int
{
    return collect(Http::recorded())->filter(static fn (array $pair): bool => $pair[0]->method() !== 'GET')->count();
}

it('purchases one unattached IPv4 only after a fresh paid confirmation and verifies the exact receipt', function (): void {
    fip02Fake();
    $actor = fip02Root();
    $other = fip02Root(996502);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $ops->preparePurchase($actor->id, 'ovh');
    expect($intent['snapshot']['hourly'])->toBe(137.5)
        ->and($intent['snapshot']['name'])->not->toContain($intent['token'])
        ->and(fip02Mutations())->toBe(0);
    expect(fn () => $ops->confirm($other->id, $intent['id'], $intent['token']))->toThrow(RuntimeException::class);
    $ops->confirm($actor->id, $intent['id'], $intent['token']);
    expect($ops->status($actor->id, $intent['id'])['status'])->toBe('accepted')
        ->and(fn () => $ops->confirm($actor->id, $intent['id'], $intent['token']))->toThrow(RuntimeException::class);
    config()->set('services.arianet_cloud.floating_operations_enabled', false);
    $ops->reconcile($other->id, $intent['id']);
    expect($ops->status($actor->id, $intent['id'])['status'])->toBe('completed')
        ->and(DB::table('arianet_cloud_floating_operations')->value('active_key'))->toBeNull()
        ->and(DB::table('network_ips')->count())->toBe(0)
        ->and(fip02Mutations())->toBe(1);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST' && $r->url() === 'https://api.ariaservice.net/cloud/v1/floating-ips'
        && $r['type'] === 'ipv4' && $r['datacenter'] === 'ovh' && ! isset($r['server_id']));
});

it('assigns, transfers directly, unassigns and deletes only after independently verified resource outcomes', function (): void {
    fip02Fake();
    $actor = fip02Root();
    $ops = app(ManageAdminArianetFloatingIps::class);
    expect(fn () => $ops->prepareOperation($actor->id, 81, 'assign', 92))->toThrow(RuntimeException::class);
    foreach ([['assign', 90], ['assign', 91], ['unassign', null], ['delete', null]] as [$operation, $target]) {
        $intent = $ops->prepareOperation($actor->id, 81, $operation, $target);
        $ops->confirm($actor->id, $intent['id'], $intent['token']);
        expect($ops->status($actor->id, $intent['id'])['status'])->toBe('accepted');
        $ops->reconcile($actor->id, $intent['id']);
        expect($ops->status($actor->id, $intent['id'])['status'])->toBe('completed');
        if ($operation === 'assign') {
            expect(fn () => $ops->prepareOperation($actor->id, 81, 'delete'))->toThrow(RuntimeException::class);
        }
    }
    expect(fip02Mutations())->toBe(4)
        ->and(DB::table('network_ips')->count())->toBe(0);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/floating-ips/81/actions/assign') && $r['server_id'] === 91);
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'DELETE' && str_ends_with($r->url(), '/floating-ips/81'));
});

it('expires changed prices and stale assignment previews without a write', function (): void {
    fip02Fake();
    $actor = fip02Root();
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $ops->preparePurchase($actor->id, 'ovh');
    config()->set('fip02_fixture.hourly', 150);
    expect(fn () => $ops->confirm($actor->id, $intent['id'], $intent['token']))->toThrow(RuntimeException::class)
        ->and($ops->status($actor->id, $intent['id'])['status'])->toBe('expired');
    $delete = $ops->prepareOperation($actor->id, 81, 'delete');
    config()->set('fip02_fixture.protected', true);
    expect(fn () => $ops->confirm($actor->id, $delete['id'], $delete['token']))->toThrow(RuntimeException::class)
        ->and(fip02Mutations())->toBe(0);
});

it('never resends uncertain purchases, permits explicit quiet review and distinguishes provider rejection', function (): void {
    fip02Fake();
    $actor = fip02Root();
    $ops = app(ManageAdminArianetFloatingIps::class);
    config()->set('fip02_fixture.uncertain', true);
    $intent = $ops->preparePurchase($actor->id, 'ovh');
    $ops->confirm($actor->id, $intent['id'], $intent['token']);
    expect($ops->status($actor->id, $intent['id'])['status'])->toBe('uncertain')
        ->and($ops->status($actor->id, $intent['id'])['snapshot']['lastFailure']['stage'])->toBe('cloud_write')
        ->and($ops->status($actor->id, $intent['id'])['snapshot']['lastFailure']['reason_code'])->toBe('provider_outcome_uncertain')
        ->and($ops->status($actor->id, $intent['id'])['snapshot']['lastFailure']['http_status'])->toBe(503)
        ->and(fn () => $ops->preparePurchase($actor->id, 'ovh'))->toThrow(RuntimeException::class)
        ->and(fn () => $ops->reviewUnknown($actor->id, $intent['id']))->toThrow(RuntimeException::class);
    $ops->reconcile($actor->id, $intent['id']);
    expect(fip02Mutations())->toBe(1);
    $this->travel(11)->minutes();
    $ops->reviewUnknown($actor->id, $intent['id']);
    expect($ops->status($actor->id, $intent['id'])['status'])->toBe('reviewed');
    config()->set('fip02_fixture.uncertain', false);
    config()->set('fip02_fixture.rejected', true);
    $next = $ops->preparePurchase($actor->id, 'ovh');
    $ops->confirm($actor->id, $next['id'], $next['token']);
    expect($ops->status($actor->id, $next['id'])['status'])->toBe('failed')
        ->and($ops->status($actor->id, $next['id'])['failureCode'])->toBe('plan_sold_out')
        ->and($ops->status($actor->id, $next['id'])['snapshot']['lastFailure']['reason_code'])->toBe('provider_rejected')
        ->and(fip02Mutations())->toBe(2);
});

it('rejects unauthorized and disabled writes, exhausted quota and protected or busy resources', function (): void {
    fip02Fake();
    $actor = fip02Root();
    $member = User::factory()->create();
    $ops = app(ManageAdminArianetFloatingIps::class);
    expect(fn () => $ops->preparePurchase($member->id, 'ovh'))->toThrow(AuthorizationException::class);
    config()->set('services.arianet_cloud.floating_operations_enabled', false);
    expect(fn () => $ops->preparePurchase($actor->id, 'ovh'))->toThrow(RuntimeException::class)
        ->and(fn () => app(ArianetCloudWriteClient::class)->floatingAction(81, 'assign', 90))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
    config()->set('services.arianet_cloud.floating_operations_enabled', true);
    config()->set('fip02_fixture.used', 5);
    expect(fn () => $ops->preparePurchase($actor->id, 'ovh'))->toThrow(RuntimeException::class, 'Floating IPv4 quota is exhausted.');
    config()->set('fip02_fixture.running', true);
    expect(fn () => $ops->prepareOperation($actor->id, 81, 'assign', 90))->toThrow(RuntimeException::class)
        ->and(fip02Mutations())->toBe(0);
});

it('retains accepted state on mismatched action or nonterminal result and supports cancelling a preview', function (): void {
    fip02Fake();
    $actor = fip02Root();
    $ops = app(ManageAdminArianetFloatingIps::class);
    $cancel = $ops->prepareOperation($actor->id, 81, 'assign', 90);
    $ops->cancel($actor->id, $cancel['id'], $cancel['token']);
    expect(fn () => $ops->confirm($actor->id, $cancel['id'], $cancel['token']))->toThrow(RuntimeException::class);
    $intent = $ops->prepareOperation($actor->id, 81, 'assign', 90);
    $ops->confirm($actor->id, $intent['id'], $intent['token']);
    config()->set('fip02_fixture.resource', 82);
    expect(fn () => $ops->reconcile($actor->id, $intent['id']))->toThrow(RuntimeException::class)
        ->and($ops->status($actor->id, $intent['id'])['status'])->toBe('accepted');
    config()->set('fip02_fixture.resource', 81);
    config()->set('fip02_fixture.result', 'running');
    $ops->reconcile($actor->id, $intent['id']);
    expect($ops->status($actor->id, $intent['id'])['status'])->toBe('accepted')
        ->and(fip02Mutations())->toBe(1);
});

it('routes the private Admin Floating IP preview with Rich confirmation and no provider write before consent', function (): void {
    fip02Fake();
    fip02Root();
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(996501, false, 'Root'));
    $bot->setCommonChat(Chat::make(996501, ChatType::PRIVATE));
    $bot->hearCallbackQueryData('fip:catalog:1')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('fip2:buy:ovh')->reply()->assertCalled('editMessageText');
    expect(DB::table('arianet_cloud_floating_operations')->where('status', 'prepared')->count())->toBe(1)
        ->and(fip02Mutations())->toBe(0);
    $bot->setCommonChat(Chat::make(-1001234, ChatType::GROUP));
    $bot->hearCallbackQueryData('fip2:buy:ovh')->reply();
    expect(DB::table('arianet_cloud_floating_operations')->count())->toBe(1)
        ->and(fip02Mutations())->toBe(0);
});

function fip03GuestMock(): MockInterface
{
    $mock = Mockery::mock(FloatingIpv4Guest::class);
    app()->instance(FloatingIpv4Guest::class, $mock);

    return $mock;
}

it('FIP-03 uses the existing journal and pinned primary endpoint, with no Cloud write or bank capture', function (): void {
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    config()->set('services.arianet_cloud.floating_operations_enabled', false);
    config()->set('fip02_fixture.initial_server', 90);
    fip02Fake();
    $actor = fip02Root();
    $guest = fip03GuestMock();
    $host = ['fingerprint' => 'SHA256:fixture', 'knownHost' => '9.9.9.9 ssh-ed25519 fixture'];
    $guest->shouldReceive('host')->once()->with('9.9.9.9')->andReturn($host);
    $guest->shouldReceive('run')->once()->with('9.9.9.9', '8.8.8.8', 81, $host['knownHost'], $host['fingerprint'], 'configure')
        ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
    $guest->shouldReceive('run')->once()->with('9.9.9.9', '8.8.8.8', 81, $host['knownHost'], $host['fingerprint'], 'inspect')
        ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'unverified']);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $ops->prepareGuest($actor->id, 81, 'configure');
    expect($intent['snapshot']['targetIp'])->toBe('9.9.9.9')
        ->and($intent['snapshot']['fingerprint'])->toBe($host['fingerprint'])
        ->and(DB::table('arianet_cloud_floating_operations')->value('status'))->toBe('prepared');
    $ops->confirm($actor->id, $intent['id'], $intent['token']);
    expect($ops->status($actor->id, $intent['id'])['status'])->toBe('completed')
        ->and($ops->status($actor->id, $intent['id'])['snapshot']['guestResult']['reachability'])->toBe('verified')
        ->and(fn () => $ops->confirm($actor->id, $intent['id'], $intent['token']))->toThrow(RuntimeException::class);
    $ops->reconcile($actor->id, $intent['id']);
    expect($ops->status($actor->id, $intent['id'])['snapshot']['guestResult']['reachability'])->toBe('unverified')
        ->and(DB::table('network_ips')->count())->toBe(0)
        ->and(fip02Mutations())->toBe(0);
});

it('FIP-03 rejects stale assignment, role loss, disabled or unattached resources before SSH mutation', function (): void {
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    config()->set('fip02_fixture.initial_server', 90);
    fip02Fake();
    $actor = fip02Root();
    $guest = fip03GuestMock();
    $guest->shouldReceive('host')->twice()->with('9.9.9.9')
        ->andReturn(['fingerprint' => 'SHA256:fixture', 'knownHost' => '9.9.9.9 ssh-ed25519 fixture']);
    $guest->shouldNotReceive('run');
    $ops = app(ManageAdminArianetFloatingIps::class);
    $member = User::factory()->create();
    expect(fn () => $ops->prepareGuest($member->id, 81, 'configure'))->toThrow(AuthorizationException::class);
    config()->set('services.arianet_cloud.floating_guest_enabled', false);
    expect(fn () => $ops->prepareGuest($actor->id, 81, 'configure'))->toThrow(RuntimeException::class);
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    config()->set('fip03_fixture.server_override', null);
    expect(fn () => $ops->prepareGuest($actor->id, 81, 'configure'))->toThrow(RuntimeException::class);
    config()->set('fip03_fixture.server_override', 90);
    $intent = $ops->prepareGuest($actor->id, 81, 'configure');
    config()->set('fip03_fixture.primary', '1.1.1.1');
    expect(fn () => $ops->confirm($actor->id, $intent['id'], $intent['token']))->toThrow(RuntimeException::class)
        ->and($ops->status($actor->id, $intent['id'])['status'])->toBe('expired');
    config()->set('fip03_fixture.primary', '9.9.9.9');
    $next = $ops->prepareGuest($actor->id, 81, 'remove');
    $actor->syncRoles([]);
    expect(fn () => $ops->confirm($actor->id, $next['id'], $next['token']))->toThrow(AuthorizationException::class)
        ->and(fip02Mutations())->toBe(0);
});

it('FIP-03 never replays uncertain SSH writes and reconciles removal by inspection only', function (): void {
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    config()->set('fip02_fixture.initial_server', 90);
    fip02Fake();
    $actor = fip02Root();
    $guest = fip03GuestMock();
    $guest->shouldReceive('host')->once()->with('9.9.9.9')
        ->andReturn(['fingerprint' => 'SHA256:fixture', 'knownHost' => '9.9.9.9 ssh-ed25519 fixture']);
    $guest->shouldReceive('run')->once()->with('9.9.9.9', '8.8.8.8', 81, '9.9.9.9 ssh-ed25519 fixture', 'SHA256:fixture', 'remove')
        ->andThrow(new RuntimeException('SSH outcome uncertain.'));
    $guest->shouldReceive('run')->once()->with('9.9.9.9', '8.8.8.8', 81, '9.9.9.9 ssh-ed25519 fixture', 'SHA256:fixture', 'inspect')
        ->andReturn(['state' => 'absent', 'interface' => 'ens3', 'os' => 'debian', 'reachability' => 'not_checked']);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $ops->prepareGuest($actor->id, 81, 'remove');
    $ops->confirm($actor->id, $intent['id'], $intent['token']);
    expect($ops->status($actor->id, $intent['id'])['status'])->toBe('uncertain')
        ->and(fn () => $ops->prepareOperation($actor->id, 81, 'unassign'))->toThrow(RuntimeException::class)
        ->and(fn () => $ops->confirm($actor->id, $intent['id'], $intent['token']))->toThrow(RuntimeException::class);
    config()->set('services.arianet_cloud.floating_guest_enabled', false);
    $ops->reconcile($actor->id, $intent['id']);
    expect($ops->status($actor->id, $intent['id'])['status'])->toBe('completed')
        ->and(DB::table('arianet_cloud_floating_operations')->value('active_key'))->toBeNull()
        ->and(fip02Mutations())->toBe(0);
});

it('FIP-05A blocks a bank duplicate at strict assignment preparation and again at confirmation without changing the manual path', function (): void {
    fip02Fake();
    $actor = fip02Root();
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $ops->prepareOperation($actor->id, 81, 'assign', 90, strictBank: true);
    app(NetworkIpRegistry::class)->registerManual(['8.8.8.8'], NetworkIpRegistry::HEALTH_LIKELY);

    expect(fn () => $ops->confirm($actor->id, $intent['id'], $intent['token']))->toThrow(RuntimeException::class)
        ->and($ops->status($actor->id, $intent['id'])['status'])->toBe('expired')
        ->and(fn () => $ops->prepareOperation($actor->id, 81, 'assign', 90, strictBank: true))->toThrow(RuntimeException::class)
        ->and(fip02Mutations())->toBe(0);

    $manual = $ops->prepareOperation($actor->id, 81, 'assign', 90);
    $ops->confirm($actor->id, $manual['id'], $manual['token']);
    expect(fip02Mutations())->toBe(1);
});

it('FIP-05A records a purchased duplicate and its bank evidence without assigning, buying again or exposing the parent to manual actions', function (): void {
    Log::spy();
    config()->set('telegram_notifications.operational_alerts_enabled', false);
    fip02Fake();
    $actor = fip02Root();
    $other = fip02Root(996502);
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $purchase = $ops->preparePurchase($actor->id, 'ovh');
    $ops->confirm($actor->id, $purchase['id'], $purchase['token']);
    app(NetworkIpRegistry::class)->registerManual(['8.8.8.8'], NetworkIpRegistry::HEALTH_LIKELY);
    $id = (int) DB::table('arianet_cloud_floating_operations')->insertGetId([
        'actor_user_id' => $actor->id,
        'active_key' => 'rotation:90',
        'operation' => 'rotation',
        'token_hash' => hash('sha256', 'parent-fixture'),
        'snapshot' => json_encode([
            'childId' => $purchase['id'], 'datacenter' => 'ovh', 'serverId' => 90,
            'primaryIp' => '9.9.9.9', 'currentIp' => '9.9.9.9',
        ], JSON_THROW_ON_ERROR),
        'status' => 'purchasing',
        'expires_at' => now()->addMinutes(10),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $rotation = app(ManageSmartFloatingIpRotation::class);

    expect(fn () => $rotation->advance($other->id, $id))->toThrow(RuntimeException::class)
        ->and($rotation->advance($actor->id, $id))->toBeTrue()
        ->and($rotation->advance($actor->id, $id))->toBeTrue()
        ->and($rotation->status($actor->id, $id)['status'])->toBe('duplicate')
        ->and($rotation->status($actor->id, $id)['snapshot']['newIp'])->toBe('8.8.8.8')
        ->and($rotation->status($actor->id, $id)['snapshot']['duplicate']['ip']['manualHealth'])->toBe(NetworkIpRegistry::HEALTH_LIKELY)
        ->and(fip02Mutations())->toBe(1)
        ->and(fn () => $ops->status($actor->id, $id))->toThrow(RuntimeException::class)
        ->and(array_column($ops->history($actor->id), 'id'))->not->toContain($id);
    Log::shouldHaveReceived('warning')->once()->with('denagate.operation.floating_ip_duplicate', [
        'stage' => 'preflight',
        'reason_code' => 'floating_ip_duplicate',
        'operation_id' => $id,
        'server_id' => 90,
    ]);
    Log::shouldNotHaveReceived('error');
});

it('FIP-05A does not replay a prepared or uncertain purchase checkpoint after interruption', function (bool $dispatch): void {
    fip02Fake();
    $actor = fip02Root();
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $purchase = $ops->preparePurchase($actor->id, 'ovh');
    if ($dispatch) {
        config()->set('fip02_fixture.uncertain', true);
        $ops->confirm($actor->id, $purchase['id'], $purchase['token']);
    }
    $id = (int) DB::table('arianet_cloud_floating_operations')->insertGetId([
        'actor_user_id' => $actor->id,
        'active_key' => 'rotation:90',
        'operation' => 'rotation',
        'token_hash' => hash('sha256', 'interrupted-parent-fixture'),
        'snapshot' => json_encode(['childId' => $purchase['id']], JSON_THROW_ON_ERROR),
        'status' => 'purchasing',
        'expires_at' => now()->addMinutes(10),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $rotation = app(ManageSmartFloatingIpRotation::class);
    expect($rotation->advance($actor->id, $id))->toBeTrue()
        ->and($rotation->advance($actor->id, $id))->toBeTrue()
        ->and($rotation->status($actor->id, $id)['status'])->toBe('review')
        ->and(fip02Mutations())->toBe($dispatch ? 1 : 0);
})->with([false, true]);

it('expires only a bound undispatched child purchase and releases its parent after a worker interruption', function (): void {
    fip02Fake();
    $actor = fip02Root();
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    $id = (int) DB::table('arianet_cloud_floating_operations')->insertGetId([
        'actor_user_id' => $actor->id, 'active_key' => 'rotation:90',
        'operation' => 'rotation', 'token_hash' => hash('sha256', 'undispatched-parent'),
        'snapshot' => json_encode(['serverId' => 90], JSON_THROW_ON_ERROR),
        'status' => 'queued', 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $child = $ops->preparePurchase($actor->id, 'ovh', rotationId: $id);
    DB::table('arianet_cloud_floating_operations')->where('id', $id)->update([
        'status' => 'purchasing',
        'snapshot' => json_encode(['serverId' => 90, 'childId' => $child['id'], 'receipts' => ['purchasing' => $child['id']]], JSON_THROW_ON_ERROR),
    ]);
    $rotation = app(ManageSmartFloatingIpRotation::class);
    $rotation->workerFailed($actor->id, $id, new RuntimeException('secret provider payload must not be stored'));
    $status = $rotation->status($actor->id, $id);

    expect($status['status'])->toBe('failed')
        ->and($status['snapshot']['reviewStage'])->toBe('purchasing')
        ->and($status['snapshot']['lastFailure']['reason_code'])->toBe('unexpected_failure')
        ->and(json_encode($status['snapshot'], JSON_THROW_ON_ERROR))->not->toContain('secret provider payload')
        ->and($ops->status($actor->id, $child['id'])['status'])->toBe('expired')
        ->and(DB::table('arianet_cloud_floating_operations')->whereNotNull('active_key')->count())->toBe(0)
        ->and(fn () => $ops->confirm($actor->id, $child['id'], $child['token']))->toThrow(RuntimeException::class)
        ->and($ops->preparePurchase($actor->id, 'ovh')['id'])->not->toBe($child['id'])
        ->and(fip02Mutations())->toBe(0);
});

it('integrates assignment and guest configuration with one approval and no duplicate provider or SSH write', function (): void {
    Queue::fake();
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    fip02Fake();
    $actor = fip02Root();
    $guest = fip03GuestMock();
    $host = ['fingerprint' => 'SHA256:fixture', 'knownHost' => '9.9.9.9 ssh-ed25519 fixture'];
    $guest->shouldReceive('host')->twice()->with('9.9.9.9')->andReturn($host);
    $guest->shouldReceive('run')->once()->with('9.9.9.9', '8.8.8.8', 81, $host['knownHost'], $host['fingerprint'], 'configure')
        ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $ops->prepareAssignment($actor->id, 81, 90);
    expect($intent['snapshot']['fingerprint'])->toBe($host['fingerprint'])
        ->and(fip02Mutations())->toBe(0);
    $ops->confirm($actor->id, $intent['id'], $intent['token']);
    Queue::assertPushed(ContinueFloatingIpAssignmentJob::class, fn ($job): bool => $job->operationId === $intent['id']);
    config()->set('fip02_fixture.result', 'running');
    expect($ops->advanceAssignment($actor->id, $intent['id']))->toBeFalse()
        ->and($ops->status($actor->id, $intent['id'])['status'])->toBe('accepted');
    config()->set('fip02_fixture.result', 'success');
    expect($ops->advanceAssignment($actor->id, $intent['id']))->toBeTrue()
        ->and($ops->advanceAssignment($actor->id, $intent['id']))->toBeTrue()
        ->and($ops->status($actor->id, $intent['id'])['status'])->toBe('completed')
        ->and($ops->guestEvidence($actor->id, 81, 90, '8.8.8.8')['result']['reachability'])->toBe('verified')
        ->and($ops->retirementSource($actor->id, 81)['serverId'])->toBe(90)
        ->and(fip02Mutations())->toBe(1)
        ->and(DB::table('network_ips')->count())->toBe(0)
        ->and(fn () => $ops->confirm($actor->id, $intent['id'], $intent['token']))->toThrow(RuntimeException::class);
});

it('does not repeat ambiguous guest writes and resolves a verified assignment by inspection alone', function (): void {
    Queue::fake();
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    fip02Fake();
    $actor = fip02Root();
    $guest = fip03GuestMock();
    $host = ['fingerprint' => 'SHA256:fixture', 'knownHost' => '9.9.9.9 ssh-ed25519 fixture'];
    $guest->shouldReceive('host')->twice()->andReturn($host);
    $guest->shouldReceive('run')->once()->with('9.9.9.9', '8.8.8.8', 81, $host['knownHost'], $host['fingerprint'], 'configure')
        ->andThrow(new RuntimeException('SSH preflight failed.'));
    $guest->shouldReceive('run')->once()->with('9.9.9.9', '8.8.8.8', 81, $host['knownHost'], $host['fingerprint'], 'inspect')
        ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $ops->prepareAssignment($actor->id, 81, 90);
    $ops->confirm($actor->id, $intent['id'], $intent['token']);
    expect($ops->advanceAssignment($actor->id, $intent['id']))->toBeTrue()
        ->and($ops->status($actor->id, $intent['id'])['status'])->toBe('uncertain')
        ->and($ops->status($actor->id, $intent['id'])['snapshot']['cloudVerified'])->toBeTrue()
        ->and($ops->advanceAssignment($actor->id, $intent['id']))->toBeTrue();
    $ops->reconcile($actor->id, $intent['id']);
    expect($ops->status($actor->id, $intent['id'])['status'])->toBe('completed')
        ->and(fip02Mutations())->toBe(1);
});

it('rejects changed SSH identity before Cloud assignment and never sends an unapproved write', function (): void {
    Queue::fake();
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    fip02Fake();
    $actor = fip02Root();
    $guest = fip03GuestMock();
    $guest->shouldReceive('host')->twice()->andReturn(
        ['fingerprint' => 'SHA256:original', 'knownHost' => '9.9.9.9 ssh-ed25519 original'],
        ['fingerprint' => 'SHA256:changed', 'knownHost' => '9.9.9.9 ssh-ed25519 changed'],
    );
    $guest->shouldNotReceive('run');
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $ops->prepareAssignment($actor->id, 81, 90);
    expect(fn () => $ops->confirm($actor->id, $intent['id'], $intent['token']))->toThrow(RuntimeException::class)
        ->and($ops->status($actor->id, $intent['id'])['status'])->toBe('expired')
        ->and(fip02Mutations())->toBe(0);
    Queue::assertNothingPushed();
});

it('preserves successful Cloud assignment on a disabled guest continuation and permits independent recovery', function (): void {
    Queue::fake();
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    fip02Fake();
    $actor = fip02Root();
    $guest = fip03GuestMock();
    $guest->shouldReceive('host')->twice()->andReturn(['fingerprint' => 'SHA256:fixture', 'knownHost' => '9.9.9.9 ssh-ed25519 fixture']);
    $guest->shouldNotReceive('run');
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $ops->prepareAssignment($actor->id, 81, 90);
    $ops->confirm($actor->id, $intent['id'], $intent['token']);
    config()->set('services.arianet_cloud.floating_guest_enabled', false);
    expect($ops->advanceAssignment($actor->id, $intent['id']))->toBeTrue()
        ->and($ops->status($actor->id, $intent['id'])['status'])->toBe('failed')
        ->and($ops->status($actor->id, $intent['id'])['snapshot']['cloudVerified'])->toBeTrue()
        ->and(DB::table('arianet_cloud_floating_operations')->where('id', $intent['id'])->value('active_key'))->toBeNull()
        ->and(fip02Mutations())->toBe(1);
});

it('releases only a verified failed smart purchase without a remaining Cloud resource and never retries the paid POST', function (string $scenario): void {
    fip02Fake();
    $actor = fip02Root();
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('telegram_notifications.operational_alerts_enabled', false);
    Log::spy();
    $parent = (int) DB::table('arianet_cloud_floating_operations')->insertGetId([
        'actor_user_id' => $actor->id, 'active_key' => 'rotation:90',
        'operation' => 'rotation', 'token_hash' => hash('sha256', 'stock-failure-parent'),
        'snapshot' => json_encode(['serverId' => 90], JSON_THROW_ON_ERROR),
        'status' => 'queued', 'expires_at' => now()->addMinutes(10),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $child = $ops->preparePurchase($actor->id, 'ovh', rotationId: $parent);
    DB::table('arianet_cloud_floating_operations')->where('id', $parent)->update([
        'status' => 'purchasing',
        'snapshot' => json_encode(['serverId' => 90, 'childId' => $child['id'], 'receipts' => ['purchasing' => $child['id']]], JSON_THROW_ON_ERROR),
    ]);
    $ops->confirm($actor->id, $child['id'], $child['token']);
    config()->set('fip02_fixture.result', 'error');
    config()->set('fip02_fixture.error', [
        'code' => 'resource_unavailable',
        'message' => 'Do not store raw provider text: secret-payload',
    ]);
    config()->set('fip02_fixture.failed_resource', match ($scenario) {
        'missing', 'running' => 'missing',
        'unknown' => 'unknown',
        'generic_404' => 'generic_404',
        default => 'present',
    });
    config()->set('fip02_fixture.active_action', $scenario === 'running');
    $rotation = app(ManageSmartFloatingIpRotation::class);
    expect($rotation->advance($actor->id, $parent))->toBeTrue();
    $receipt = $ops->status($actor->id, $child['id']);
    $state = $rotation->status($actor->id, $parent);
    expect($receipt['status'])->toBe('failed')
        ->and($receipt['failureCode'])->toBe('resource_unavailable')
        ->and($state['snapshot']['lastFailure']['reason_code'])->toBe('provider_resource_unavailable')
        ->and($state['snapshot']['lastFailure']['diagnostic'])->toContain('resource_unavailable')
        ->and(json_encode([$receipt, $state], JSON_THROW_ON_ERROR))->not->toContain('secret-payload')
        ->and($state['status'])->toBe($scenario === 'missing' ? 'failed' : 'review')
        ->and(DB::table('arianet_cloud_floating_operations')->where('id', $parent)->value('active_key'))
        ->toBe($scenario === 'missing' ? null : 'rotation:90')
        ->and(fip02Mutations())->toBe(1);
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'denagate.operation.cloud_operation'
        && ($context['reason_code'] ?? null) === 'provider_resource_unavailable'
        && str_contains($context['diagnostic'] ?? '', 'resource_unavailable')
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'secret-payload'))->once();

    if ($scenario !== 'missing') {
        // Simulate an old journal whose original error was not classified.
        $snapshot = $receipt['snapshot'];
        unset($snapshot['lastFailure']);
        DB::table('arianet_cloud_floating_operations')->where('id', $child['id'])->update([
            'failure_code' => null, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);
        config()->set('fip02_fixture.failed_resource', 'missing');
        config()->set('fip02_fixture.active_action', false);
        $rotation->inspect($actor->id, $parent);
        expect($rotation->status($actor->id, $parent)['status'])->toBe('failed')
            ->and($ops->status($actor->id, $child['id'])['failureCode'])->toBe('resource_unavailable');
    }
    expect($rotation->advance($actor->id, $parent))->toBeTrue()
        ->and(DB::table('arianet_cloud_floating_operations')->whereNotNull('active_key')->count())->toBe(0)
        ->and(fip02Mutations())->toBe(1);
})->with(['missing', 'present', 'unknown', 'generic_404', 'running']);

it('never saves unknown upstream action codes or messages in a failed purchase receipt', function (): void {
    fip02Fake();
    $actor = fip02Root();
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $ops->preparePurchase($actor->id, 'ovh');
    $ops->confirm($actor->id, $intent['id'], $intent['token']);
    config()->set('fip02_fixture.result', 'error');
    config()->set('fip02_fixture.error', ['code' => 'private-token', 'message' => 'secret body']);
    $ops->reconcile($actor->id, $intent['id']);
    $row = $ops->status($actor->id, $intent['id']);
    expect($row['status'])->toBe('failed')
        ->and($row['failureCode'])->toBeNull()
        ->and($row['snapshot']['lastFailure']['diagnostic'])->toBe('Cloud action reported failure.')
        ->and(json_encode($row, JSON_THROW_ON_ERROR))->not->toContain('private-token', 'secret body')
        ->and(fip02Mutations())->toBe(1);
});
