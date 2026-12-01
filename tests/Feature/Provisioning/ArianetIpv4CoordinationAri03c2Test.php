<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ChangeAdminArianetIpv4;
use App\Modules\Provisioning\Application\CoordinateAdminArianetIpv4;
use App\Modules\Provisioning\Jobs\ContinueArianetIpv4ChangeJob;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;

uses(RefreshDatabase::class);

const ARI8_SERVER = 101305418924;
const ARI8_NODE = '550e8400-e29b-41d4-a716-446655440181';
const ARI8_PEER = '550e8400-e29b-41d4-a716-446655440182';
const ARI8_PROFILE = '550e8400-e29b-41d4-a716-446655440183';
const ARI8_INBOUND = '550e8400-e29b-41d4-a716-446655440184';
const ARI8_DOMAIN_HOST = '550e8400-e29b-41d4-a716-446655440185';
const ARI8_DIRECT_HOST = '550e8400-e29b-41d4-a716-446655440186';
const ARI8_PEER_HOST = '550e8400-e29b-41d4-a716-446655440187';
const ARI8_ZONE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ARI8_RECORD = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const ARI8_OLD = '62.144.51.204';
const ARI8_NEW = '62.144.51.206';

beforeEach(function (): void {
    config()->set('super_admin.telegram_ids', ['998801', '998802']);
    config()->set('services.arianet_cloud.read_token', 'ari8-cloud');
    config()->set('services.arianet_cloud.writes_enabled', false);
    config()->set('services.remnawave.url', 'https://rw.ari8.test');
    config()->set('services.remnawave.token', 'ari8-rw');
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('services.cloudflare.token', 'ari8-cf');
    config()->set('services.cloudflare.allowed_zones', 'coreflare.ir');
    config()->set('services.cloudflare.dns_writes_enabled', true);
    Http::preventStrayRequests();
});

