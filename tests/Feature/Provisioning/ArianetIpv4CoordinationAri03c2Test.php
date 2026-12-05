<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ChangeAdminArianetIpv4;
use App\Modules\Provisioning\Application\CoordinateAdminArianetIpv4;
use App\Modules\Provisioning\Application\InspectAdminArianetIpv4Dependencies;
use App\Modules\Provisioning\Application\ManageAdminArianetOperations;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use App\Modules\Provisioning\Jobs\ContinueArianetIpv4ChangeJob;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
function ari8Provider(bool $shared = false, bool $legacy = false, bool $peerCollision = false, bool $directIpNode = false): object
{
    $node = [
        'uuid' => ARI8_NODE, 'name' => 'GermanyOVH',
        'address' => $directIpNode ? ARI8_OLD : 'fr.coreflare.ir', 'port' => 2222,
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
        'nodeReadStatus' => null, 'dnsReadStatus' => null, 'dnsDiscoveryStatus' => null,
        'cloudActionReadStatus' => null, 'cloudMissing' => false, 'cloudServerReadStatus' => null,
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
            if ($shared->cloudServerReadStatus !== null) {
                return Http::response(['error' => 'private cloud body'], $shared->cloudServerReadStatus);
            }
            if ($shared->cloudMissing) {
                return Http::response(['code' => 'not_found'], 404);
            }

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
            if ($shared->cloudActionReadStatus !== null) {
                return Http::response(['error' => 'private cloud body'], $shared->cloudActionReadStatus);
            }

            return Http::response(['data' => [
                'id' => 88, 'command' => 'change_ipv4', 'status' => $shared->cloudActionStatus,
                'resource' => ['type' => 'server', 'id' => ARI8_SERVER],
            ]]);
        }
        if ($method === 'GET' && $url === $rw.'nodes/'.ARI8_NODE) {
            if ($shared->nodeReadStatus !== null) {
                return Http::response(['error' => 'private node body'], $shared->nodeReadStatus);
            }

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
            if ($shared->dnsDiscoveryStatus !== null) {
                return Http::response(['success' => false, 'errors' => ['private discovery body']], $shared->dnsDiscoveryStatus);
            }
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
            if ($shared->dnsReadStatus !== null) {
                return Http::response(['success' => false, 'errors' => ['private DNS body']], $shared->dnsReadStatus);
            }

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

    $actorId = DB::table('arianet_cloud_ipv4_changes')
        ->where('cloud_server_id', ARI8_SERVER)->value('actor_user_id');
    if ($actorId !== null) {
        $report = app(InspectAdminArianetIpv4Dependencies::class)
            ->handle((int) $actorId, ARI8_SERVER, minimalNodeIdentity: true);
        if ($report['ready'] === true && is_array($report['nodeSnapshot'])) {
            DB::table('arianet_cloud_ipv4_changes')->where('cloud_server_id', ARI8_SERVER)->update([
                'coordination_state' => json_encode([
                    'mode' => 'automatic-ipv4',
                    'scopeHash' => ChangeAdminArianetIpv4::scopeHash(
                        $report['nodeSnapshot'], $report['dns'], $report['hosts'],
                    ),
                    'verifiedActionId' => 88,
                    'verifiedIp' => ARI8_NEW,
                ], JSON_THROW_ON_ERROR),
            ]);
        }
    }

    return $shared;
}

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

/** @return array{actor:int,api:object,changes:ChangeAdminArianetIpv4,coordination:CoordinateAdminArianetIpv4,job:ContinueArianetIpv4ChangeJob,id:int} */
function ari8Automatic(?callable $beforeApply = null): array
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

it('prepares one canonical Node-first plan using only the selected endpoint and DNS targets', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);

    $plan = $service->prepare($root['user']->id, ARI8_SERVER);

    expect($plan['stage'])->toBe('ready')
        ->and(array_column($plan['steps'], 'kind'))->toBe(['node', 'dns'])
        ->and($plan['steps'][0]['name'])->toBe('GermanyOVH')
        ->and($plan['steps'][1]['name'])->toBe('fr.coreflare.ir')
        ->and($plan)->not->toHaveKey('version')
        ->and($api->mutations)->toBe([]);
    $state = json_decode((string) DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'),
        true, flags: JSON_THROW_ON_ERROR);
    expect($state['mode'])->toBe('automatic-ipv4')
        ->and(array_keys($state['node']))->toContain('uuid', 'address', 'port', 'name');
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET');
});

