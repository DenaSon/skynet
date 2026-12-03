<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Support\NetworkIpWarning;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use App\Modules\Provisioning\Application\ReadNetworkIpRegistry;
use App\Modules\Provisioning\Application\RegisterManualNetworkIps;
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

it('adds explicit manual membership for new and previously hidden addresses without inventing allocation dates', function (): void {
    $root = ip03Root();
    $registry = app(NetworkIpRegistry::class);
    $read = app(ReadNetworkIpRegistry::class);
    $manual = app(RegisterManualNetworkIps::class);
    $registry->register('192.0.2.1');
    $registry->assign('192.0.2.2', 'server_primary', 'cloud-a');
    $this->travelTo(now()->startOfSecond());
    $result = $manual->handle($root->id, 'impaired', "192.0.2.1\n::ffff:c000:201\n192.0.2.2\n2001:db8::1");
    expect($result)->toBe(['added' => 3, 'duplicates' => 1])
        ->and($read->page($root->id)['total'])->toBe(3)
        ->and($read->page($root->id)['assigned'])->toBe(0);
    $detail = $read->search($root->id, '192.0.2.1');
    expect($detail['ip']['manualAddedAt'])->toBe(now()->format('Y-m-d H:i:s'))
        ->and($detail['ip']['manualHealth'])->toBe(NetworkIpRegistry::HEALTH_LIKELY)
        ->and($detail['ip']['health'])->toBe(NetworkIpRegistry::HEALTH_UNKNOWN)
        ->and($detail['ip']['checkedAt'])->toBeNull()
        ->and($detail['items'])->toBe([])
        ->and(DB::table('network_ip_assignments')->count())->toBe(1);
    expect(NetworkIpWarning::forAddress('192.0.2.1'))->toContain('دفعات تخصیص: 0', 'ثبت دستی:', 'دارای اختلال')
        ->not->toContain('آخرین تخصیص:');
    Http::assertNothingSent();
});

it('does not overwrite manual metadata, existing node history, or actual regional evidence on duplicate input', function (): void {
    $root = ip03Root();
    $registry = app(NetworkIpRegistry::class);
    $manual = app(RegisterManualNetworkIps::class);
    $this->travelTo(now()->startOfSecond());
    $manual->handle($root->id, 'healthy', '192.0.2.1');
    $registry->assign('192.0.2.1', 'node_management', 'node-a');
    $registry->assign('192.0.2.2', 'node_management', 'node-b');
    $registry->recordRegionalObservation('192.0.2.1', 'likely', now());
    $before = DB::table('network_ips')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
    $this->travel(2)->minutes();
    expect($manual->handle($root->id, 'impaired', "192.0.2.1\n192.0.2.2"))->toBe(['added' => 0, 'duplicates' => 2])
        ->and(DB::table('network_ips')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all())->toBe($before);
    expect(NetworkIpWarning::forAddress('192.0.2.1'))->toContain('دفعات تخصیص: 1', 'وضعیت اعلامی مدیر: سالم', 'اختلال گسترده در آزمون');
    expect(DB::table('network_ip_assignments')->count())->toBe(2);
});

it('validates every manual address before writing, bounds batches, and rejects unauthorized actors', function (): void {
    $root = ip03Root();
    $member = User::factory()->create();
    $manual = app(RegisterManualNetworkIps::class);
    expect(fn () => $manual->handle($member->id, 'healthy', '192.0.2.1'))->toThrow(AuthorizationException::class)
        ->and(fn () => $manual->handle($root->id, 'healthy', "192.0.2.1\ninvalid"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $manual->handle($root->id, 'bad', '192.0.2.1'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $manual->handle($root->id, 'unknown', str_repeat("192.0.2.1\n", 51)))->toThrow(InvalidArgumentException::class)
        ->and(DB::table('network_ips')->count())->toBe(0);
    Http::assertNothingSent();
});

it('preserves manual registration during a rollback attempt and ignores a probe without Node history', function (): void {
    $root = ip03Root();
    app(RegisterManualNetworkIps::class)->handle($root->id, 'impaired', '192.0.2.1');
    $registry = app(NetworkIpRegistry::class);
    $registry->recordRegionalObservation('192.0.2.1', 'clear', now());
    $detail = app(ReadNetworkIpRegistry::class)->search($root->id, '192.0.2.1');
    expect($detail['ip']['checkedAt'])->toBeNull()
        ->and($detail['ip']['health'])->toBe(NetworkIpRegistry::HEALTH_UNKNOWN)
        ->and($detail['ip']['manualHealth'])->toBe(NetworkIpRegistry::HEALTH_LIKELY);
    $migration = require database_path('migrations/2026_12_04_000001_add_manual_registration_to_network_ips.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Manual network IP history exists');
});

it('previews manual batches with the same canonical membership rules without any writes', function (): void {
    $root = ip03Root();
    $registry = app(NetworkIpRegistry::class);
    $manual = app(RegisterManualNetworkIps::class);
    $registry->assign('192.0.2.1', 'node_management', 'node-a');
    $registry->register('192.0.2.2');
    $input = "192.0.2.1\n::ffff:c000:201\n192.0.2.2\n2001:db8::1\n2001:0db8::1";
    $before = DB::table('network_ips')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
    expect($manual->preview($root->id, $input))->toBe(['new' => 2, 'duplicates' => 3])
        ->and(DB::table('network_ips')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all())->toBe($before)
        ->and(fn () => $manual->preview($root->id, "192.0.2.1\ninvalid"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $manual->preview(User::factory()->create()->id, $input))->toThrow(AuthorizationException::class);
    expect($manual->handle($root->id, 'healthy', $input))->toBe(['added' => 2, 'duplicates' => 3]);
    Http::assertNothingSent();
});