/** @return array{user:User,serverId:int} */
function ari8Ready(bool $super = true): array
{
    $user = User::factory()->create();
    if ($super) {
        $user->syncRoles(['super-admin']);
    }
    TelegramAccount::query()->create(['user_id' => $user->id, 'telegram_user_id' => 998801]);
    DB::table('arianet_cloud_node_links')->insert([
        'cloud_server_id' => ARI8_SERVER, 'node_uuid' => ARI8_NODE,
        'created_by' => $user->id, 'updated_by' => $user->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('arianet_cloud_ipv4_changes')->insert([
        'cloud_server_id' => ARI8_SERVER,
        'active_server_id' => ARI8_SERVER,
        'actor_user_id' => $user->id,
        'token_hash' => hash('sha256', 'ari8'),
        'old_ipv4' => ARI8_OLD, 'new_ipv4' => ARI8_NEW,
        'fee_rials' => 2500000, 'free_left' => 0,
        'snapshot_hash' => hash('sha256', 'ari8-snapshot'),
        'status' => 'awaiting_coordination', 'action_id' => 88,
        'expires_at' => now()->addMinutes(10),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return ['user' => $user, 'serverId' => ARI8_SERVER];
}

/** @return object{node:array<string,mixed>,hosts:list<array<string,mixed>>,record:array<string,mixed>,mutations:list<string>,failDns:bool} */
function ari8Provider(bool $shared = false, bool $legacy = false, bool $peerCollision = false): object
{
    $node = [
        'uuid' => ARI8_NODE, 'name' => 'GermanyOVH',
        'address' => 'fr.coreflare.ir', 'port' => 2222,
        'isConnected' => true, 'isDisabled' => false,
        'configProfile' => [
            'activeConfigProfileUuid' => ARI8_PROFILE,
            'activeInbounds' => [['uuid' => ARI8_INBOUND]],
        ],
    ];
    $hosts = [
        [
            'uuid' => ARI8_DOMAIN_HOST, 'remark' => 'Germany REALITY',
            'address' => 'fr.coreflare.ir', 'port' => 443, 'isDisabled' => false,
            'nodes' => $shared ? [ARI8_NODE, ARI8_PEER] : [ARI8_NODE],
            'inbound' => [
                'configProfileUuid' => ARI8_PROFILE, 'configProfileInboundUuid' => ARI8_INBOUND,
            ],
        ],
        [
            'uuid' => ARI8_DIRECT_HOST, 'remark' => 'Germany other Host',
            'address' => 'fr.coreflare.ir', 'port' => 8443, 'isDisabled' => false,
            'nodes' => $legacy ? [] : [ARI8_NODE],
            'inbound' => [
                'configProfileUuid' => ARI8_PROFILE, 'configProfileInboundUuid' => ARI8_INBOUND,
            ],
        ],
        [
            'uuid' => ARI8_PEER_HOST, 'remark' => 'Netherlands',
            'address' => 'nl01.coreflare.ir', 'port' => 1234, 'isDisabled' => false,
            'nodes' => [ARI8_PEER],
            'inbound' => [
                'configProfileUuid' => ARI8_PROFILE, 'configProfileInboundUuid' => ARI8_INBOUND,
            ],
        ],
    ];
    $record = [
        'id' => ARI8_RECORD, 'name' => 'fr.coreflare.ir',
        'type' => 'A', 'content' => ARI8_OLD, 'proxied' => false,
        'proxiable' => true, 'modified_on' => '2026-11-23T15:00:00Z',
    ];
    $shared = (object) [
        'node' => $node, 'hosts' => $hosts, 'record' => $record, 'mutations' => [],
        'failDns' => false, 'failNode' => false, 'nodeWriteApplied' => false,
        'extraDnsRecords' => [], 'peerCollision' => $peerCollision,
        'peerAddress' => 'nl01.coreflare.ir',
        'cloudIp' => ARI8_NEW, 'cloudActionStatus' => 'running', 'cloudPosts' => 0,
    ];

    Http::fake(static function (Request $req) use ($shared) {
        $url = $req->url();
        $method = $req->method();
        $rw = 'https://rw.ari8.test/api/';
        $cf = 'https://api.cloudflare.com/client/v4';

        if ($method === 'GET' && $url === 'https://api.ariaservice.net/cloud/v1/servers/'.ARI8_SERVER) {
            return Http::response(['data' => [
                'id' => ARI8_SERVER, 'name' => 'Staging Germany', 'status' => 'running',
                'datacenter' => 'ovh', 'ipv4' => $shared->cloudIp,
                'ip_change' => [
                    'allowed' => true, 'pending' => false, 'free_left' => 0,
                    'used' => 1, 'currency' => 'IRR', 'fee' => 2500000,
                ],
            ]]);
        }
        if ($method === 'POST' && $url === 'https://api.ariaservice.net/cloud/v1/servers/'.ARI8_SERVER.'/actions/change_ipv4') {
            $shared->cloudPosts++;

            return Http::response(['action_id' => 88], 202);
        }
        if ($method === 'GET' && $url === 'https://api.ariaservice.net/cloud/v1/actions/88') {
            return Http::response(['data' => [
                'id' => 88, 'command' => 'change_ipv4', 'status' => $shared->cloudActionStatus,
                'resource' => ['type' => 'server', 'id' => ARI8_SERVER],
            ]]);
        }
        if ($method === 'GET' && $url === $rw.'nodes/'.ARI8_NODE) {
            return Http::response(['response' => $shared->node]);
        }
        if ($method === 'GET' && $url === $rw.'nodes') {
            return Http::response(['response' => [
                $shared->node,
                [
                    'uuid' => ARI8_PEER, 'name' => 'Netherlands',
                    'address' => $shared->peerCollision ? 'fr.coreflare.ir' : $shared->peerAddress,
                    'port' => 2222, 'isConnected' => true, 'isDisabled' => false,
                ],
            ]]);
        }
        if ($method === 'GET' && $url === $rw.'hosts') {
            return Http::response(['response' => $shared->hosts]);
        }
        if ($method === 'GET' && preg_match('~/hosts/([0-9a-f-]+)$~', $url, $match) === 1) {
            $host = collect($shared->hosts)->firstWhere('uuid', $match[1]);

            return is_array($host) ? Http::response(['response' => $host])
                : Http::response(['error' => 'not found'], 404);
        }

        if ($method === 'PATCH' && $url === $rw.'nodes') {
            $shared->mutations[] = 'node:'.ARI8_NODE;
            if (! $shared->failNode || $shared->nodeWriteApplied) {
                $shared->node['address'] = $req['address'];
            }

            return $shared->failNode
                ? Http::response(['error' => 'uncertain Node update'], 503)
                : Http::response(['response' => ['uuid' => ARI8_NODE]]);
        }
        if ($method === 'PATCH' && $url === $rw.'hosts') {
            $shared->mutations[] = 'host:'.$req['uuid'];
            foreach ($shared->hosts as $i => $host) {
                if ($host['uuid'] === $req['uuid']) {
                    $shared->hosts[$i]['address'] = $req['address'];
                }
            }

            return Http::response(['response' => ['uuid' => $req['uuid']]]);
        }
        if ($method === 'GET' && str_starts_with($url, $cf.'/zones?')) {
            return Http::response(['success' => true, 'result' => [
                ['id' => ARI8_ZONE, 'name' => 'coreflare.ir'],
            ]]);
        }
        if ($method === 'GET' && str_contains($url, '/dns_records?')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            if (isset($query['content_exact'])) {
                $records = [$shared->record, ...$shared->extraDnsRecords];

                return Http::response(['success' => true, 'result' => array_values(array_filter(
                    $records,
                    static fn (array $record): bool => $record['content'] === $query['content_exact'],
                ))]);
            }
            $record = match ($query['name'] ?? null) {
                'fr.coreflare.ir' => [$shared->record],
                'nl01.coreflare.ir' => [[...$shared->record, 'id' => str_repeat('c', 32), 'name' => 'nl01.coreflare.ir', 'content' => '130.94.2.7']],
                default => [],
            };

            return Http::response(['success' => true, 'result' => $record]);
        }
        if ($method === 'GET' && str_ends_with($url, '/dns_records/'.ARI8_RECORD)) {
            return Http::response(['success' => true, 'result' => $shared->record]);
        }
        if ($method === 'PATCH' && str_ends_with($url, '/dns_records/'.ARI8_RECORD)) {
            $shared->mutations[] = 'dns:fr.coreflare.ir';
            if ($shared->failDns) {
                return Http::response(['success' => false], 503);
            }
            $shared->record['content'] = $req['content'];
            $shared->record['proxied'] = $req['proxied'];

            return Http::response(['success' => true, 'result' => $shared->record]);
        }

        return Http::response(['error' => 'Unexpected provider request'], 404);
    });

    return $shared;
}

it('prepares one unique DNS record followed by the Node management IP step', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $plan = $service->prepare($root['user']->id, ARI8_SERVER);
    expect($plan['stage'])->toBe('ready')
        ->and($plan['steps'])->toHaveCount(2)
        ->and($plan['steps'][0])->toMatchArray(['kind' => 'dns', 'name' => 'fr.coreflare.ir'])
        ->and($plan['steps'][1])->toMatchArray(['kind' => 'node', 'name' => 'GermanyOVH'])
        ->and($plan['next'])->toBe(0)
        ->and($api->mutations)->toBe([])
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'))->not->toBeNull();
    expect(fn () => $service->prepare($root['user']->id, ARI8_SERVER))->toThrow(RuntimeException::class);
    Http::assertNotSent(static fn (Request $r): bool => $r->method() !== 'GET');
});
it('coordinates DNS then the Node management IP and requires real client acceptance', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);

    $service->prepare($root['user']->id, ARI8_SERVER);
    $service->continueDns($root['user']->id, ARI8_SERVER);
    $status = $service->status($root['user']->id, ARI8_SERVER);
    expect($status['stage'])->toBe('awaiting_client_test')
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->record['proxied'])->toBeFalse()
        ->and($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->hosts[1]['address'])->toBe('fr.coreflare.ir')
        ->and($api->hosts[2]['address'])->toBe('nl01.coreflare.ir')
        ->and($api->mutations)->toBe(['dns:fr.coreflare.ir', 'node:'.ARI8_NODE]);
    $service->continueDns($root['user']->id, ARI8_SERVER);
    expect($api->mutations)->toHaveCount(2);
    $service->acceptClientTest($root['user']->id, ARI8_SERVER);
    expect($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed')
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->toBeNull();
    Http::assertSent(static fn (Request $r): bool => $r->method() === 'PATCH'
        && $r->url() === 'https://rw.ari8.test/api/nodes'
        && $r->data() === ['uuid' => ARI8_NODE, 'address' => ARI8_NEW]);
    Http::assertNotSent(static fn (Request $r): bool => $r->method() === 'PATCH'
        && str_contains($r->url(), 'rw.ari8.test/api/hosts'));
});
it('supports a direct-IP Node without a saved Cloud link and keeps legacy domain Hosts', function (): void {
    $root = ari8Ready();
    DB::table('arianet_cloud_node_links')->where('cloud_server_id', ARI8_SERVER)->delete();
    $api = ari8Provider(legacy: true);
    $api->node['address'] = ARI8_OLD;
    $service = app(CoordinateAdminArianetIpv4::class);
    $plan = $service->prepare($root['user']->id, ARI8_SERVER);
    expect($plan['steps'])->toHaveCount(2);
    $service->continueDns($root['user']->id, ARI8_SERVER);
    $service->acceptClientTest($root['user']->id, ARI8_SERVER);
    expect($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->hosts[1]['address'])->toBe('fr.coreflare.ir')
        ->and($api->hosts[1]['nodes'])->toBe([])
        ->and($api->mutations)->toBe(['dns:fr.coreflare.ir', 'node:'.ARI8_NODE]);
});

it('auto-discovers and coordinates a unique Cloudflare Node without a saved Cloud link', function (): void {
    $root = ari8Ready();
    DB::table('arianet_cloud_node_links')->where('cloud_server_id', ARI8_SERVER)->delete();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);

    $plan = $service->prepare($root['user']->id, ARI8_SERVER);
    expect($plan['stage'])->toBe('ready')
        ->and($plan['steps'][1])->toMatchArray(['kind' => 'node', 'name' => 'GermanyOVH'])
        ->and($api->mutations)->toBe([]);

    $service->continueDns($root['user']->id, ARI8_SERVER);
    expect($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('awaiting_client_test')
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['dns:fr.coreflare.ir', 'node:'.ARI8_NODE]);

    $service->acceptClientTest($root['user']->id, ARI8_SERVER);
    expect($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed')
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->toBeNull();
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && $request->url() === 'https://rw.ari8.test/api/nodes'
        && $request->data() === ['uuid' => ARI8_NODE, 'address' => ARI8_NEW]);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), 'rw.ari8.test/api/hosts'));
});