it('updates the Node before DNS and completes in one continuation without another acceptance step', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);

    $service->continueDns($root['user']->id, ARI8_SERVER);

    expect($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed')
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('status'))->toBe('completed')
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->toBeNull();
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && $request->url() === 'https://rw.ari8.test/api/nodes'
        && $request->data() === ['uuid' => ARI8_NODE, 'address' => ARI8_NEW]);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), 'rw.ari8.test/api/hosts'));
});

it('runs the complete Node and DNS sequence in a single queue execution after Cloud success', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job] = ari8Automatic();

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);

    expect($api->cloudPosts)->toBe(1)
        ->and($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('completed')
        ->and($changes->status($actor, ARI8_SERVER)['status'])->toBe('completed');
    $registry = app(NetworkIpRegistry::class);
    expect($registry->findId(ARI8_OLD))->not->toBeNull()
        ->and(DB::table('network_ip_assignments')->where('network_ip_id', $registry->findId(ARI8_NEW))->where('active', 1)->count())->toBe(1)
        ->and(DB::table('network_ip_assignments')->where('resource_type', 'server_primary')->count())->toBe(0);
});

it('ignores Node name, connection flags, profile, inbound and Host display metadata changes', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job] = ari8Automatic(static function (object $api): void {
            $api->node['name'] = 'Renamed before confirmation';
            $api->node['isConnected'] = false;
            $api->node['isDisabled'] = true;
            $api->node['configProfile']['activeConfigProfileUuid'] = ARI8_PEER;
            $api->node['configProfile']['activeInbounds'] = [['uuid' => ARI8_PEER]];
            $api->hosts[0]['remark'] = 'Renamed selected Host';
            $api->hosts[0]['port'] = 9443;
            $api->hosts[0]['isDisabled'] = true;
            $api->hosts[0]['inbound']['configProfileUuid'] = ARI8_PEER;
        });

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);

    expect($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('completed');
});

it('does not block on unrelated Node or Host inventory changes', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);

    $api->peerAddress = 'peer.changed.example';
    $api->hosts[] = [
        'uuid' => '550e8400-e29b-41d4-a716-446655440188',
        'remark' => 'Unrelated new Host',
        'address' => 'unrelated.example',
        'port' => 443,
        'isDisabled' => false,
        'nodes' => [],
        'inbound' => ['configProfileUuid' => ARI8_PROFILE, 'configProfileInboundUuid' => ARI8_INBOUND],
    ];

    $service->continueDns($root['user']->id, ARI8_SERVER);

    expect($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed');
});

it('blocks a changed Node UUID, management IP or port before any provider write', function (string $field): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);

    $api->node[$field] = match ($field) {
        'uuid' => ARI8_PEER,
        'address' => 'other.coreflare.ir',
        'port' => 2223,
    };

    expect(fn () => $service->continueDns($root['user']->id, ARI8_SERVER))
        ->toThrow(RuntimeException::class);
    expect($api->mutations)->toBe([])
        ->and($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('ready');
})->with(['uuid', 'address', 'port']);

it('supports a direct-IP Node and legacy DNS-linked Hosts without a saved Cloud mapping', function (): void {
    $root = ari8Ready();
    DB::table('arianet_cloud_node_links')->delete();
    $api = ari8Provider(legacy: true, directIpNode: true);
    $service = app(CoordinateAdminArianetIpv4::class);

    $service->prepare($root['user']->id, ARI8_SERVER);
    $service->continueDns($root['user']->id, ARI8_SERVER);

    expect($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed');
});

it('accepts a pinned valid management port instead of requiring a hard-coded port', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->node['port'] = 2223;
    $report = app(InspectAdminArianetIpv4Dependencies::class)
        ->handle($root['user']->id, ARI8_SERVER, minimalNodeIdentity: true);
    DB::table('arianet_cloud_ipv4_changes')->update([
        'coordination_state' => json_encode([
            'mode' => 'automatic-ipv4',
            'scopeHash' => ChangeAdminArianetIpv4::scopeHash(
                $report['nodeSnapshot'], $report['dns'], $report['hosts'],
            ),
            'verifiedActionId' => 88,
            'verifiedIp' => ARI8_NEW,
        ], JSON_THROW_ON_ERROR),
    ]);
    $service = app(CoordinateAdminArianetIpv4::class);

    $service->prepare($root['user']->id, ARI8_SERVER);
    $service->continueDns($root['user']->id, ARI8_SERVER);

    expect($api->node['address'])->toBe(ARI8_NEW)
        ->and($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed');
});

it('blocks a shared Host or a peer that collides with the selected endpoint', function (string $issue): void {
    $root = ari8Ready();
    $api = ari8Provider(shared: $issue === 'shared', peerCollision: $issue === 'peer');
    $service = app(CoordinateAdminArianetIpv4::class);

    expect(fn () => $service->prepare($root['user']->id, ARI8_SERVER))->toThrow(RuntimeException::class)
        ->and($api->mutations)->toBe([])
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('coordination_state'))->toBeNull();
})->with(['shared', 'peer']);

