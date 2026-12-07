<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Support\NetworkIpWarning;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

it('stores canonical binary IPs and finds them by exact identity without altering health', function (): void {
    $registry = app(NetworkIpRegistry::class);
    $this->travelTo(now()->startOfSecond());
    expect($registry->findId('192.0.2.1'))->toBeNull();

    $id = $registry->register('192.0.2.1');
    $first = DB::table('network_ips')->find($id);
    expect($first->address)->toBe(inet_pton('192.0.2.1'))
        ->and((int) $first->health_status)->toBe(NetworkIpRegistry::HEALTH_UNKNOWN)
        ->and($first->last_checked_at)->toBeNull();

    DB::table('network_ips')->where('id', $id)->update([
        'health_status' => 2,
        'last_checked_at' => now(),
    ]);
    $this->travel(2)->minutes();

    expect($registry->register('::ffff:c000:201'))->toBe($id)
        ->and($registry->findId(' 192.0.2.1 '))->toBe($id)
        ->and($registry->findId('192.0.2.2'))->toBeNull()
        ->and(DB::table('network_ips')->count())->toBe(1);

    $latest = DB::table('network_ips')->find($id);
    expect($latest->first_seen_at)->toBe($first->first_seen_at)
        ->and($latest->last_seen_at)->toBe(now()->format('Y-m-d H:i:s'))
        ->and((int) $latest->health_status)->toBe(2)
        ->and($latest->last_checked_at)->toBe($first->first_seen_at);
});

it('normalizes equivalent IPv6 forms and preserves distinct binary addresses including zero bytes', function (): void {
    $registry = app(NetworkIpRegistry::class);

    $id = $registry->register('2001:0DB8:0000:0000:0000:0000:0000:0001');
    expect($registry->register('2001:db8::1'))->toBe($id)
        ->and($registry->findId('2001:db8::1'))->toBe($id)
        ->and($registry->register('2001:db8::2'))->not->toBe($id)
        ->and($registry->register('0.0.0.1'))->not->toBe($registry->register('::1'))
        ->and(DB::table('network_ips')->count())->toBe(4)
        ->and(DB::table('network_ips')->find($id)->address)->toBe(inet_pton('2001:db8::1'));
});

it('allows sharing and reuse while deduplicating only an identical active assignment', function (): void {
    $registry = app(NetworkIpRegistry::class);
    $address = '198.51.100.10';

    $first = $registry->assign($address, 'node', 'Node-A');
    $this->travel(2)->minutes();

    expect($registry->assign($address, 'node', 'Node-A'))->toBe($first)
        ->and($registry->assign($address, 'node', 'node-a'))->not->toBe($first)
        ->and($registry->assign($address, 'host', 'Node-A'))->not->toBe($first)
        ->and(DB::table('network_ips')->count())->toBe(1)
        ->and(DB::table('network_ip_assignments')->count())->toBe(3);

    $assignedAt = DB::table('network_ip_assignments')->find($first)->assigned_at;
    expect($assignedAt)->not->toBe(now()->format('Y-m-d H:i:s'))
        ->and($registry->release($first))->toBeTrue()
        ->and($registry->release($first))->toBeFalse();

    $next = $registry->assign($address, 'node', 'Node-A');
    expect($next)->not->toBe($first)
        ->and($registry->release($first))->toBeFalse()
        ->and(DB::table('network_ip_assignments')->find($next)->released_at)->toBeNull()
        ->and(DB::table('network_ip_assignments')->find($first)->released_at)->not->toBeNull()
        ->and($registry->release($next))->toBeTrue()
        ->and($registry->assign($address, 'node', 'Node-A'))->not->toBe($next)
        ->and(DB::table('network_ip_assignments')->whereNull('active')->count())->toBe(2)
        ->and(DB::table('network_ips')->count())->toBe(1);
});

it('rejects invalid addresses and resource identifiers without writing rows', function (): void {
    $registry = app(NetworkIpRegistry::class);

    foreach (['example.test', '192.0.2.1:443', '192.0.2.0/24', '256.0.0.1', "192.0.2.1\0", 'fe80::1%eth0', ''] as $address) {
        expect(fn () => $registry->register($address))->toThrow(InvalidArgumentException::class);
        expect(fn () => $registry->findId($address))->toThrow(InvalidArgumentException::class);
    }

    foreach ([['', 'a'], ['Node', 'a'], ['node', ''], ['node', str_repeat('a', 129)], ['node', "a\0b"]] as [$type, $id]) {
        expect(fn () => $registry->assign('192.0.2.1', $type, $id))->toThrow(InvalidArgumentException::class);
    }

    expect(fn () => $registry->release(0))->toThrow(InvalidArgumentException::class);
    expect(DB::table('network_ips')->count())->toBe(0)
        ->and(DB::table('network_ip_assignments')->count())->toBe(0);
});