it('auto-discovers a direct-IP Node without a saved Cloud link', function (): void {
    $root = ari8Ready();
    DB::table('arianet_cloud_node_links')->where('cloud_server_id', ARI8_SERVER)->delete();
    $api = ari8Provider();
    $api->node['address'] = ARI8_OLD;

    $plan = app(CoordinateAdminArianetIpv4::class)->prepare($root['user']->id, ARI8_SERVER);

    expect($plan['steps'])->toHaveCount(2)
        ->and($plan['steps'][1])->toMatchArray(['kind' => 'node', 'name' => 'GermanyOVH'])
        ->and($api->mutations)->toBe([]);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
});

it('continues a direct-IP Node change despite unrelated external Node and Host hostnames', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->node['address'] = ARI8_OLD;
    $api->peerAddress = 'peer.external.example';
    $api->hosts[] = [
        'uuid' => '550e8400-e29b-41d4-a716-446655440188',
        'remark' => 'Unrelated external Host',
        'address' => 'unrelated.external.example',
        'port' => 443,
        'isDisabled' => false,
        'nodes' => [],
        'inbound' => [
            'configProfileUuid' => ARI8_PROFILE,
            'configProfileInboundUuid' => ARI8_INBOUND,
        ],
    ];

    $service = app(CoordinateAdminArianetIpv4::class);
    $plan = $service->prepare($root['user']->id, ARI8_SERVER);

    expect($plan['stage'])->toBe('ready')
        ->and($plan['steps'])->toHaveCount(2)
        ->and($api->mutations)->toBe([]);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');

    $service->continueDns($root['user']->id, ARI8_SERVER);
    $service->acceptClientTest($root['user']->id, ARI8_SERVER);

    expect($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed')
        ->and($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['dns:fr.coreflare.ir', 'node:'.ARI8_NODE]);
});

it('rejects a peer using the selected direct-IP Node Host domain before coordination', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->node['address'] = ARI8_OLD;
    $api->peerAddress = 'fr.coreflare.ir';

    expect(fn () => app(CoordinateAdminArianetIpv4::class)->prepare($root['user']->id, ARI8_SERVER))
        ->toThrow(RuntimeException::class, 'ownership is not fully verified');
    expect($api->mutations)->toBe([])
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'))->toBeNull();
});

it('rejects a peer sharing a selected Host domain after coordination was prepared', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->node['address'] = ARI8_OLD;
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);
    $api->peerAddress = 'fr.coreflare.ir';

    expect(fn () => $service->continueDns($root['user']->id, ARI8_SERVER))
        ->toThrow(RuntimeException::class);
    expect($api->mutations)->toBe([]);
});

it('blocks unowned managed DNS references to the old or new IPv4 before creating a plan', function (): void {
    foreach ([ARI8_OLD, ARI8_NEW] as $referencedIp) {
        $root = ari8Ready();
        $api = ari8Provider();
        $api->extraDnsRecords[] = [
            'id' => str_repeat('d', 32), 'name' => 'unrelated.coreflare.ir',
            'type' => 'A', 'content' => $referencedIp, 'proxied' => false,
            'proxiable' => true, 'modified_on' => '2026-11-23T15:00:00Z',
        ];
        expect(fn () => app(CoordinateAdminArianetIpv4::class)->prepare($root['user']->id, ARI8_SERVER))
            ->toThrow(RuntimeException::class);
        expect($api->mutations)->toBe([])
            ->and(DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'))->toBeNull();

        DB::table('arianet_cloud_ipv4_changes')->delete();
        DB::table('arianet_cloud_node_links')->delete();
        TelegramAccount::query()->where('user_id', $root['user']->id)->delete();
    }
});

it('rejects a mismatched direct-IP Node or a direct-IP Host', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);

    $api->node['address'] = '9.9.9.9';
    expect(fn () => $service->prepare($root['user']->id, ARI8_SERVER))->toThrow(RuntimeException::class);
    $api->node['address'] = 'fr.coreflare.ir';
    $api->hosts[1]['address'] = ARI8_OLD;
    expect(fn () => $service->prepare($root['user']->id, ARI8_SERVER))->toThrow(RuntimeException::class);
    expect($api->mutations)->toBe([])
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'))->toBeNull();
});
it('ignores an unrelated unassigned Host despite its shared Profile and Inbound', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->hosts[2]['nodes'] = [];
    $service = app(CoordinateAdminArianetIpv4::class);

    $plan = $service->prepare($root['user']->id, ARI8_SERVER);
    expect($plan['steps'])->toHaveCount(2)
        ->and($plan['steps'][0]['kind'])->toBe('dns')
        ->and($api->mutations)->toBe([]);
});