it('does not repeat an ambiguous Node write and resumes after GET verifies the new IP', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->failNode = true;
    $api->nodeWriteApplied = true;
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);
    Log::spy();

    expect(fn () => $service->continueDns($root['user']->id, ARI8_SERVER))
        ->toThrow(RuntimeException::class, 'reconciliation');
    expect($service->status($root['user']->id, ARI8_SERVER)['steps'][0]['state'])->toBe('uncertain')
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE]);

    expect(app(NetworkIpRegistry::class)->findId(ARI8_NEW))->toBeNull();
    $service->reconcile($root['user']->id, ARI8_SERVER);
    $service->continueDns($root['user']->id, ARI8_SERVER);

    expect(app(NetworkIpRegistry::class)->findId(ARI8_NEW))->not->toBeNull();
    expect($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed');
    Log::shouldHaveReceived('error')->once()->with('denagate.operation.ipv4_change', Mockery::on(static fn (array $context): bool => array_diff_key($context, array_flip(['diagnostic', 'exception_type', 'exception_location'])) === [
        'stage' => 'node_address', 'reason_code' => 'provider_unavailable', 'http_status' => 503,
        'operation_id' => (int) DB::table('arianet_cloud_ipv4_changes')->value('id'),
        'server_id' => ARI8_SERVER, 'target_id' => ARI8_NODE,
    ]));
    Log::shouldHaveReceived('error')->once();
});

it('does not repeat an ambiguous DNS write and only completes after GET confirms it', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);
    $api->failDns = true;
    Log::spy();

    expect(fn () => $service->continueDns($root['user']->id, ARI8_SERVER))
        ->toThrow(RuntimeException::class, 'reconciliation');
    expect($service->status($root['user']->id, ARI8_SERVER)['steps'][1]['state'])->toBe('uncertain')
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir']);

    expect(fn () => $service->reconcile($root['user']->id, ARI8_SERVER))->toThrow(RuntimeException::class);
    $api->record['content'] = ARI8_NEW;
    $service->reconcile($root['user']->id, ARI8_SERVER);

    expect($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed')
        ->and($api->mutations)->toHaveCount(2)
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->toBeNull();
    Log::shouldHaveReceived('error')->once()->withArgs(static function (string $event, array $context): bool {
        return $event === 'denagate.operation.ipv4_change'
            && $context['stage'] === 'dns_update'
            && $context['reason_code'] === 'provider_unavailable'
            && $context['http_status'] === 503
            && $context['server_id'] === ARI8_SERVER
            && $context['target_id'] === ARI8_RECORD;
    });
    Log::shouldHaveReceived('error')->once();
});

it('continues Node and DNS after the one-time Arianet Cloud write gate is disabled', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job] = ari8Automatic();

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    config()->set('services.arianet_cloud.writes_enabled', false);
    $job->handle($changes, $coordination);

    expect($api->cloudPosts)->toBe(1)
        ->and($api->node['address'])->toBe(ARI8_NEW)
        ->and($api->record['content'])->toBe(ARI8_NEW)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('completed');
});

