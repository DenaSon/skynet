<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use App\Modules\Provisioning\Application\ReadNetworkIpRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['996801', '996899']);
    Http::preventStrayRequests();
});

function ip03Root(): User
{
    $root = User::factory()->create();
    $root->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $root->id, 'telegram_user_id' => 996801]);

    return $root;
}

it('reads canonical IPs with bounded keyset pages and counts distinct assigned addresses', function (): void {
    $root = ip03Root();
    $registry = app(NetworkIpRegistry::class);
    $read = app(ReadNetworkIpRegistry::class);

    for ($i = 1; $i <= 18; $i++) {
        $registry->release($registry->assign('192.0.2.'.$i, 'node_management', 'old-'.$i));
    }
    $registry->assign('192.0.2.18', 'node_management', 'a');
    $registry->assign('192.0.2.18', 'server_primary', 'b');

    $first = $read->page($root->id);
    expect($first['total'])->toBe(18)
        ->and($first['assigned'])->toBe(1)
        ->and($first['items'])->toHaveCount(8)
        ->and($first['items'][0]['address'])->toBe('192.0.2.18')
        ->and($first['items'][0]['active'])->toBeTrue();

    $registry->release($registry->assign('192.0.2.19', 'node_management', 'old-19'));
    $second = $read->page($root->id, $first['next']);
    $third = $read->page($root->id, $second['next']);
    expect($second['items'])->toHaveCount(8)
        ->and($second['total'])->toBeNull()
        ->and($third['items'])->toHaveCount(2)
        ->and($third['next'])->toBeNull()
        ->and(array_unique(array_merge(array_column($first['items'], 'id'), array_column($second['items'], 'id'), array_column($third['items'], 'id'))))->toHaveCount(18);

    expect($read->search($root->id, '::ffff:c000:212')['ip']['address'])->toBe('192.0.2.18')
        ->and($read->search($root->id, '192.0.2.99'))->toBeNull();
    Http::assertNothingSent();
});

it('keeps bounded assignment history scoped to the requested address', function (): void {
    $root = ip03Root();
    $registry = app(NetworkIpRegistry::class);
    $read = app(ReadNetworkIpRegistry::class);
    for ($i = 0; $i < 9; $i++) {
        $registry->release($registry->assign('2001:db8::1', 'node_management', 'a'));
    }
    $registry->assign('2001:db8::2', 'node_management', 'b');
    $first = $read->search($root->id, '2001:0db8:0:0:0:0:0:1');
    expect($first['ip']['active'])->toBeFalse()
        ->and($first['items'])->toHaveCount(8)
        ->and($first['items'][0]['releasedAt'])->not->toBeNull();

    $next = $read->detail($root->id, $first['ip']['id'], $first['next']);
    expect($next['items'])->toHaveCount(1)
        ->and($next['items'][0]['resource'])->toBe('a')
        ->and($next['next'])->toBeNull();
});

it('does not allow non-root or revoked root to read inventory or assignment history', function (): void {
    $root = ip03Root();
    $registry = app(NetworkIpRegistry::class);
    $read = app(ReadNetworkIpRegistry::class);
    $registry->assign('192.0.2.1', 'node_management', 'node-a');
    $id = $registry->findId('192.0.2.1');
    $member = User::factory()->create();

    expect(fn () => $read->page($member->id))->toThrow(AuthorizationException::class)
        ->and(fn () => $read->search($member->id, '192.0.2.1'))->toThrow(AuthorizationException::class);
    expect($read->detail($root->id, $id))->not->toBeNull();
    $root->syncRoles(['member']);
    expect(fn () => $read->detail($root->id, $id))->toThrow(AuthorizationException::class);
});

it('keeps only the latest per-address round and never creates an allocation from health evidence', function (): void {
    $registry = app(NetworkIpRegistry::class);
    $time = now()->startOfSecond();
    $registry->recordRegionalObservation('192.0.2.1', 'likely', $time);
    expect($registry->findId('192.0.2.1'))->toBeNull();
    $registry->assign('192.0.2.1', 'node_management', 'node-a');
    $registry->recordRegionalObservation('192.0.2.1', 'likely', $time);
    $registry->recordRegionalObservation('192.0.2.1', 'clear', $time->copy()->subMinute());

    $id = $registry->findId('192.0.2.1');
    expect((int) DB::table('network_ips')->find($id)->health_status)->toBe(NetworkIpRegistry::HEALTH_LIKELY);
    $registry->recordRegionalObservation('192.0.2.1', 'unknown', $time->copy()->addMinute());
    expect((int) DB::table('network_ips')->find($id)->health_status)->toBe(NetworkIpRegistry::HEALTH_UNKNOWN)
        ->and(DB::table('network_ips')->find($id)->last_checked_at)->toBe($time->copy()->addMinute()->format('Y-m-d H:i:s'))
        ->and(DB::table('network_ip_assignments')->count())->toBe(1);
});

it('excludes legacy cloud-only and observation-only rows without deleting historical data', function (): void {
    $root = ip03Root();
    $registry = app(NetworkIpRegistry::class);
    $read = app(ReadNetworkIpRegistry::class);
    $registry->register('192.0.2.1');
    $registry->assign('192.0.2.2', 'server_primary', 'cloud-a');
    $registry->release($registry->assign('192.0.2.3', 'node_management', 'node-a'));

    expect($read->page($root->id)['total'])->toBe(1)
        ->and($read->page($root->id)['assigned'])->toBe(0)
        ->and($read->search($root->id, '192.0.2.1'))->toBeNull()
        ->and($read->search($root->id, '192.0.2.2'))->toBeNull()
        ->and($read->search($root->id, '192.0.2.3'))->not->toBeNull()
        ->and(DB::table('network_ips')->count())->toBe(3);
});