it('rejects a historic direct-IP step without consuming a DNS write checkpoint', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);

    $saved = DB::table('arianet_cloud_ipv4_changes')->value('coordination_state');
    $state = json_decode((string) $saved, true, flags: JSON_THROW_ON_ERROR);
    $state['version'] = 1;
    $state['steps'] = [$state['steps'][0]];
    $state['steps'][0]['kind'] = 'host';
    DB::table('arianet_cloud_ipv4_changes')->update([
        'coordination_state' => json_encode($state, JSON_THROW_ON_ERROR),
    ]);

    expect(fn () => $service->executeNext($root['user']->id, ARI8_SERVER, 0))
        ->toThrow(RuntimeException::class, 'manual review');
    expect($service->status($root['user']->id, ARI8_SERVER)['steps'][0]['state'])->toBe('ready')
        ->and($api->mutations)->toBe([]);
});

it('preserves a domain-matched unassigned Host while moving DNS and the Node IP', function (): void {
    $root = ari8Ready();
    $api = ari8Provider(legacy: true);
    $service = app(CoordinateAdminArianetIpv4::class);

    $service->prepare($root['user']->id, ARI8_SERVER);
    $service->continueDns($root['user']->id, ARI8_SERVER);
    $status = $service->status($root['user']->id, ARI8_SERVER);
    expect($status['stage'])->toBe('awaiting_client_test')
        ->and($status['steps'])->toHaveCount(2)
        ->and($api->mutations)->toBe(['dns:fr.coreflare.ir', 'node:'.ARI8_NODE])
        ->and($api->hosts[1]['nodes'])->toBe([])
        ->and($api->hosts[1]['address'])->toBe('fr.coreflare.ir')
        ->and($api->node['address'])->toBe(ARI8_NEW);
    Http::assertNotSent(static fn (Request $req): bool => $req->method() === 'PATCH'
        && str_contains($req->url(), 'rw.ari8.test/api/hosts'));
});

it('marks provider timeout uncertain before any replay and only reconciles via GET', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->failDns = true;
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);

    expect(fn () => $service->executeNext($root['user']->id, ARI8_SERVER, 0))
        ->toThrow(RuntimeException::class, 'reconciliation');
    expect($service->status($root['user']->id, ARI8_SERVER)['steps'][0]['state'])->toBe('uncertain')
        ->and($api->mutations)->toBe(['dns:fr.coreflare.ir']);
    expect(fn () => $service->executeNext($root['user']->id, ARI8_SERVER, 0))->toThrow(RuntimeException::class);
    expect(fn () => $service->reconcile($root['user']->id, ARI8_SERVER))->toThrow(RuntimeException::class);
    expect($api->mutations)->toHaveCount(1);

    $api->record['content'] = ARI8_NEW;
    $service->reconcile($root['user']->id, ARI8_SERVER);
    expect($service->status($root['user']->id, ARI8_SERVER)['steps'][0]['state'])->toBe('verified')
        ->and($api->mutations)->toHaveCount(1);
});

it('blocks shared Host ownership and peer collisions before DNS coordination', function (): void {
    foreach (['shared', 'peerCollision'] as $issue) {
        $root = ari8Ready();
        $api = ari8Provider(
            shared: $issue === 'shared',
            legacy: $issue === 'legacy',
            peerCollision: $issue === 'peerCollision',
        );
        $service = app(CoordinateAdminArianetIpv4::class);

        expect(fn () => $service->prepare($root['user']->id, ARI8_SERVER))->toThrow(RuntimeException::class);
        expect(DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'))->toBeNull()
            ->and($api->mutations)->toBe([]);

        DB::table('arianet_cloud_ipv4_changes')->delete();
        DB::table('arianet_cloud_node_links')->delete();
        TelegramAccount::query()->where('user_id', $root['user']->id)->delete();
    }
});

it('permits confirmed DNS and Node continuation in Production with both write gates', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    app()->detectEnvironment(static fn (): string => 'production');
    try {
        $service = app(CoordinateAdminArianetIpv4::class);
        expect($service->enabled())->toBeTrue();
        $service->prepare($root['user']->id, ARI8_SERVER);
        $service->continueDns($root['user']->id, ARI8_SERVER);
        expect($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('awaiting_client_test');
    } finally {
        app()->detectEnvironment(static fn (): string => 'testing');
    }
    expect($api->mutations)->toBe(['dns:fr.coreflare.ir', 'node:'.ARI8_NODE]);
});
it('does not repeat uncertain Node writes and reconciles only after GET proves the new IP', function (bool $applied): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->failNode = true;
    $api->nodeWriteApplied = $applied;
    $service = app(CoordinateAdminArianetIpv4::class);
    $actor = $root['user']->id;
    $service->prepare($root['user']->id, ARI8_SERVER);
    expect(fn () => $service->continueDns($actor, ARI8_SERVER))->toThrow(RuntimeException::class, 'reconciliation');
    expect($service->status($actor, ARI8_SERVER)['steps'][1]['state'])->toBe('uncertain')
        ->and($api->mutations)->toBe(['dns:fr.coreflare.ir', 'node:'.ARI8_NODE]);
    $service->continueDns($actor, ARI8_SERVER);
    if ($applied) {
        $service->reconcile($actor, ARI8_SERVER);
        $service->acceptClientTest($actor, ARI8_SERVER);
        expect($service->status($actor, ARI8_SERVER)['stage'])->toBe('completed');
    } else {
        expect(fn () => $service->reconcile($actor, ARI8_SERVER))->toThrow(RuntimeException::class);
        expect(fn () => $service->acceptClientTest($actor, ARI8_SERVER))->toThrow(RuntimeException::class);
    }
    expect($api->mutations)->toHaveCount(2);
})->with([true, false]);

it('preserves already journaled version-one operations without appending a new Node write', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $actor = $root['user']->id;
    $service->prepare($actor, ARI8_SERVER);
    $state = json_decode((string) DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'), true, flags: JSON_THROW_ON_ERROR);
    $state['version'] = 1;
    array_pop($state['steps']);
    DB::table('arianet_cloud_ipv4_changes')->update(['coordination_state' => json_encode($state, JSON_THROW_ON_ERROR)]);

    config()->set('services.remnawave.writes_enabled', false);
    $service->continueDns($actor, ARI8_SERVER);
    $service->acceptClientTest($actor, ARI8_SERVER);
    expect($api->mutations)->toBe(['dns:fr.coreflare.ir'])
        ->and($api->node['address'])->toBe('fr.coreflare.ir');
});