it('retires old v1 and v2 checkpoints without replaying them when a new preview is prepared', function (?int $version): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->cloudIp = ARI8_OLD;
    DB::table('arianet_cloud_ipv4_changes')->update([
        'coordination_state' => $version === null
            ? null
            : json_encode(['version' => $version, 'stage' => 'awaiting_client_test']),
    ]);
    config()->set('services.arianet_cloud.writes_enabled', true);
    $prepared = app(ChangeAdminArianetIpv4::class)->prepare($root['user']->id, ARI8_SERVER);

    $rows = DB::table('arianet_cloud_ipv4_changes')->orderBy('id')->get();
    expect($rows)->toHaveCount(2)
        ->and($rows[0]->status)->toBe('superseded')
        ->and($rows[0]->active_server_id)->toBeNull()
        ->and($rows[1]->status)->toBe('prepared')
        ->and($rows[1]->active_server_id)->toBe(ARI8_SERVER)
        ->and($prepared['token'])->toHaveLength(24);
})->with([1, 2, null]);

it('shows one continuation action and no manual client-acceptance gate in private Rich RTL', function (): void {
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
                && str_contains((string) ($rich['html'] ?? ''), 'IP مدیریتی نود')
                && str_contains($buttons, 'ari7:continue:'.ARI8_SERVER.':1:'.$operationId)
                && ! str_contains($buttons, 'ari7:accept:')
                && ! str_contains($buttons, 'ari7:step:');
        }, index: 1);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PATCH');
});

it('makes stale versioned buttons read-only and never lets them dispatch a provider write', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);
    $operationId = $service->status($root['user']->id, ARI8_SERVER)['operationId'];

    foreach ([
        'ari7:plan:'.ARI8_SERVER.':1:'.$operationId.':2',
        'ari7:continue:'.ARI8_SERVER.':1:'.$operationId.':3',
        'ari7:step:'.ARI8_SERVER.':1:0:'.$operationId.':3',
        'ari7:accept:'.ARI8_SERVER.':1:'.$operationId.':3',
    ] as $callback) {
        ari8Bot()->hearCallbackQueryData($callback)->reply();
    }

    expect($api->mutations)->toBe([])
        ->and($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('ready');
});

it('denies non-root and group-chat coordination actions', function (): void {
    $root = ari8Ready(false);
    Http::fake();
    $operationId = DB::table('arianet_cloud_ipv4_changes')->value('id');

    ari8Bot()->hearCallbackQueryData('ari7:continue:'.ARI8_SERVER.':1:'.$operationId)->reply()
        ->assertReply('answerCallbackQuery', ['text' => 'دسترسی مجاز نیست.']);
    ari8Bot(private: false)->hearCallbackQueryData('ari7:continue:'.ARI8_SERVER.':1:'.$operationId)->reply();
    Http::assertNothingSent();
});

it('waits for the exact Cloud action success before preparing or writing Node and DNS', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job] = ari8Automatic();

    $job->handle($changes, $coordination);
    expect($changes->status($actor, ARI8_SERVER)['status'])->toBe('accepted')
        ->and($coordination->status($actor, ARI8_SERVER))->toBeNull()
        ->and($api->mutations)->toBe([])
        ->and($api->cloudPosts)->toBe(1);
});

it('does not repeat the Cloud IPv4 POST when the continuation job is resumed', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job] = ari8Automatic();
    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';

    $job->handle($changes, $coordination);
    $job->handle($changes, $coordination);

    expect($api->cloudPosts)->toBe(1)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('completed');
});

it('GET-reconciles a legacy accepted Cloud action but never resumes its old Node/DNS plan', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    DB::table('arianet_cloud_ipv4_changes')->update([
        'status' => 'accepted',
        'coordination_state' => null,
    ]);
    $changes = app(ChangeAdminArianetIpv4::class);
    $coordination = app(CoordinateAdminArianetIpv4::class);
    $operationId = (int) DB::table('arianet_cloud_ipv4_changes')->value('id');

    (new ContinueArianetIpv4ChangeJob($root['user']->id, ARI8_SERVER, $operationId))
        ->handle($changes, $coordination);

    $row = $changes->status($root['user']->id, ARI8_SERVER);
    expect($row['status'])->toBe('awaiting_coordination')
        ->and($row['automatic'])->toBeFalse()
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->toBe(ARI8_SERVER)
        ->and($api->mutations)->toBe([])
        ->and($api->cloudPosts)->toBe(0);
});