it('protects stored IP history from destructive migration rollback', function (): void {
    $migration = require database_path('migrations/2026_12_03_000001_create_network_ip_registry.php');

    app(NetworkIpRegistry::class)->assign('192.0.2.1', 'node', '1');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Network IP history exists');
    expect(DB::table('network_ips')->count())->toBe(1)
        ->and(DB::table('network_ip_assignments')->count())->toBe(1);
});

it('captures a single primary address and preserves previous observations without affecting other resources', function (): void {
    $registry = app(NetworkIpRegistry::class);
    $registry->capturePrimary('node_management', 'node-a', '192.0.2.1');
    $registry->capturePrimary('node_management', 'node-b', '192.0.2.1');
    $first = DB::table('network_ip_assignments')->where('resource_type', 'node_management')->orderBy('id')->first();
    $this->travel(2)->minutes();

    $registry->capturePrimary('node_management', 'node-a', '192.0.2.2', '192.0.2.1');
    $registry->capturePrimary('node_management', 'node-a', '192.0.2.2', '192.0.2.1');

    expect(DB::table('network_ip_assignments')->count())->toBe(3)
        ->and(DB::table('network_ip_assignments')->find($first->id)->released_at)->not->toBeNull()
        ->and(DB::table('network_ip_assignments')->where('active', 1)->count())->toBe(2);

    $registry->capturePrimary('node_management', 'node-a', '192.0.2.1', '192.0.2.2');
    expect(DB::table('network_ip_assignments')->count())->toBe(4)
        ->and(DB::table('network_ip_assignments')->where('active', 1)->count())->toBe(2);

    $registry->capturePrimary('node_management', 'node-a', 'node.example.test');
    expect(DB::table('network_ip_assignments')->where('active', 1)->count())->toBe(1)
        ->and(DB::table('network_ips')->count())->toBe(2);

    $registry->capturePrimary('node_management', 'node-c', '192.0.2.3', '192.0.2.4');
    expect($registry->findId('192.0.2.4'))->not->toBeNull()
        ->and(DB::table('network_ip_assignments')->where('network_ip_id', $registry->findId('192.0.2.4'))->count())->toBe(0);
});

it('provides an advisory exact lookup without creating rows or reserving an address', function (): void {
    $registry = app(NetworkIpRegistry::class);
    $this->travelTo(now()->startOfSecond());
    expect(NetworkIpWarning::forAddress('192.0.2.1'))->toBe('')
        ->and(NetworkIpWarning::forAddress('node.example.test'))->toBe('');
    $registry->register('192.0.2.1');
    expect(NetworkIpWarning::forAddress('::ffff:c000:201'))->toBe('')
        ->and(DB::table('network_ips')->count())->toBe(1)
        ->and(DB::table('network_ip_assignments')->count())->toBe(0);
    $registry->capturePrimary('node_management', 'node-a', '192.0.2.1');
    expect(DB::table('network_ip_assignments')->where('active', 1)->count())->toBe(1);
    expect(NetworkIpWarning::forAddress('::ffff:c000:201'))->toContain('قبلاً در بانک آی‌پی ثبت شده است', now()->format('Y-m-d H:i:s'), 'دفعات تخصیص: 1');
});

it('logs a failed capture without propagating it into the existing operation', function (): void {
    Log::spy();
    app(NetworkIpRegistry::class)->capturePrimary('node_management', '', '192.0.2.1');

    Log::shouldHaveReceived('warning')->once()->with('network_ip_registry.capture_failed', [
        'exception_type' => InvalidArgumentException::class,
    ]);
    expect(DB::table('network_ips')->count())->toBe(0);
});

it('warns only about real Node history and includes previous allocation and release times', function (): void {
    $registry = app(NetworkIpRegistry::class);
    $this->travelTo(now()->startOfSecond());
    $address = '192.0.2.24';
    $registry->assign($address, 'server_primary', 'cloud-a');
    expect(NetworkIpWarning::forAddress($address))->toBe('');

    $assignment = $registry->assign($address, 'node_management', 'node-a');
    $assignedAt = now()->format('Y-m-d H:i:s');
    $this->travel(2)->minutes();
    $registry->release($assignment);
    $releasedAt = now()->format('Y-m-d H:i:s');
    $registry->recordRegionalObservation($address, 'likely', now());

    expect(NetworkIpWarning::forAddress($address))->toContain(
        'دفعات تخصیص: 1', 'آخرین نود: node-a', $assignedAt, $releasedAt, 'اختلال گسترده در آزمون',
    )->not->toContain('cloud-a');
    expect(DB::table('network_ip_assignments')->count())->toBe(2);
});