it('requires a reviewed plan before any provider mutation', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    expect(fn () => $service->continueDns($root['user']->id, ARI8_SERVER))
        ->toThrow(RuntimeException::class, 'Prepare and review');
    expect($api->mutations)->toBe([])
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'))->toBeNull();
});

it('blocks new coordination without Remnawave writes enabled', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    config()->set('services.remnawave.writes_enabled', false);
    expect(fn () => app(CoordinateAdminArianetIpv4::class)->prepare($root['user']->id, ARI8_SERVER))
        ->toThrow(RuntimeException::class);
    expect($api->mutations)->toBe([])
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'))->toBeNull();
});

it('stale DNS-only callback cannot authorize the Node write', function (): void {
    ari8Ready();
    $api = ari8Provider();
    ari8Bot()->hearCallbackQueryData('ari7:continue:'.ARI8_SERVER.':1')->reply();
    expect($api->mutations)->toBe([])
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'))->toBeNull();
});

it('rejects an old v1 callback after a newer IPv4 operation becomes active', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);
    $oldId = $service->status($root['user']->id, ARI8_SERVER)['operationId'];
    $oldRow = DB::table('arianet_cloud_ipv4_changes')->where('id', $oldId)->first();
    $oldState = json_decode((string) $oldRow->coordination_state, true, flags: JSON_THROW_ON_ERROR);
    $oldState['version'] = 1;
    array_pop($oldState['steps']);

    DB::table('arianet_cloud_ipv4_changes')->where('id', $oldId)->update([
        'status' => 'completed',
        'active_server_id' => null,
        'coordination_state' => json_encode($oldState, JSON_THROW_ON_ERROR),
    ]);

    $newRow = (array) $oldRow;
    unset($newRow['id']);
    $newRow['status'] = 'awaiting_coordination';
    $newRow['active_server_id'] = ARI8_SERVER;
    $newRow['coordination_state'] = null;
    $newRow['token_hash'] = hash('sha256', 'ari8-next-operation');
    $newRow['old_ipv4'] = ARI8_NEW;
    $newRow['new_ipv4'] = '130.94.2.8';
    $newRow['action_id'] = 89;
    $newRow['created_at'] = now();
    $newRow['updated_at'] = now();
    $newRow['expires_at'] = now()->addMinutes(10);
    $newId = DB::table('arianet_cloud_ipv4_changes')->insertGetId($newRow);

    ari8Bot()->hearCallbackQueryData(
        'ari7:continue:'.ARI8_SERVER.':1:'.$oldId.':1',
    )->reply();

    expect($newId)->not->toBe($oldId)
        ->and(DB::table('arianet_cloud_ipv4_changes')->where('id', $newId)->value('coordination_state'))->toBeNull()
        ->and($api->mutations)->toBe([]);
});

it('denies non-root and altered actor access to coordination records', function (): void {
    $root = ari8Ready();
    ari8Provider();
    $other = User::factory()->create();
    expect(fn () => app(CoordinateAdminArianetIpv4::class)->status($other->id, ARI8_SERVER))
        ->toThrow(AuthorizationException::class);

    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);
    $anotherRoot = User::factory()->create();
    $anotherRoot->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $anotherRoot->id, 'telegram_user_id' => 998802]);
    config()->set('super_admin.telegram_ids', ['998801', '998802']);
    expect(fn () => $service->executeNext($anotherRoot->id, ARI8_SERVER, 0))->toThrow(RuntimeException::class);
});

function ari8Bot(bool $private = true): Nutgram
{
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(998801, false, 'Root'));
    $bot->setCommonChat(Chat::make($private ? 998801 : -998877,
        $private ? ChatType::PRIVATE : ChatType::GROUP));

    return $bot;
}

/** @return array<string,mixed> */
function ari8Payload(NutgramRequest $request): array
{
    $data = FakeNutgram::getActualData($request);
    if (is_string($data['reply_markup'] ?? null)) {
        $data['reply_markup'] = json_decode($data['reply_markup'], true, flags: JSON_THROW_ON_ERROR);
    }

    return $data;
}

it('shows a single DNS continuation action in private Rich RTL status', function (): void {
    $root = ari8Ready();
    ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);
    $operationId = $service->status($root['user']->id, ARI8_SERVER)['operationId'];

    ari8Bot()->hearCallbackQueryData('ari7:status:'.ARI8_SERVER.':1')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($operationId): bool {
            $data = ari8Payload($request);
            $rich = is_string($data['rich_message'] ?? null)
                ? json_decode($data['rich_message'], true, flags: JSON_THROW_ON_ERROR)
                : ($data['rich_message'] ?? []);
            $buttons = json_encode($data['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

            return ($rich['is_rtl'] ?? false) === true
                && str_contains((string) ($rich['html'] ?? ''), 'هماهنگی اتصال‌ها')
                && str_contains((string) ($rich['html'] ?? ''), 'fr.coreflare.ir')
                && str_contains($buttons, 'ari7:continue:'.ARI8_SERVER.':1:'.$operationId.':2')
                && str_contains($buttons, 'ari6:impact:'.ARI8_SERVER.':1')
                && ! str_contains($buttons, 'ari7:step:'.ARI8_SERVER.':1:1');
        }, index: 1);

    Http::assertNotSent(static fn (Request $req): bool => $req->method() !== 'GET');
});

it('shows the complete read-only plan before the explicit provider-write confirmation', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $operationId = DB::table('arianet_cloud_ipv4_changes')->where('cloud_server_id', ARI8_SERVER)->value('id');

    ari8Bot()->hearCallbackQueryData('ari7:plan:'.ARI8_SERVER.':1:'.$operationId.':2')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($operationId): bool {
            $data = ari8Payload($request);
            $rich = is_string($data['rich_message'] ?? null)
                ? json_decode($data['rich_message'], true, flags: JSON_THROW_ON_ERROR)
                : ($data['rich_message'] ?? []);
            $buttons = json_encode($data['reply_markup'] ?? [], JSON_THROW_ON_ERROR);
            $html = (string) ($rich['html'] ?? '');

            return str_contains($html, 'fr.coreflare.ir')
                && str_contains($html, 'IP مدیریتی')
                && str_contains($html, 'GermanyOVH')
                && str_contains($buttons, 'ari7:continue:'.ARI8_SERVER.':1:'.$operationId.':2');
        }, index: 1);

    expect($api->mutations)->toBe([])
        ->and(app(CoordinateAdminArianetIpv4::class)->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('ready');

    $state = app(CoordinateAdminArianetIpv4::class)->status($root['user']->id, ARI8_SERVER);
    ari8Bot()->hearCallbackQueryData('ari7:continue:'.ARI8_SERVER.':1:'.$state['operationId'].':'.$state['version'])->reply();
    expect($api->mutations)->toBe(['dns:fr.coreflare.ir', 'node:'.ARI8_NODE])
        ->and(app(CoordinateAdminArianetIpv4::class)->status($root['user']->id, ARI8_SERVER)['stage'])
        ->toBe('awaiting_client_test');
});