it('continues a previously confirmed full-snapshot scope without replaying the Cloud request', function (string $mode): void {
    $root = ari8Ready();
    $actor = $root['user']->id;
    $api = ari8Provider();
    $report = app(InspectAdminArianetIpv4Dependencies::class)
        ->handle($actor, ARI8_SERVER, minimalNodeIdentity: true);
    $legacyHash = hash('sha256', json_encode([
        array_intersect_key($report['nodeSnapshot'], array_flip(['uuid', 'address', 'port'])),
        $report['dns'],
        $report['hosts'],
    ], JSON_THROW_ON_ERROR));
    expect($legacyHash)->not->toBe(ChangeAdminArianetIpv4::scopeHash(
        $report['nodeSnapshot'], $report['dns'], $report['hosts'],
    ));
    DB::table('arianet_cloud_ipv4_changes')->update([
        'coordination_state' => json_encode([
            'mode' => $mode,
            'scopeHash' => $legacyHash,
            'verifiedActionId' => 88,
            'verifiedIp' => ARI8_NEW,
        ], JSON_THROW_ON_ERROR),
    ]);
    $changes = app(ChangeAdminArianetIpv4::class);
    $coordination = app(CoordinateAdminArianetIpv4::class);
    $operationId = $changes->status($actor, ARI8_SERVER)['id'];

    (new ContinueArianetIpv4ChangeJob($actor, ARI8_SERVER, $operationId))->handle($changes, $coordination);

    expect($changes->status($actor, ARI8_SERVER)['status'])->toBe('completed')
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($api->cloudPosts)->toBe(0);
})->with(['automatic-ipv4-v3', 'automatic-ipv4']);

it('recovers a manually reviewed Cloud change through one new target preview without another Cloud POST', function (): void {
    $root = ari8Ready();
    $actor = $root['user']->id;
    $api = ari8Provider();
    DB::table('arianet_cloud_ipv4_changes')->update([
        'coordination_state' => null,
        'action_id' => null,
    ]);
    $changes = app(ChangeAdminArianetIpv4::class);
    $coordination = app(CoordinateAdminArianetIpv4::class);
    $operationId = $changes->status($actor, ARI8_SERVER)['id'];
    $job = new ContinueArianetIpv4ChangeJob($actor, ARI8_SERVER, $operationId);

    // A fresh paid preview must not discard this verified, unfinished change.
    config()->set('services.arianet_cloud.writes_enabled', true);
    expect(fn () => $changes->prepare($actor, ARI8_SERVER))->toThrow(RuntimeException::class);
    expect(DB::table('arianet_cloud_ipv4_changes')->count())->toBe(1)
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->toBe(ARI8_SERVER);
    config()->set('services.arianet_cloud.writes_enabled', false);

    $preview = $coordination->previewRecovery($actor, ARI8_SERVER, $operationId);
    expect($preview)->toMatchArray(['oldIp' => ARI8_OLD, 'newIp' => ARI8_NEW, 'dns' => ['fr.coreflare.ir']]);
    $job->handle($changes, $coordination);
    expect($coordination->status($actor, ARI8_SERVER))->toBeNull()
        ->and($api->mutations)->toBe([]);

    expect($coordination->confirmRecovery($actor, ARI8_SERVER, $preview['token']))->toBe($operationId);
    expect(fn () => $coordination->confirmRecovery($actor, ARI8_SERVER, $preview['token']))->toThrow(RuntimeException::class);
    $job->handle($changes, $coordination);

    expect($changes->status($actor, ARI8_SERVER)['status'])->toBe('completed')
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($api->cloudPosts)->toBe(0)
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->toBeNull();
});

it('never overwrites a plan prepared after an exceptional recovery preview', function (): void {
    $root = ari8Ready();
    $actor = $root['user']->id;
    $api = ari8Provider();
    $changes = app(ChangeAdminArianetIpv4::class);
    $coordination = app(CoordinateAdminArianetIpv4::class);
    $operationId = $changes->status($actor, ARI8_SERVER)['id'];
    $preview = $coordination->previewRecovery($actor, ARI8_SERVER, $operationId);
    $coordination->prepare($actor, ARI8_SERVER, $operationId);
    expect(fn () => $coordination->confirmRecovery($actor, ARI8_SERVER, $preview['token']))->toThrow(RuntimeException::class);
    expect($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('ready')
        ->and($api->mutations)->toBe([]);
});

it('does not block an address-only DNS update when only its revision timestamp changed', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($root['user']->id, ARI8_SERVER);

    $api->record['modified_on'] = '2026-12-01T10:00:00Z';
    $service->continueDns($root['user']->id, ARI8_SERVER);

    expect($service->status($root['user']->id, ARI8_SERVER)['stage'])->toBe('completed')
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir']);
});

it('exposes an explicit recovery preview and queues the same operation only after confirmation', function (): void {
    $root = ari8Ready();
    $actor = $root['user']->id;
    $api = ari8Provider();
    DB::table('arianet_cloud_ipv4_changes')->update([
        'coordination_state' => null,
        'action_id' => null,
    ]);
    Queue::fake();
    $changes = app(ChangeAdminArianetIpv4::class);
    $coordination = app(CoordinateAdminArianetIpv4::class);
    $operationId = $changes->status($actor, ARI8_SERVER)['id'];
    $callback = 'ari7:recover:'.ARI8_SERVER.':1:'.$operationId;

    ari8Bot()->hearCallbackQueryData('ari7:status:'.ARI8_SERVER.':1')->reply()
        ->assertRaw(static fn (NutgramRequest $request): bool => str_contains(
            json_encode(ari8Payload($request)['reply_markup'] ?? [], JSON_THROW_ON_ERROR), $callback,
        ), index: 1);

    ari8Bot()->hearCallbackQueryData($callback)->reply()
        ->assertRaw(static function (NutgramRequest $request): bool {
            $buttons = json_encode(ari8Payload($request)['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

            return str_contains($buttons, 'ari7:recover-confirm:'.ARI8_SERVER.':1:')
                && str_contains($buttons, '"style":"success"');
        }, index: 1);
    Queue::assertNotPushed(ContinueArianetIpv4ChangeJob::class);
    expect($api->mutations)->toBe([])
        ->and($coordination->status($actor, ARI8_SERVER))->toBeNull();

    $preview = $coordination->previewRecovery($actor, ARI8_SERVER, $operationId);
    ari8Bot()->hearCallbackQueryData('ari7:recover-confirm:'.ARI8_SERVER.':1:'.$preview['token'])->reply();
    Queue::assertPushed(ContinueArianetIpv4ChangeJob::class,
        static fn (ContinueArianetIpv4ChangeJob $job): bool => $job->operationId === $operationId
            && $job->actorId === $actor && $job->serverId === ARI8_SERVER);
    expect($coordination->status($actor, ARI8_SERVER)['stage'])->toBe('ready')
        ->and($api->mutations)->toBe([])
        ->and($api->cloudPosts)->toBe(0);
});

it('leaves a contended Node step ready and retries without a remote write claim', function (): void {
    $root = ari8Ready();
    $actor = $root['user']->id;
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $plan = $service->prepare($actor, ARI8_SERVER);
    $job = (new ContinueArianetIpv4ChangeJob($actor, ARI8_SERVER, $plan['operationId']))->withFakeQueueInteractions();
    $lock = Cache::lock('nodes:mutation', 60);
    expect($lock->get())->toBeTrue();
    Log::spy();

    try {
        $job->handle(app(ChangeAdminArianetIpv4::class), $service);
        $job->assertReleased(5);
        expect($service->status($actor, ARI8_SERVER)['steps'][0]['state'])->toBe('ready')
            ->and($api->mutations)->toBe([]);
        Log::shouldNotHaveReceived('error');
    } finally {
        $lock->release();
    }

    $job->handle(app(ChangeAdminArianetIpv4::class), $service);
    expect($service->status($actor, ARI8_SERVER)['stage'])->toBe('completed')
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir']);
});

it('retries a transient DNS read before PATCH without replaying the verified Node', function (): void {
    $root = ari8Ready();
    $actor = $root['user']->id;
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $plan = $service->prepare($actor, ARI8_SERVER);
    $api->dnsReadStatus = 503;
    $job = (new ContinueArianetIpv4ChangeJob($actor, ARI8_SERVER, $plan['operationId']))->withFakeQueueInteractions();
    Log::spy();

    $job->handle(app(ChangeAdminArianetIpv4::class), $service);
    $job->assertReleased(5);
    expect(array_column($service->status($actor, ARI8_SERVER)['steps'], 'state'))->toBe(['verified', 'ready'])
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE]);
    Log::shouldNotHaveReceived('error');

    $api->dnsReadStatus = null;
    $job->handle(app(ChangeAdminArianetIpv4::class), $service);
    expect($service->status($actor, ARI8_SERVER)['stage'])->toBe('completed')
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($api->cloudPosts)->toBe(0);
});