it('keeps GET-only reconciliation and client acceptance available when Node writes are disabled', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->failNode = true;
    $api->nodeWriteApplied = true;
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);
    $operation = $service->status($root['user']->id, ARI8_SERVER);

    expect(fn () => $service->continueDns($root['user']->id, ARI8_SERVER))
        ->toThrow(RuntimeException::class, 'reconciliation');
    config()->set('services.remnawave.writes_enabled', false);
    config()->set('services.cloudflare.dns_writes_enabled', false);

    ari8Bot()->hearCallbackQueryData('ari7:status:'.ARI8_SERVER.':1')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($operation): bool {
            $buttons = json_encode(ari8Payload($request)['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

            return str_contains($buttons, 'ari7:reconcile:'.ARI8_SERVER.':1:'.$operation['operationId'].':2');
        }, index: 1);

    ari8Bot()->hearCallbackQueryData('ari7:reconcile:'.ARI8_SERVER.':1:'.$operation['operationId'].':2')->reply();
    expect($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('awaiting_client_test')
        ->and($api->mutations)->toBe(['dns:fr.coreflare.ir', 'node:'.ARI8_NODE]);

    ari8Bot()->hearCallbackQueryData('ari7:status:'.ARI8_SERVER.':1')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($operation): bool {
            $buttons = json_encode(ari8Payload($request)['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

            return str_contains($buttons, 'ari7:accept:'.ARI8_SERVER.':1:'.$operation['operationId'].':2');
        }, index: 1);

    ari8Bot()->hearCallbackQueryData('ari7:accept:'.ARI8_SERVER.':1:'.$operation['operationId'].':2')->reply();
    expect($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed')
        ->and($api->mutations)->toHaveCount(2);
});

it('denies root-only staged operations in group chats and to non-trusted users', function (): void {
    ari8Ready(false);
    Http::fake();
    $operationId = DB::table('arianet_cloud_ipv4_changes')->where('cloud_server_id', ARI8_SERVER)->value('id');
    ari8Bot()->hearCallbackQueryData('ari7:plan:'.ARI8_SERVER.':1:'.$operationId.':2')->reply()
        ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    ari8Bot(private: false)->hearCallbackQueryData('ari7:plan:'.ARI8_SERVER.':1:'.$operationId.':2')->reply();
    Http::assertNothingSent();
});

it('keeps DNS continuation visible on Production only for an active changed IP', function (): void {
    ari8Ready();
    Http::fake();
    $operationId = DB::table('arianet_cloud_ipv4_changes')->where('cloud_server_id', ARI8_SERVER)->value('id');
    app()->detectEnvironment(static fn (): string => 'production');
    try {
        ari8Bot()->hearCallbackQueryData('ari7:status:'.ARI8_SERVER.':1')->reply()
            ->assertRaw(static function (NutgramRequest $request) use ($operationId): bool {
                $buttons = json_encode(ari8Payload($request)['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

                return str_contains($buttons, 'ari7:plan:'.ARI8_SERVER.':1:'.$operationId.':2')
                    && ! str_contains($buttons, 'ari7:step:')
                    && str_contains($buttons, 'ari6:impact:'.ARI8_SERVER.':1');
            }, index: 1);
    } finally {
        app()->detectEnvironment(static fn (): string => 'testing');
    }
    Http::assertNothingSent();
});

/** @return array{actor:int,api:object,changes:ChangeAdminArianetIpv4,coordination:CoordinateAdminArianetIpv4,job:ContinueArianetIpv4ChangeJob,id:int} */
function ari8Automatic(
    ?callable $beforeApply = null,
    bool $legacyUnassignedHosts = false,
    bool $omitNodeMetadata = false,
): array
{
    $root = ari8Ready();
    $actor = $root['user']->id;
    DB::table('arianet_cloud_ipv4_changes')->delete();
    DB::table('arianet_cloud_node_links')->delete();
    config()->set('services.arianet_cloud.writes_enabled', true);
    Queue::fake();
    $api = ari8Provider();
    $api->cloudIp = ARI8_OLD;
    $api->node['address'] = ARI8_OLD;
    if ($legacyUnassignedHosts) {
        $api->hosts[0]['nodes'] = [];
        $api->hosts[1]['nodes'] = [];
    }
    if ($omitNodeMetadata) {
        unset($api->node['name'], $api->node['isConnected'], $api->node['isDisabled'], $api->node['configProfile']);
        unset($api->peerNode['name'], $api->peerNode['isConnected'], $api->peerNode['isDisabled'], $api->peerNode['configProfile']);
    }
    $changes = app(ChangeAdminArianetIpv4::class);
    $coordination = app(CoordinateAdminArianetIpv4::class);
    $prepared = $changes->prepare($actor, ARI8_SERVER);
    expect($api->cloudPosts)->toBe(0);
    if ($beforeApply !== null) {
        $beforeApply($api);
    }
    $changes->apply($actor, ARI8_SERVER, $prepared['token']);
    $id = $changes->status($actor, ARI8_SERVER)['id'];
    Queue::assertPushed(ContinueArianetIpv4ChangeJob::class,
        static fn (ContinueArianetIpv4ChangeJob $job): bool => $job->operationId === $id
            && $job->actorId === $actor && $job->serverId === ARI8_SERVER);

    return ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => new ContinueArianetIpv4ChangeJob($actor, ARI8_SERVER, $id), 'id' => $id];
}

it('handles the automatic continuation button exactly once and preserves the existing Cloud request', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();
    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);
    expect($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('ready');

    Queue::fake();
    $bot = ari8Bot();
    $bot->hearCallbackQueryData('ari7:continue:'.ARI8_SERVER.':1:'.$id.':3')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($id): bool {
            $data = ari8Payload($request);
            $buttons = json_encode($data['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

            return str_contains($buttons, 'ari7:continue:'.ARI8_SERVER.':1:'.$id.':3');
        }, index: 1);

    expect($bot)->toBeInstanceOf(FakeNutgram::class);
    expect($bot->getRequestHistory())->toHaveCount(2);
    Queue::assertPushed(ContinueArianetIpv4ChangeJob::class, 1);
    expect($api->cloudPosts)->toBe(1)
        ->and($api->mutations)->toBe([]);
});

it('routes each versioned coordination callback only once without falling through to its legacy handler', function (string $action): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);
    $operationId = $service->status($root['user']->id, ARI8_SERVER)['operationId'];
    $callback = 'ari7:'.$action.':'.ARI8_SERVER.':1:'.($action === 'step' ? '0:' : '').($operationId + 1).':2';

    $bot = ari8Bot();
    $bot->hearCallbackQueryData($callback)->reply();

    expect($bot)->toBeInstanceOf(FakeNutgram::class);
    expect($bot->getRequestHistory())->toHaveCount(2)
        ->and($api->mutations)->toBe([]);
})->with(['plan', 'continue', 'step', 'reconcile', 'accept']);

it('keeps exact legacy coordination callbacks read-only without matching versioned routes', function (string $action): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $callback = 'ari7:'.$action.':'.ARI8_SERVER.':1'.($action === 'step' ? ':0' : '');

    $bot = ari8Bot();
    $bot->hearCallbackQueryData($callback)->reply();

    expect($bot)->toBeInstanceOf(FakeNutgram::class);
    expect($bot->getRequestHistory())->toHaveCount(2)
        ->and($api->mutations)->toBe([])
        ->and(DB::table('arianet_cloud_ipv4_changes')->where('actor_user_id', $root['user']->id)->value('coordination_state'))->toBeNull();
})->with(['plan', 'continue', 'step', 'reconcile', 'accept']);