it('does not retry a rejected DNS preflight and records its safe HTTP status without claiming it', function (): void {
    $root = ari8Ready();
    $actor = $root['user']->id;
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $plan = $service->prepare($actor, ARI8_SERVER);
    $api->dnsReadStatus = 403;
    $job = (new ContinueArianetIpv4ChangeJob($actor, ARI8_SERVER, $plan['operationId']))->withFakeQueueInteractions();
    Log::spy();

    $job->handle(app(ChangeAdminArianetIpv4::class), $service);
    $job->assertNotReleased();
    expect(array_column($service->status($actor, ARI8_SERVER)['steps'], 'state'))->toBe(['verified', 'ready'])
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE]);
    Log::shouldHaveReceived('error')->with('denagate.operation.ipv4_change', Mockery::on(static fn (array $context): bool => array_diff_key($context, array_flip(['diagnostic', 'exception_type', 'exception_location'])) === [
        'stage' => 'dns_update', 'reason_code' => 'provider_rejected', 'http_status' => 403,
        'operation_id' => $plan['operationId'], 'server_id' => ARI8_SERVER, 'target_id' => ARI8_RECORD,
    ]))->once();
    Log::shouldHaveReceived('error')->once();
});

it('recovers transient Cloud action and DNS discovery reads on the same paid operation', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $service,
        'job' => $job] = ari8Automatic();
    $job->withFakeQueueInteractions();
    $api->cloudActionReadStatus = 429;
    Log::spy();

    $job->handle($changes, $service);
    $job->assertReleased(5);
    expect($changes->status($actor, ARI8_SERVER)['status'])->toBe('accepted')
        ->and($api->mutations)->toBe([]);

    $api->cloudActionReadStatus = null;
    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $api->dnsDiscoveryStatus = 503;
    $job->handle($changes, $service);
    expect($changes->status($actor, ARI8_SERVER)['status'])->toBe('awaiting_coordination')
        ->and($service->status($actor, ARI8_SERVER))->toBeNull()
        ->and($api->mutations)->toBe([]);
    Log::shouldNotHaveReceived('error');

    $api->dnsDiscoveryStatus = null;
    $job->handle($changes, $service);
    expect($changes->status($actor, ARI8_SERVER)['status'])->toBe('completed')
        ->and($api->cloudPosts)->toBe(1)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir']);
});

it('does not duplicate destination reads or verification after the fresh preparation', function (): void {
    $root = ari8Ready();
    $actor = $root['user']->id;
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $plan = $service->prepare($actor, ARI8_SERVER);
    $before = Http::recorded()->count();

    expect($service->continueDns($actor, ARI8_SERVER, $plan['operationId'], preflightAlreadyVerified: true))->toBeTrue();
    $requests = Http::recorded()->slice($before)->map(static fn (array $pair): Request => $pair[0]);
    expect($requests->filter(static fn (Request $request): bool => $request->method() === 'GET'
        && str_contains($request->url(), 'api.cloudflare.com'))->count())->toBe(5)
        ->and($requests->filter(static fn (Request $request): bool => $request->method() === 'GET'
            && str_contains($request->url(), 'rw.ari8.test'))->count())->toBe(3)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir']);
});

it('yields only at a safe checkpoint when the execution budget is spent', function (): void {
    $root = ari8Ready();
    $actor = $root['user']->id;
    $api = ari8Provider();
    $service = app(CoordinateAdminArianetIpv4::class);
    $plan = $service->prepare($actor, ARI8_SERVER);

    expect($service->continueDns($actor, ARI8_SERVER, $plan['operationId'], stopBefore: microtime(true) - 1))->toBeFalse()
        ->and(array_column($service->status($actor, ARI8_SERVER)['steps'], 'state'))->toBe(['verified', 'ready'])
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE]);
    expect($service->continueDns($actor, ARI8_SERVER, $plan['operationId']))->toBeTrue()
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir'])
        ->and($service->status($actor, ARI8_SERVER)['stage'])->toBe('completed');
});

it('snapshots prior Node use before automatic coordination without counting the new allocation itself', function (): void {
    ['actor' => $actor, 'api' => $api, 'changes' => $changes, 'coordination' => $coordination,
        'job' => $job] = ari8Automatic();
    $registry = app(NetworkIpRegistry::class);
    $registry->release($registry->assign(ARI8_NEW, 'node_management', 'old-node'));
    $prior = $registry->nodeHistory(ARI8_NEW);

    $api->cloudIp = ARI8_NEW;
    $api->cloudActionStatus = 'success';
    $job->handle($changes, $coordination);

    $saved = $coordination->status($actor, ARI8_SERVER)['priorIpHistory'];
    // MySQL JSON objects normalize key order; compare every value strictly.
    expect($saved)->toBeArray()->and($prior)->toBeArray();
    ksort($saved);
    ksort($prior);
    expect($saved)->toBe($prior)
        ->and($registry->nodeHistory(ARI8_NEW)['count'])->toBe(2)
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE, 'dns:fr.coreflare.ir']);
});

it('reviews only the verified historical claim after a missing former server without replay or fabricated bank capture', function (): void {
    $root = ari8Ready();
    $api = ari8Provider();
    $api->failNode = true;
    $api->nodeWriteApplied = true;
    $actor = $root['user']->id;
    $service = app(CoordinateAdminArianetIpv4::class);
    $service->prepare($actor, ARI8_SERVER);
    expect(fn () => $service->continueDns($actor, ARI8_SERVER))->toThrow(RuntimeException::class, 'reconciliation');

    $api->cloudMissing = true;
    expect(fn () => $service->reconcile($actor, ARI8_SERVER))->toThrow(RuntimeException::class);
    $this->travel(11)->minutes();
    foreach ([503, 404] as $status) {
        $api->cloudServerReadStatus = $status;
        expect(fn () => $service->reconcile($actor, ARI8_SERVER))->toThrow(RuntimeException::class)
            ->and($service->status($actor, ARI8_SERVER)['steps'][0]['state'])->toBe('uncertain');
    }
    $api->cloudServerReadStatus = null;
    $api->node['address'] = ARI8_OLD;
    expect(fn () => $service->reconcile($actor, ARI8_SERVER))->toThrow(RuntimeException::class)
        ->and(fn () => ManageAdminArianetOperations::assertNoHostOperation(ARI8_NEW, verifiedServerId: ARI8_SERVER + 1))->toThrow(RuntimeException::class);

    $api->node['address'] = ARI8_NEW;
    expect($service->reconcile($actor, ARI8_SERVER))->toBeFalse()
        ->and($service->status($actor, ARI8_SERVER)['stage'])->toBe('historical_reviewed')
        ->and($service->status($actor, ARI8_SERVER)['steps'][0]['state'])->toBe('uncertain')
        ->and($service->status($actor, ARI8_SERVER)['lastFailure']['reason_code'])->toBe('provider_unavailable')
        ->and(app(NetworkIpRegistry::class)->findId(ARI8_NEW))->toBeNull()
        ->and(fn () => $service->continueDns($actor, ARI8_SERVER))->toThrow(RuntimeException::class)
        ->and(fn () => ManageAdminArianetOperations::assertNoHostOperation(ARI8_NEW))->toThrow(RuntimeException::class);

    $api->cloudMissing = false;
    expect(fn () => ManageAdminArianetOperations::assertNoHostOperation(ARI8_NEW, verifiedServerId: ARI8_SERVER + 1))->toThrow(RuntimeException::class)
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->not->toBeNull();
    $api->cloudMissing = true;
    ManageAdminArianetOperations::assertNoHostOperation(ARI8_NEW, verifiedServerId: ARI8_SERVER + 1);

    expect(DB::table('arianet_cloud_ipv4_changes')->value('status'))->toBe('superseded')
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('active_server_id'))->toBeNull()
        ->and($api->mutations)->toBe(['node:'.ARI8_NODE])
        ->and($api->cloudPosts)->toBe(0);
});