it('verifies manually applied v3 Node and DNS changes through GET-only checks', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();
    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);

    $plan = $coordination->status($actor, ARI8_SERVER);
    expect($plan['stage'])->toBe('ready')
        ->and(array_column($plan['steps'], 'state'))->toBe(['ready', 'ready']);

    $api->node['address'] = ARI8_NEW;
    $api->record['content'] = ARI8_NEW;
    config()->set('services.arianet_cloud.writes_enabled', false);
    config()->set('services.remnawave.writes_enabled', false);
    config()->set('services.cloudflare.dns_writes_enabled', false);

    ari8Bot()->hearCallbackQueryData('ari7:status:'.ARI8_SERVER.':1')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($id): bool {
            $buttons = json_encode(ari8Payload($request)['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

            return str_contains($buttons, 'ari7:verify-manual:'.ARI8_SERVER.':1:'.$id.':3');
        }, index: 1);

    ari8Bot()->hearCallbackQueryData(
        'ari7:verify-manual:'.ARI8_SERVER.':1:'.$id.':3',
    )->reply();

    $verified = $coordination->status($actor, ARI8_SERVER);
    $journal = json_decode((string) DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'),
        true, flags: JSON_THROW_ON_ERROR);
    expect($verified['stage'])->toBe('awaiting_client_test')
        ->and(array_column($verified['steps'], 'state'))->toBe(['verified', 'verified'])
        ->and($journal['manualVerification']['actorId'])->toBe($actor)
        ->and($api->mutations)->toBe([])
        ->and($api->cloudPosts)->toBe(1);

    ari8Bot()->hearCallbackQueryData(
        'ari7:accept:'.ARI8_SERVER.':1:'.$id.':3',
    )->reply();

    expect($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('completed')
        ->and($changes->status($actor, ARI8_SERVER)['status'])->toBe('completed')
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->toBeNull()
        ->and($api->mutations)->toBe([])
        ->and($api->cloudPosts)->toBe(1);
});

it('keeps the active IPv4 lock when any manually applied Node or DNS target is not exact', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();
    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);
    $api->node['address'] = ARI8_NEW;
    // DNS intentionally remains on the old IP.

    expect(fn () => $coordination->verifyManuallyApplied($actor, ARI8_SERVER, $id, 3))
        ->toThrow(RuntimeException::class);

    $state = $coordination->status($actor, ARI8_SERVER);
    expect($state['stage'])->toBe('ready')
        ->and(array_column($state['steps'], 'state'))->toBe(['ready', 'ready'])
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->toBe(ARI8_SERVER)
        ->and($api->mutations)->toBe([])
        ->and($api->cloudPosts)->toBe(1);
});

it('uses a single confirmation to wait for Cloud then update the Node before DNS', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();
    expect($api->cloudPosts)->toBe(1);
    $job->handle($changes, $coordination);
    expect($api->mutations)->toBe([])
        ->and($changes->status($actor, ARI8_SERVER)['status'])->toBe('accepted');

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $api->hosts[2]['port'] = 5678;
    $job->handle($changes, $coordination);
    $plan = $coordination->status($actor, ARI8_SERVER);
    expect($plan['version'])->toBe(3)
        ->and(array_column($plan['steps'], 'kind'))->toBe(['node', 'dns'])
        ->and($api->mutations)->toBe([]);

    $job->handle($changes, $coordination);
    expect($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_OLD)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE]);

    // An unrelated Host edit must not interrupt this operation.
    $api->hosts[2]['remark'] = 'Unrelated renamed';
    $job->handle($changes, $coordination);
    $job->handle($changes, $coordination);
    expect($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($api->cloudPosts)->toBe(1)
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('awaiting_client_test');
    $coordination->acceptClientTest($actor, ARI8_SERVER, $id, 3);
    expect($changes->status($actor, ARI8_SERVER)['status'])->toBe('completed');
});

it('ignores mutable Node metadata while coordinating only its management endpoint', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);
    expect($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('ready');

    $api->node['name'] = 'Renamed in Remnawave';
    $api->node['isConnected'] = false;
    $api->node['isDisabled'] = true;
    $api->node['configProfile']['activeConfigProfileUuid'] = ARI8_PEER;
    $api->node['configProfile']['activeInbounds'] = [['uuid' => ARI8_PEER]];

    $coordination->continueDns($actor, ARI8_SERVER, $id, 3);
    expect($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('awaiting_client_test')
        ->and($api->cloudPosts)->toBe(1);

    $coordination->acceptClientTest($actor, ARI8_SERVER, $id, 3);
    expect($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('completed')
        ->and($changes->status($actor, ARI8_SERVER)['status'])->toBe('completed');
});

it('coordinates direct-IP Nodes with unassigned DNS-linked Hosts without mutable Node metadata', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic(legacyUnassignedHosts: true, omitNodeMetadata: true);

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);
    expect($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('ready');

    $coordination->continueDns($actor, ARI8_SERVER, $id, 3);
    expect($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('awaiting_client_test')
        ->and($api->cloudPosts)->toBe(1);
});

it('blocks a changed Node management IP before any provider mutation', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);
    $api->node['address'] = 'other.coreflare.ir';

    expect(fn () => $coordination->continueDns($actor, ARI8_SERVER, $id, 3))
        ->toThrow(RuntimeException::class, 'Node identity changed during coordination: address')
        ->and($api->mutations)->toBe([])
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('ready');
});

it('blocks a changed Node UUID before any provider mutation', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);
    $api->node['uuid'] = ARI8_PEER;

    expect(fn () => $coordination->continueDns($actor, ARI8_SERVER, $id, 3))
        ->toThrow(RuntimeException::class, 'Node identity changed during coordination: uuid')
        ->and($api->mutations)->toBe([])
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('ready');
});

it('blocks a changed Node management port before any provider mutation', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);
    $api->node['port'] = 2223;

    expect(fn () => $coordination->continueDns($actor, ARI8_SERVER, $id, 3))
        ->toThrow(RuntimeException::class, 'Node identity changed during coordination: port')
        ->and($api->mutations)->toBe([])
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('ready');
});

it('keeps the confirmation valid when only mutable Node metadata changes', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job] = ari8Automatic(static function (object $api): void {
        $api->node['name'] = 'Renamed before confirmation';
        $api->node['isConnected'] = false;
        $api->node['isDisabled'] = true;
        $api->node['configProfile']['activeConfigProfileUuid'] = ARI8_PEER;
        $api->node['configProfile']['activeInbounds'] = [['uuid' => ARI8_PEER]];
    });

    expect($api->cloudPosts)->toBe(1)
        ->and($changes->status($actor, ARI8_SERVER)['status'])->toBe('accepted');

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);
    expect($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('ready')
        ->and($api->mutations)->toBe([]);

    $job->handle($changes, $coordination);
    $job->handle($changes, $coordination);
    expect($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('awaiting_client_test');
});

it('continues verified Node and DNS writes after the Arianet write gate is disabled', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job] = ari8Automatic();

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    config()->set('services.arianet_cloud.writes_enabled', false);

    // Reconcile the already-completed Cloud action and prepare v3 without
    // requiring permission to submit another Arianet Cloud write.
    $job->handle($changes, $coordination);
    expect($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('ready')
        ->and($api->cloudPosts)->toBe(1);

    // The same checkpoint now writes only to Remnawave and Cloudflare.
    $job->handle($changes, $coordination);
    expect($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_OLD)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE]);

    $job->handle($changes, $coordination);
    expect($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($api->cloudPosts)->toBe(1)
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('awaiting_client_test')
        ->and(config('services.arianet_cloud.writes_enabled'))->toBeFalse();
});

it('does not continue when the confirmed Node UUID changes', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job] = ari8Automatic();
    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $api->node['uuid'] = ARI8_PEER;
    $job->handle($changes, $coordination);
    expect($api->cloudPosts)->toBe(1)
        ->and($api->mutations)->toBe([])
        ->and($coordination->status($actor, ARI8_SERVER))->toBeNull()
        ->and($changes->status($actor, ARI8_SERVER)['status'])->toBe('awaiting_coordination');
});

it('does not repeat an ambiguous Node write and continues only after GET verifies the result', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();
    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);
    $api->failNode = true;
    $api->nodeWriteApplied = true;
    $job->handle($changes, $coordination);
    $job->handle($changes, $coordination);
    expect($coordination->status($actor, ARI8_SERVER)['steps'][0]['state'])->toBe('uncertain')
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE]);
    $coordination->reconcile($actor, ARI8_SERVER, $id, 3);
    $job->handle($changes, $coordination);
    expect($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($api->cloudPosts)->toBe(1);
});

it('ignores stale queued operations and does not let a legacy plan button authorize version three', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();
    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $changes->reconcile($actor, ARI8_SERVER);
    (new ContinueArianetIpv4ChangeJob($actor, ARI8_SERVER, $id + 1))->handle($changes, $coordination);
    expect(fn () => $coordination->prepare($actor, ARI8_SERVER, $id, 2))->toThrow(RuntimeException::class);
    expect($api->mutations)->toBe([])
        ->and($coordination->status($actor, ARI8_SERVER))->toBeNull();
    $job->handle($changes, $coordination);
    expect($coordination->status($actor, ARI8_SERVER)['version'])->toBe(3);
});

it('rejects selected Host endpoint changes while the Cloud action is pending', function (string $field): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job] = ari8Automatic();
    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    switch ($field) {
        case 'port':
            $api->hosts[0]['port'] = 9443;
            break;
        case 'disabled':
            $api->hosts[0]['isDisabled'] = true;
            break;
        case 'profile':
            $api->hosts[0]['inbound']['configProfileUuid'] = ARI8_PEER;
            break;
        case 'inbound':
            $api->hosts[0]['inbound']['configProfileInboundUuid'] = ARI8_PEER;
            break;
    }

    $job->handle($changes, $coordination);
    expect($api->cloudPosts)->toBe(1)
        ->and($api->mutations)->toBe([])
        ->and($coordination->status($actor, ARI8_SERVER))->toBeNull()
        ->and($changes->status($actor, ARI8_SERVER)['status'])->toBe('awaiting_coordination');
})->with(['port', 'disabled', 'profile', 'inbound']);

it('requires persisted exact action success even when a pending automatic journal has a new IP', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job, 'id' => $id] = ari8Automatic();
    $api->cloudIp = ARI8_NEW;
    DB::table('arianet_cloud_ipv4_changes')->where('id', $id)->update([
        'status' => 'awaiting_coordination', 'new_ipv4' => ARI8_NEW,
    ]);

    expect(fn () => $coordination->prepare($actor, ARI8_SERVER, $id, 3))->toThrow(RuntimeException::class);
    $job->handle($changes, $coordination);
    expect($api->cloudPosts)->toBe(1)
        ->and($api->mutations)->toBe([])
        ->and($coordination->status($actor, ARI8_SERVER))->toBeNull();
});
