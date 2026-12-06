<?php

declare(strict_types=1);

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use App\Interfaces\Telegram\Support\AdminArianetPurchaseUi;
use App\Interfaces\Telegram\Support\AdminNodeSetupUi;
use App\Jobs\InstallRemnawaveNode;
use App\Modules\Filtering\Application\ScanRegionalFiltering;
use App\Modules\Filtering\Application\StandbyIpv4Observation;
use App\Modules\Identity\Infrastructure\Models\TelegramAccount;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Provisioning\Application\ManageAdminArianetFloatingIps;
use App\Modules\Provisioning\Application\ManageAdminArianetOperations;
use App\Modules\Provisioning\Application\ManageNodeInstallation;
use App\Modules\Provisioning\Application\ManageSmartFloatingIpRotation;
use App\Modules\Provisioning\Application\NetworkIpRegistry;
use App\Modules\Provisioning\Application\ReadNetworkIpRegistry;
use App\Modules\Provisioning\Application\NodeReplacementPreflightFailed;
use App\Modules\Provisioning\Application\ReplaceAdminNode;
use App\Modules\Provisioning\Application\SmartFloatingIpRotationGuard;
use App\Modules\Provisioning\Infrastructure\NodeSetup\FloatingIpv4Guest;
use App\Modules\Provisioning\Jobs\ContinueSmartFloatingIpRotationJob;
use GuzzleHttp\Psr7\Request as NutgramRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Properties\ChatType;
use SergiX44\Nutgram\Telegram\Types\Chat\Chat;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use SergiX44\Nutgram\Telegram\Types\RichMessage\InputRichMessage;
use SergiX44\Nutgram\Telegram\Types\User\User as TelegramUser;
use SergiX44\Nutgram\Testing\FakeNutgram;

uses(RefreshDatabase::class);

/** @param callable(string):mixed $callback */
function nw05WithFakeSsh(string $output, callable $callback): mixed
{
    $directory = sys_get_temp_dir().'/nw05-fake-ssh-'.bin2hex(random_bytes(6));
    if (! mkdir($directory, 0700, true)) {
        throw new RuntimeException('Could not create fake SSH directory.');
    }
    $capture = $directory.'/stdin';
    $binary = $directory.'/ssh';
    $script = "#!/bin/sh\n/bin/cat > ".escapeshellarg($capture)."\nprintf '%s\\n' ".escapeshellarg($output)."\n";
    if (file_put_contents($binary, $script) === false || ! chmod($binary, 0700)) {
        throw new RuntimeException('Could not create fake SSH executable.');
    }

    $originalPath = getenv('PATH') ?: '/usr/bin:/bin';
    $serverPath = $_SERVER['PATH'] ?? null;
    $envPath = $_ENV['PATH'] ?? null;
    $path = $directory.PATH_SEPARATOR.$originalPath;
    putenv('PATH='.$path);
    $_SERVER['PATH'] = $path;
    $_ENV['PATH'] = $path;

    try {
        return $callback($capture);
    } finally {
        putenv('PATH='.$originalPath);
        if ($serverPath === null) {
            unset($_SERVER['PATH']);
        } else {
            $_SERVER['PATH'] = $serverPath;
        }
        if ($envPath === null) {
            unset($_ENV['PATH']);
        } else {
            $_ENV['PATH'] = $envPath;
        }
        @unlink($capture);
        @unlink($binary);
        @rmdir($directory);
    }
}

const NW05_NODE = '550e8400-e29b-41d4-a716-446655440051';
const NW05_OTHER_NODE = '550e8400-e29b-41d4-a716-446655440052';
const NW05_PROFILE = '550e8400-e29b-41d4-a716-446655440053';
const NW05_INBOUND = '550e8400-e29b-41d4-a716-446655440054';
const NW05_HOST_REALITY = '550e8400-e29b-41d4-a716-446655440055';
const NW05_HOST_XHTTP = '550e8400-e29b-41d4-a716-446655440056';
const NW05_HOST_OTHER = '550e8400-e29b-41d4-a716-446655440057';
const NW05_HOST_PEER = '550e8400-e29b-41d4-a716-446655440058';
const NW05_ZONE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const NW05_RECORD_NODE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const NW05_RECORD_XHTTP = 'cccccccccccccccccccccccccccccccc';
const NW05_RECORD_PEER = 'dddddddddddddddddddddddddddddddd';
const NW05_RECORD_PEER_HOST = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';
const NW05_OLD_IP = '8.8.4.4';
const NW05_NEW_IP = '1.1.1.1';

/** @return array{actor:User,id:string} */
function nw05ReplacementReady(bool $directIpNode = false): array
{
    config()->set('super_admin.telegram_ids', ['985501', '985502']);
    config()->set('services.remnawave.url', 'https://rw.nw05.test');
    config()->set('services.remnawave.token', 'nw05-test-token');
    config()->set('services.remnawave.timeout', 15);
    config()->set('services.remnawave.writes_enabled', true);
    config()->set('services.remnawave.node_ssh_setup_enabled', true);
    config()->set('services.remnawave.node_ssh_install_enabled', true);
    config()->set('services.cloudflare.token', 'nw05-cloudflare-token');
    config()->set('services.cloudflare.allowed_zones', 'coreflare.ir');
    config()->set('services.cloudflare.dns_writes_enabled', true);
    Http::preventStrayRequests();

    $actor = User::factory()->create();
    $actor->syncRoles(['super-admin']);
    TelegramAccount::query()->create(['user_id' => $actor->id, 'telegram_user_id' => 985501]);
    $id = str_repeat('d', 32);
    $target = [
        'uuid' => NW05_NODE,
        'name' => 'Germany',
        'address' => $directIpNode ? NW05_OLD_IP : 'fr.coreflare.ir',
        'port' => 2222,
        'connected' => true,
        'disabled' => false,
        'profileUuid' => NW05_PROFILE,
        'inboundUuids' => [NW05_INBOUND],
    ];
    Cache::put('nw02:status:'.$id, [
        'owner' => $actor->id,
        'ip' => NW05_NEW_IP,
        'name' => 'Germany',
        'profileUuid' => NW05_PROFILE,
        'inboundUuid' => NW05_INBOUND,
        'state' => 'running',
        'replacement' => $target,
    ], now()->addHours(3));
    Cache::put('nw02:last:'.$actor->id, $id, now()->addHours(3));

    return compact('actor', 'id');
}

/** @return object{node:array<string,mixed>,nodes:list<array<string,mixed>>,hosts:list<array<string,mixed>>,records:array<string,array<string,mixed>>} */
function nw05ReplacementApi(
    bool $sharedHost = false,
    bool $mismatchedDns = false,
    bool $failDnsWrite = false,
    bool $emptyMembership = false,
    bool $sharedHostname = false,
    bool $directIpNode = false,
    bool $nodeConnected = true,
    bool $sharedNodeManagementHostname = false,
    bool $peerNodeLegacyHost = false,
    bool $peerNodeDirectIpLegacyHost = false,
    bool $peerNodeDifferentHostnameLegacyHost = false,
    ?Closure $beforeMutation = null,
    bool $failNodeWrite = false,
    bool $applyFailedNodeWrite = false,
    ?Closure $cloud = null,
    ?Closure $regional = null,
): object {
    $node = [
        'uuid' => NW05_NODE,
        'name' => 'Germany',
        'address' => $directIpNode ? NW05_OLD_IP : 'fr.coreflare.ir',
        'port' => 2222,
        'isConnected' => $nodeConnected,
        'isDisabled' => false,
        'configProfile' => [
            'activeConfigProfileUuid' => NW05_PROFILE,
            'activeInbounds' => [[
                'uuid' => NW05_INBOUND,
                'profileUuid' => NW05_PROFILE,
                'tag' => 'VLESS REALITY',
                'type' => 'VLESS',
                'network' => 'tcp',
                'security' => 'reality',
                'port' => 443,
                'rawInbound' => null,
            ]],
        ],
    ];

    $hostNodes = $sharedHost ? [NW05_NODE, NW05_OTHER_NODE] : ($emptyMembership ? [] : [NW05_NODE]);
    $hosts = [
        [
            'uuid' => NW05_HOST_REALITY,
            'remark' => 'Germany-REALITY',
            'address' => $directIpNode ? NW05_OLD_IP : 'fr.coreflare.ir',
            'port' => 443,
            'isDisabled' => false,
            'inbound' => ['configProfileUuid' => NW05_PROFILE, 'configProfileInboundUuid' => NW05_INBOUND],
            'nodes' => $hostNodes,
        ],
        [
            'uuid' => NW05_HOST_XHTTP,
            'remark' => 'Germany-XHTTP',
            'address' => 'xhttp.coreflare.ir',
            'port' => 8443,
            'isDisabled' => false,
            'inbound' => ['configProfileUuid' => NW05_PROFILE, 'configProfileInboundUuid' => NW05_INBOUND],
            'nodes' => $hostNodes,
        ],
    ];
    if ($sharedHostname) {
        $hosts[] = [
            'uuid' => NW05_HOST_OTHER,
            'remark' => 'Other-Node-Host',
            'address' => $directIpNode ? 'xhttp.coreflare.ir' : 'fr.coreflare.ir',
            'port' => 10443,
            'isDisabled' => false,
            'inbound' => ['configProfileUuid' => NW05_PROFILE, 'configProfileInboundUuid' => NW05_INBOUND],
            'nodes' => [NW05_OTHER_NODE],
        ];
    }
    if ($peerNodeLegacyHost || $peerNodeDirectIpLegacyHost || $peerNodeDifferentHostnameLegacyHost) {
        $hosts[] = [
            'uuid' => NW05_HOST_PEER,
            'remark' => 'AMTURK-SS',
            'address' => $peerNodeDifferentHostnameLegacyHost ? 'peer-host.coreflare.ir' : 'nl01.coreflare.ir',
            'port' => 1234,
            'isDisabled' => false,
            'inbound' => ['configProfileUuid' => NW05_PROFILE, 'configProfileInboundUuid' => NW05_INBOUND],
            'nodes' => [],
        ];
    }

    $records = [
        NW05_RECORD_NODE => [
            'id' => NW05_RECORD_NODE, 'name' => 'fr.coreflare.ir', 'type' => 'A',
            'content' => NW05_OLD_IP, 'proxied' => false, 'proxiable' => true,
            'modified_on' => '2026-11-17T08:00:00.000Z',
        ],
        NW05_RECORD_XHTTP => [
            'id' => NW05_RECORD_XHTTP, 'name' => 'xhttp.coreflare.ir', 'type' => 'A',
            'content' => $mismatchedDns ? '9.9.9.9' : NW05_OLD_IP,
            'proxied' => true, 'proxiable' => true,
            'modified_on' => '2026-11-17T08:00:00.000Z',
        ],
    ];
    if ($peerNodeLegacyHost || $peerNodeDirectIpLegacyHost || $peerNodeDifferentHostnameLegacyHost) {
        $peerNodeHostname = 'nl01.coreflare.ir';
        $peerHostAddress = $peerNodeDifferentHostnameLegacyHost ? 'peer-host.coreflare.ir' : 'nl01.coreflare.ir';
        $records[NW05_RECORD_PEER] = [
            'id' => NW05_RECORD_PEER, 'name' => $peerNodeDifferentHostnameLegacyHost ? $peerNodeHostname : $peerHostAddress, 'type' => 'A',
            'content' => '130.94.2.7', 'proxied' => false, 'proxiable' => true,
            'modified_on' => '2026-11-17T08:00:00.000Z',
        ];
        if ($peerNodeDifferentHostnameLegacyHost) {
            $records[NW05_RECORD_PEER_HOST] = [
                'id' => NW05_RECORD_PEER_HOST, 'name' => $peerHostAddress, 'type' => 'A',
                'content' => '130.94.2.7', 'proxied' => false, 'proxiable' => true,
                'modified_on' => '2026-11-17T08:00:00.000Z',
            ];
        }
    }

    $nodes = [$node];
    if ($peerNodeLegacyHost || $peerNodeDirectIpLegacyHost || $peerNodeDifferentHostnameLegacyHost) {
        $nodes[] = [
            'uuid' => NW05_OTHER_NODE,
            'name' => 'AMTURK',
            'address' => $peerNodeDirectIpLegacyHost ? '130.94.2.7' : 'nl01.coreflare.ir',
            'port' => 2222,
            'isConnected' => true,
            'isDisabled' => false,
        ];
    }
    if ($sharedNodeManagementHostname) {
        $nodes[] = [
            'uuid' => NW05_OTHER_NODE,
            'name' => 'Other Node',
            'address' => 'fr.coreflare.ir',
            'port' => 2222,
            'isConnected' => true,
            'isDisabled' => false,
        ];
    }
    $shared = (object) ['node' => $node, 'nodes' => $nodes, 'hosts' => $hosts, 'records' => $records];

    Http::fake(static function (Request $request) use ($shared, $failDnsWrite, $beforeMutation, $failNodeWrite, $applyFailedNodeWrite, $cloud, $regional) {
        $url = $request->url();
        $method = $request->method();
        if ($method !== 'GET' && $beforeMutation !== null) {
            $beforeMutation($request);
        }
        if ($cloud !== null && str_starts_with($url, 'https://api.ariaservice.net/cloud/v1/')) {
            return $cloud($request);
        }
        if ($regional !== null && str_starts_with($url, 'https://check-host.net/')) {
            return $regional($request);
        }
        $rw = 'https://rw.nw05.test/api/';

        if ($method === 'GET' && $url === $rw.'nodes') {
            return Http::response(['response' => $shared->nodes], 200);
        }
        if ($method === 'GET' && $url === $rw.'nodes/'.NW05_NODE) {
            return Http::response(['response' => $shared->node], 200);
        }
        if ($method === 'GET' && $url === $rw.'nodes/'.NW05_OTHER_NODE) {
            $peer = collect($shared->nodes)->firstWhere('uuid', NW05_OTHER_NODE);

            return is_array($peer) ? Http::response(['response' => $peer]) : Http::response([], 404);
        }
        if ($method === 'GET' && $url === $rw.'config-profiles') {
            return Http::response(['response' => [
                'configProfiles' => [['uuid' => NW05_PROFILE, 'name' => 'Main']],
            ]], 200);
        }
        if ($method === 'GET' && $url === $rw.'config-profiles/'.NW05_PROFILE.'/inbounds') {
            return Http::response(['response' => [
                'inbounds' => [['uuid' => NW05_INBOUND, 'tag' => 'VLESS REALITY']],
            ]], 200);
        }
        if ($method === 'PATCH' && $url === $rw.'nodes') {
            if (! $failNodeWrite || $applyFailedNodeWrite) {
                $shared->node['address'] = $request['address'];
                $shared->nodes[0]['address'] = $request['address'];
            }

            return $failNodeWrite
                ? Http::response(['error' => 'uncertain Node update'], 503)
                : Http::response(['response' => ['uuid' => NW05_NODE]], 200);
        }
        if ($method === 'GET' && $url === $rw.'hosts') {
            return Http::response(['response' => $shared->hosts], 200);
        }
        if ($method === 'GET' && preg_match('~/hosts/([0-9a-f-]+)$~', $url, $matches) === 1) {
            $host = collect($shared->hosts)->firstWhere('uuid', $matches[1]);

            return is_array($host)
                ? Http::response(['response' => $host], 200)
                : Http::response(['error' => 'host not found'], 404);
        }
        if ($method === 'PATCH' && $url === $rw.'hosts') {
            foreach ($shared->hosts as $index => $host) {
                if ($host['uuid'] === $request['uuid']) {
                    $shared->hosts[$index]['address'] = $request['address'];
                }
            }

            return Http::response(['response' => ['uuid' => $request['uuid']]], 200);
        }

        $cf = 'https://api.cloudflare.com/client/v4';
        if ($method === 'GET' && str_starts_with($url, $cf.'/zones?')) {
            return Http::response([
                'success' => true,
                'result' => [['id' => NW05_ZONE, 'name' => 'coreflare.ir']],
                'result_info' => ['total_count' => 1],
            ], 200);
        }
        if ($method === 'GET' && str_contains($url, '/dns_records?')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            if (isset($query['content.exact']) || isset($query['content_exact'])) {
                $ip = $query['content.exact'] ?? $query['content_exact'];
                $matches = array_values(array_filter($shared->records, static fn (array $record): bool => $record['content'] === $ip));

                return Http::response(['success' => true, 'result' => $matches, 'result_info' => ['total_count' => count($matches)]]);
            }
            $hostname = $query['name'] ?? null;
            $record = collect($shared->records)->firstWhere('name', $hostname);

            return is_array($record)
                ? Http::response([
                    'success' => true,
                    'result' => [$record],
                    'result_info' => ['total_count' => 1],
                ], 200)
                : Http::response(['success' => false, 'result' => []], 404);
        }
        if ($method === 'GET' && str_ends_with($url, '/dns_records/'.NW05_RECORD_NODE)) {
            return Http::response(['success' => true, 'result' => $shared->records[NW05_RECORD_NODE]], 200);
        }
        if ($method === 'GET' && str_ends_with($url, '/dns_records/'.NW05_RECORD_XHTTP)) {
            return Http::response(['success' => true, 'result' => $shared->records[NW05_RECORD_XHTTP]], 200);
        }
        if (isset($shared->records[NW05_RECORD_PEER]) && str_ends_with($url, '/dns_records/'.NW05_RECORD_PEER)) {
            if ($method === 'PATCH') {
                $shared->records[NW05_RECORD_PEER]['content'] = $request['content'];
                $shared->records[NW05_RECORD_PEER]['proxied'] = $request['proxied'];
            }
            if (in_array($method, ['GET', 'PATCH'], true)) {
                return Http::response(['success' => true, 'result' => $shared->records[NW05_RECORD_PEER]]);
            }
        }
        if ($method === 'PATCH' && str_ends_with($url, '/dns_records/'.NW05_RECORD_NODE)) {
            if ($failDnsWrite) {
                return Http::response(['success' => false], 503);
            }
            $shared->records[NW05_RECORD_NODE]['content'] = $request['content'];
            $shared->records[NW05_RECORD_NODE]['proxied'] = $request['proxied'];

            return Http::response(['success' => true, 'result' => $shared->records[NW05_RECORD_NODE]], 200);
        }
        if ($method === 'PATCH' && str_ends_with($url, '/dns_records/'.NW05_RECORD_XHTTP)) {
            $shared->records[NW05_RECORD_XHTTP]['content'] = $request['content'];
            $shared->records[NW05_RECORD_XHTTP]['proxied'] = $request['proxied'];

            return Http::response(['success' => true, 'result' => $shared->records[NW05_RECORD_XHTTP]], 200);
        }

        return Http::response(['error' => 'unexpected NW-05 request'], 404);
    });

    return $shared;
}

function nw05MutationCount(): int
{
    return collect(Http::recorded())
        ->filter(static fn (array $pair): bool => $pair[0]->method() !== 'GET')
        ->count();
}

it('previews the existing Node and all unique Host domains without mutating providers', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();

    $review = app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']);

    expect($review['node']['uuid'])->toBe(NW05_NODE)
        ->and($review['nodeAddressMode'])->toBe('domain')
        ->and($review['nodeAddressTarget'])->toBe(NW05_NEW_IP)
        ->and($review['oldIp'])->toBe(NW05_OLD_IP)
        ->and($review['newIp'])->toBe(NW05_NEW_IP)
        ->and(array_column($review['dnsRecords'], 'hostname'))->toBe([
            'fr.coreflare.ir',
            'xhttp.coreflare.ir',
        ])
        ->and($review['dnsRecords'][0]['record']['proxied'])->toBeFalse()
        ->and($review['dnsRecords'][1]['record']['proxied'])->toBeTrue()
        ->and(nw05MutationCount())->toBe(0);
});

it('moves associated A records and converts the legacy Node address to IPv4 without changing identity', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi();
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);

    $action->apply($ready['actor']->id, $ready['id'], $review);
    $progress = $action->progress($ready['actor']->id, $ready['id']);

    expect($progress['stage'])->toBe('completed')
        ->and($progress['connected'])->toBeTrue()
        ->and(Cache::get('nw02:last:'.$ready['actor']->id))->toBeNull()
        ->and(Cache::get('nw02:status:'.$ready['id'])['state'])->toBe('running')
        ->and(Cache::get('nw05:state:'.$ready['id'])['stage'])->toBe('completed')
        ->and($api->node['uuid'])->toBe(NW05_NODE)
        ->and($api->node['address'])->toBe(NW05_NEW_IP)
        ->and($api->node['configProfile']['activeConfigProfileUuid'])->toBe(NW05_PROFILE)
        ->and($api->hosts[0]['address'])->toBe('fr.coreflare.ir')
        ->and($api->hosts[1]['address'])->toBe('xhttp.coreflare.ir')
        ->and($api->records[NW05_RECORD_NODE]['content'])->toBe(NW05_NEW_IP)
        ->and($api->records[NW05_RECORD_NODE]['proxied'])->toBeFalse()
        ->and($api->records[NW05_RECORD_XHTTP]['content'])->toBe(NW05_NEW_IP)
        ->and($api->records[NW05_RECORD_XHTTP]['proxied'])->toBeTrue()
        ->and(nw05MutationCount())->toBe(3);

    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), '/dns_records/'.NW05_RECORD_NODE));
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && str_contains($request->url(), '/dns_records/'.NW05_RECORD_XHTTP));
    Http::assertSent(static fn (Request $request): bool => $request->method() === 'PATCH'
        && $request->url() === 'https://rw.nw05.test/api/nodes'
        && $request->data() === ['uuid' => NW05_NODE, 'address' => NW05_NEW_IP]);
    $writes = collect(Http::recorded())->filter(static fn (array $pair): bool => $pair[0]->method() !== 'GET')->values();
    expect($writes->last()[0]->url())->toBe('https://rw.nw05.test/api/nodes');
    Http::assertNotSent(static fn (Request $request): bool => $request->method() !== 'GET'
        && str_contains($request->url(), 'rw.nw05.test/api/hosts'));
});

it('ignores live connection changes but preserves every confirmed replacement target', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi();
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);

    $api->node['isConnected'] = false;
    $action->apply($ready['actor']->id, $ready['id'], $review);

    expect($api->node['address'])->toBe(NW05_NEW_IP)
        ->and($action->progress($ready['actor']->id, $ready['id'])['connected'])->toBeFalse()
        ->and($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('completed')
        ->and(nw05MutationCount())->toBe(3);
});

it('ignores DNS revisions and harmless Node and Host metadata changes after preview', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi(peerNodeDirectIpLegacyHost: true);
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    $api->records[NW05_RECORD_NODE]['modified_on'] = '2026-11-18T08:00:00.000Z';
    $api->node['name'] = 'Germany renamed';
    $api->hosts[0]['remark'] = 'Renamed target';
    $api->hosts[2]['remark'] = 'Renamed unrelated Host';
    // Another Host on the same approved domain changes no DNS write target.
    $api->hosts[] = [...$api->hosts[0], 'uuid' => NW05_HOST_OTHER, 'remark' => 'Another related Host'];

    $action->apply($ready['actor']->id, $ready['id'], $review);

    expect($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('completed')
        ->and($api->node['name'])->toBe('Germany renamed')
        ->and($api->hosts[0]['remark'])->toBe('Renamed target')
        ->and($api->hosts[2]['remark'])->toBe('Renamed unrelated Host')
        ->and(nw05MutationCount())->toBe(3);
});

it('reports a changed confirmed target before any write with a fresh preview action', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi();
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    $api->records[NW05_RECORD_NODE]['proxied'] = true;
    $token = str_repeat('f', 32);
    $key = 'nw05:confirm:'.$ready['actor']->id;
    Cache::put($key, ['id' => $ready['id'], 'token' => $token, 'expected' => $review], now()->addMinutes(10));

    Log::spy();
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendMessage')->once()->andReturnUsing(function (...$arguments) use ($ready): null {
        expect($arguments[0])->toContain('انتقال شروع نشد');
        $keyboard = collect($arguments)->first(static fn (mixed $argument): bool => $argument instanceof InlineKeyboardMarkup);
        expect($keyboard)->toBeInstanceOf(InlineKeyboardMarkup::class);
        expect(json_encode($keyboard, JSON_THROW_ON_ERROR))
            ->toContain('nw5:resume:'.$ready['id'])
            ->not->toContain('nw5:apply:');

        return null;
    });

    app(AdminNodeSetupUi::class)->applyReplacement($bot, $token);

    Log::shouldHaveReceived('warning')->withArgs(static function (string $event, array $context): bool {
        return $event === 'NW-05 replacement application failed'
            && $context['phase'] === 'preflight'
            && ! array_key_exists('message', $context);
    })->once();
    expect(Cache::get($key))->toBeNull()
        ->and(nw05MutationCount())->toBe(0)
        ->and(Cache::get('nw05:state:'.$ready['id']))->toBeNull();
});

it('shows per-target partial results without another confirmation or a lasting IP reservation', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi(failDnsWrite: true);
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    Log::spy();
    $action->apply($ready['actor']->id, $ready['id'], $review);

    $progress = $action->progress($ready['actor']->id, $ready['id']);
    expect($progress['stage'])->toBe('partial')
        ->and($progress['nodeAddressStage'])->toBe('ready')
        ->and(array_column($progress['dnsRecords'], 'stage'))->toBe(['uncertain', 'ready'])
        ->and(nw05MutationCount())->toBe(1);

    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendRichMessage')->once()->andReturnUsing(function (...$arguments) use ($ready): null {
        $rich = collect($arguments)->first(static fn (mixed $argument): bool => $argument instanceof InputRichMessage);
        $keyboard = collect($arguments)->first(static fn (mixed $argument): bool => $argument instanceof InlineKeyboardMarkup);
        expect($rich->html)->toContain('انتقال کامل تأیید نشد', 'fr.coreflare.ir', 'تأیید نشد', 'اجرا نشد');
        expect(json_encode($keyboard, JSON_THROW_ON_ERROR))->toContain('nw5:reconcile:'.$ready['id'])
            ->not->toContain('nw5:accept:');

        return null;
    });
    app(AdminNodeSetupUi::class)->replacementOverview($bot, $ready['id']);
    ManageAdminArianetOperations::assertHostAvailable(NW05_OLD_IP);
    ManageAdminArianetOperations::assertHostAvailable(NW05_NEW_IP);
    Log::shouldHaveReceived('error')->once()->withArgs(static function (string $event, array $context): bool {
        return $event === 'denagate.operation.node_replacement'
            && $context['stage'] === 'dns_update'
            && in_array($context['target_id'], [NW05_RECORD_NODE, NW05_RECORD_XHTTP], true);
    });
    Log::shouldHaveReceived('error')->once();
});

it('requires a new confirmation after the registration-only release', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    unset($review['nodeAddressTarget']);

    expect(fn () => $action->apply($ready['actor']->id, $ready['id'], $review))
        ->toThrow(RuntimeException::class, 'inventory changed');
    expect(nw05MutationCount())->toBe(0);
});

it('reconciles an uncertain Node PATCH with GET only and never retries it', function (bool $applied): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi(failNodeWrite: true, applyFailedNodeWrite: $applied);
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);

    $action->apply($ready['actor']->id, $ready['id'], $review);
    expect($action->progress($ready['actor']->id, $ready['id']))->toMatchArray([
        'stage' => 'partial', 'nodeAddressStage' => 'uncertain',
        'nodeAddress' => $applied ? NW05_NEW_IP : 'fr.coreflare.ir',
    ]);
    expect(fn () => $action->apply($ready['actor']->id, $ready['id'], $review))
        ->toThrow(RuntimeException::class);

    expect(app(NetworkIpRegistry::class)->findId(NW05_NEW_IP))->toBeNull();
    $action->reconcile($ready['actor']->id, $ready['id']);
    expect(app(NetworkIpRegistry::class)->findId(NW05_NEW_IP) !== null)->toBe($applied);
    expect($action->progress($ready['actor']->id, $ready['id']))->toMatchArray([
        'stage' => $applied ? 'completed' : 'partial',
        'nodeAddressStage' => $applied ? 'verified' : 'unverified',
        'nodeAddress' => $applied ? NW05_NEW_IP : 'fr.coreflare.ir',
    ]);
    expect($api->node['address'])->toBe($applied ? NW05_NEW_IP : 'fr.coreflare.ir')
        ->and(nw05MutationCount())->toBe(3);
})->with([true, false]);

it('retains the original confirmation policy for already-started domain-only operations without new writes', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi();
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    $action->apply($ready['actor']->id, $ready['id'], $review);
    $key = 'nw05:state:'.$ready['id'];
    $state = Cache::get($key);
    unset($state['nodeAddressTarget'], $state['simple']);
    $state['hostInventory'] = $review['hostInventory'];
    $state['hosts'] = $review['hosts'];
    $state['nodeAddressStage'] = 'skipped';
    $state['stage'] = 'applying';
    $api->node['address'] = 'fr.coreflare.ir';
    $api->nodes[0]['address'] = 'fr.coreflare.ir';
    Cache::put($key, $state, now()->addHours(3));

    $before = nw05MutationCount();
    $action->reconcile($ready['actor']->id, $ready['id']);
    $action->acceptClientTest($ready['actor']->id, $ready['id']);
    expect($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('completed')
        ->and($api->node['address'])->toBe('fr.coreflare.ir')
        ->and(nw05MutationCount())->toBe($before);
});

it('keeps already-completed results independent of later Node status changes', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi();
    $action = app(ReplaceAdminNode::class);
    $action->apply($ready['actor']->id, $ready['id'], $action->preview($ready['actor']->id, $ready['id']));
    $api->node['address'] = 'fr.coreflare.ir';

    expect($action->progress($ready['actor']->id, $ready['id']))->toMatchArray([
        'stage' => 'completed', 'nodeAddress' => 'fr.coreflare.ir',
    ]);
    expect(nw05MutationCount())->toBe(3);
});

it('retains the legacy client acceptance check for an older checkpoint with changed DNS', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi();
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);

    $action->apply($ready['actor']->id, $ready['id'], $review);
    $key = 'nw05:state:'.$ready['id'];
    $state = Cache::get($key);
    unset($state['simple']);
    $state['stage'] = 'awaiting_client_test';
    $state['hostInventory'] = $review['hostInventory'];
    Cache::put($key, $state, now()->addHours(3));
    $api->records[NW05_RECORD_XHTTP]['content'] = NW05_OLD_IP;

    expect(fn () => $action->acceptClientTest($ready['actor']->id, $ready['id']))
        ->toThrow(RuntimeException::class);
    expect($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('awaiting_client_test');
});

it('preserves a newer recent setup when an older NW-05 replacement is completed', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    $newerId = str_repeat('e', 32);
    Cache::put('nw02:last:'.$ready['actor']->id, $newerId, now()->addHours(3));
    $action->apply($ready['actor']->id, $ready['id'], $review);

    expect(Cache::get('nw02:last:'.$ready['actor']->id))->toBe($newerId)
        ->and(Cache::get('nw05:state:'.$ready['id'])['stage'])->toBe('completed');
});

it('completes NW-05 even after the recent bookmark and installation checkpoint expired', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    $action->apply($ready['actor']->id, $ready['id'], $review);

    Cache::forget('nw02:last:'.$ready['actor']->id);
    Cache::forget('nw02:status:'.$ready['id']);

    $action->reconcile($ready['actor']->id, $ready['id']);

    expect($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('completed')
        ->and(Cache::get('nw02:last:'.$ready['actor']->id))->toBeNull();
});

it('hides a legacy completed NW-05 bookmark only when completion belongs to its operator', function (): void {
    $ready = nw05ReplacementReady();
    $key = 'nw05:state:'.$ready['id'];
    $bookmark = 'nw02:last:'.$ready['actor']->id;
    $manager = app(ManageNodeInstallation::class);

    Cache::put($key, ['owner' => $ready['actor']->id + 1, 'stage' => 'completed'], now()->addHours(3));
    expect($manager->recent($ready['actor']->id))->toBe($ready['id']);

    Cache::put($key, ['owner' => $ready['actor']->id, 'stage' => 'awaiting_client_test'], now()->addHours(3));
    expect($manager->recent($ready['actor']->id))->toBe($ready['id']);

    Cache::put($key, ['owner' => $ready['actor']->id, 'stage' => 'completed'], now()->addHours(3));
    expect($manager->recent($ready['actor']->id))->toBeNull()
        ->and(Cache::get($bookmark))->toBeNull()
        ->and(Cache::get('nw02:status:'.$ready['id'])['state'])->toBe('running')
        ->and(Cache::get($key)['stage'])->toBe('completed');
});

it('refuses shared Hosts before any provider write', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi(sharedHost: true);

    expect(fn () => app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']))
        ->toThrow(RuntimeException::class);
    expect(nw05MutationCount())->toBe(0);
});

it('refuses a Host DNS record that does not point to the current Node IP', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi(mismatchedDns: true);

    expect(fn () => app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']))
        ->toThrow(RuntimeException::class);
    expect(nw05MutationCount())->toBe(0);
});

it('never repeats an uncertain Cloudflare write and only reconciles with GET', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi(failDnsWrite: true);
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);

    $action->apply($ready['actor']->id, $ready['id'], $review);
    $action->reconcile($ready['actor']->id, $ready['id']);
    expect($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('partial');

    $writes = collect(Http::recorded())->filter(
        static fn (array $pair): bool => $pair[0]->method() === 'PATCH',
    );
    expect($writes)->toHaveCount(1);
});

it('uses inbound and current-address evidence for legacy Hosts with empty Node membership', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi(emptyMembership: true);

    $review = app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']);

    expect(array_column($review['hosts'], 'uuid'))->toBe([NW05_HOST_REALITY, NW05_HOST_XHTTP])
        ->and($review['hosts'][0]['nodes'])->toBe([])
        ->and($review['hosts'][0]['association'])->toBe('inbound_address')
        ->and(nw05MutationCount())->toBe(0);
});

it('excludes a legacy Host whose hostname is another Node management endpoint', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi(emptyMembership: true, peerNodeLegacyHost: true);

    $review = app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']);

    expect(array_column($review['hosts'], 'uuid'))->toBe([NW05_HOST_REALITY, NW05_HOST_XHTTP])
        ->and(array_column($review['dnsRecords'], 'hostname'))->toBe([
            'fr.coreflare.ir',
            'xhttp.coreflare.ir',
        ])
        ->and($api->records[NW05_RECORD_PEER]['content'])->toBe('130.94.2.7')
        ->and(nw05MutationCount())->toBe(0);
});

it('excludes a legacy Host whose DNS resolves to another Node direct management IP', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi(emptyMembership: true, peerNodeDirectIpLegacyHost: true);

    $review = app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']);

    expect(array_column($review['hosts'], 'uuid'))->toBe([NW05_HOST_REALITY, NW05_HOST_XHTTP])
        ->and(array_column($review['dnsRecords'], 'hostname'))->toBe([
            'fr.coreflare.ir',
            'xhttp.coreflare.ir',
        ])
        ->and($api->records[NW05_RECORD_PEER]['content'])->toBe('130.94.2.7')
        ->and(nw05MutationCount())->toBe(0);
});

it('excludes a legacy Host when different Cloudflare hostnames resolve to the same peer Node IP', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi(emptyMembership: true, peerNodeDifferentHostnameLegacyHost: true);

    $review = app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']);

    expect(array_column($review['hosts'], 'uuid'))->toBe([NW05_HOST_REALITY, NW05_HOST_XHTTP])
        ->and(array_column($review['dnsRecords'], 'hostname'))->toBe([
            'fr.coreflare.ir',
            'xhttp.coreflare.ir',
        ])
        ->and($api->records[NW05_RECORD_PEER]['content'])->toBe('130.94.2.7')
        ->and($api->records[NW05_RECORD_PEER_HOST]['content'])->toBe('130.94.2.7')
        ->and(nw05MutationCount())->toBe(0);
});

it('fails closed when a peer Node management hostname cannot be verified', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi(emptyMembership: true, peerNodeLegacyHost: true);
    unset($api->records[NW05_RECORD_PEER]);

    expect(fn () => app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']))
        ->toThrow(RuntimeException::class);
    expect(nw05MutationCount())->toBe(0);
});

it('rejects a replacement IP already used by another Node DNS hostname', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi(emptyMembership: true, peerNodeLegacyHost: true);
    $api->records[NW05_RECORD_PEER]['content'] = NW05_NEW_IP;

    expect(fn () => app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']))
        ->toThrow(RuntimeException::class);
    expect(nw05MutationCount())->toBe(0);
});

it('fails closed when a legacy Host matches the active profile and inbound but its DNS target differs', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi(emptyMembership: true, mismatchedDns: true);

    expect(fn () => app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']))
        ->toThrow(RuntimeException::class);
    expect(nw05MutationCount())->toBe(0);
});

it('fails closed when a legacy Host has incomplete profile or inbound association evidence', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi(emptyMembership: true);
    $api->hosts[1]['inbound']['configProfileInboundUuid'] = null;

    expect(fn () => app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']))
        ->toThrow(RuntimeException::class);
    expect(nw05MutationCount())->toBe(0);
});

it('rejects a replacement IP already assigned to another Node before any provider write', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi();
    $api->nodes[] = [
        'uuid' => NW05_OTHER_NODE,
        'name' => 'Other Node',
        'address' => NW05_NEW_IP,
        'port' => 2222,
        'isConnected' => false,
        'isDisabled' => true,
    ];

    expect(fn () => app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']))
        ->toThrow(RuntimeException::class);
    expect(nw05MutationCount())->toBe(0);
});

it('rejects a hostname consumed by a different Node before any provider write', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi(sharedHostname: true);

    expect(fn () => app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']))
        ->toThrow(RuntimeException::class);
    expect(nw05MutationCount())->toBe(0);
});

it('rejects a newly shared target Host before the first write', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi();
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    $api->hosts[0]['nodes'] = [NW05_NODE, NW05_OTHER_NODE];

    expect(fn () => $action->apply($ready['actor']->id, $ready['id'], $review))
        ->toThrow(RuntimeException::class);
    expect(nw05MutationCount())->toBe(0);
});

it('moves direct-IP Hosts and the Node address last while preserving the Node and Host UUIDs', function (): void {
    $ready = nw05ReplacementReady(directIpNode: true);
    $api = nw05ReplacementApi(directIpNode: true);
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);

    $action->apply($ready['actor']->id, $ready['id'], $review);
    $progress = $action->progress($ready['actor']->id, $ready['id']);

    expect($progress['stage'])->toBe('completed')
        ->and($api->node['uuid'])->toBe(NW05_NODE)
        ->and($api->node['address'])->toBe(NW05_NEW_IP)
        ->and($api->hosts[0]['uuid'])->toBe(NW05_HOST_REALITY)
        ->and($api->hosts[0]['address'])->toBe(NW05_NEW_IP)
        ->and($api->records[NW05_RECORD_XHTTP]['content'])->toBe(NW05_NEW_IP)
        ->and($api->records[NW05_RECORD_XHTTP]['proxied'])->toBeTrue()
        ->and(nw05MutationCount())->toBe(3);

    expect($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('completed');

    $writes = collect(Http::recorded())->filter(
        static fn (array $pair): bool => $pair[0]->method() !== 'GET',
    )->values();
    expect($writes->last()[0]->url())->toBe('https://rw.nw05.test/api/nodes');
});

it('preserves existing Host remarks longer than the new-Host limit during address-only replacement', function (): void {
    $ready = nw05ReplacementReady(directIpNode: true);
    $api = nw05ReplacementApi(directIpNode: true);
    $remark = str_repeat('R', 41);
    $api->hosts[0]['remark'] = $remark;

    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    $action->apply($ready['actor']->id, $ready['id'], $review);

    expect($api->hosts[0]['remark'])->toBe($remark)
        ->and($api->hosts[0]['address'])->toBe(NW05_NEW_IP)
        ->and($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('completed');
});

it('ends the replacement even when Remnawave has not yet reported a connection', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi(nodeConnected: false);
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);

    $action->apply($ready['actor']->id, $ready['id'], $review);
    expect($action->progress($ready['actor']->id, $ready['id']))->toMatchArray([
        'stage' => 'completed',
        'connected' => false,
    ]);
    expect(Cache::get('nw02:last:'.$ready['actor']->id))->toBeNull()
        ->and(nw05MutationCount())->toBe(3);
});

it('renders the replacement confirmation Rich-first and keeps an equivalent escaped HTML fallback', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();
    $keyboard = null;
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendRichMessage')->once()->andReturnUsing(function (...$arguments) use (&$keyboard): void {
        foreach ($arguments as $argument) {
            if ($argument instanceof InputRichMessage) {
                expect($argument->is_rtl)->toBeTrue()
                    ->and($argument->html)->toContain('<table bordered striped compact>')
                    ->toContain('fr.coreflare.ir', 'آدرس مدیریتی جدید', '1.1.1.1', 'DNS Only', 'Hostهای حفظ‌شده', 'Germany-REALITY', 'fr.coreflare.ir:443', 'Germany-XHTTP', 'xhttp.coreflare.ir:8443');
            }
            if ($argument instanceof InlineKeyboardMarkup) {
                $keyboard = $argument;
            }
        }
        throw new TelegramException('Bad Request: rich messages unavailable', 400);
    });
    $bot->shouldReceive('sendMessage')->once()->andReturnUsing(function (...$arguments) use (&$keyboard): null {
        $text = $arguments[0];
        expect($text)->toContain('8.8.4.4', '1.1.1.1', 'fr.coreflare.ir')
            ->and($text)->toContain('<code>')
            ->and(in_array('HTML', $arguments, true))->toBeTrue();
        expect($keyboard)->toBeInstanceOf(InlineKeyboardMarkup::class)
            ->and(json_encode($keyboard, JSON_THROW_ON_ERROR))->toContain('nw5:apply:');

        return null;
    });

    app(AdminNodeSetupUi::class)->prepareReplacement($bot, $ready['id']);
    expect(nw05MutationCount())->toBe(0);
});

it('renders replacement progress as an RTL Rich screen and labels the panel connection as informational', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();
    Cache::put('nw05:state:'.$ready['id'], [
        'owner' => $ready['actor']->id,
        'node' => [
            'uuid' => NW05_NODE,
            'name' => 'Germany',
            'address' => 'fr.coreflare.ir',
            'port' => 2222,
            'connected' => true,
            'disabled' => false,
            'profileUuid' => NW05_PROFILE,
            'inboundUuids' => [NW05_INBOUND],
        ],
        'oldIp' => NW05_OLD_IP,
        'newIp' => NW05_NEW_IP,
        'nodeAddressMode' => 'domain',
        'nodeAddressStage' => 'skipped',
        'dnsRecords' => [['hostname' => 'fr.coreflare.ir', 'stage' => 'verified']],
        'directHosts' => [],
        'stage' => 'awaiting_client_test',
    ], now()->addHours(3));

    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendRichMessage')->once()->andReturnUsing(function (...$arguments): null {
        foreach ($arguments as $argument) {
            if ($argument instanceof InputRichMessage) {
                expect($argument->is_rtl)->toBeTrue()
                    ->and($argument->html)->toContain('وضعیت جایگزینی سرور')
                    ->toContain('متصل · تست کاربران لازم است')
                    ->toContain('تغییر DNS به IP جدید');
            }
        }

        return null;
    });

    app(AdminNodeSetupUi::class)->replacementOverview($bot, $ready['id']);
});

it('acknowledges replacement callbacks before provider writes and isolates final Telegram delivery failures', function (): void {
    $ready = nw05ReplacementReady();
    $acknowledged = false;
    $api = nw05ReplacementApi(beforeMutation: static function (Request $request) use (&$acknowledged): void {
        expect($acknowledged)->toBeTrue();
    });
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    $token = str_repeat('f', 32);
    Cache::put('nw05:confirm:'.$ready['actor']->id, [
        'id' => $ready['id'],
        'token' => $token,
        'expected' => $review,
    ], now()->addMinutes(10));

    $sentText = '';
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(true);
    $bot->shouldReceive('answerCallbackQuery')->once()->andReturnUsing(static function () use (&$acknowledged): null {
        $acknowledged = true;

        return null;
    });
    $bot->shouldReceive('callbackQuery')->andReturn(null);
    $bot->shouldReceive('editMessageText')->twice()->andReturnUsing(static function (...$arguments): never {
        $rich = collect($arguments)->contains(static fn (mixed $argument): bool => $argument instanceof InputRichMessage);

        throw new TelegramException(
            $rich ? 'Bad Request: rich messages unavailable' : 'Bad Request: message to edit not found',
            400,
        );
    });
    $bot->shouldReceive('sendMessage')->once()->andReturnUsing(static function (...$arguments) use (&$sentText): never {
        $sentText = (string) ($arguments[0] ?? '');
        throw new TelegramException('Forbidden: bot was blocked by the user', 403);
    });

    app(AdminNodeSetupUi::class)->applyReplacement($bot, $token);

    expect($acknowledged)->toBeTrue()
        ->and($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('completed')
        ->and($api->records[NW05_RECORD_NODE]['content'])->toBe(NW05_NEW_IP)
        ->and($api->records[NW05_RECORD_XHTTP]['content'])->toBe(NW05_NEW_IP)
        ->and(nw05MutationCount())->toBe(3)
        ->and(Cache::get('nw05:confirm:'.$ready['actor']->id))->toBeNull()
        ->and($sentText)->toContain('جایگزینی سرور')
        ->and($sentText)->not->toContain('نتیجه انتقال مشخص نیست');
});

it('does not send a duplicate native page after an ambiguous Rich transport failure', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();

    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendRichMessage')->once()->andThrow(
        new TelegramException('Internal Server Error: temporary Telegram failure', 500),
    );
    $bot->shouldNotReceive('sendMessage');

    app(AdminNodeSetupUi::class)->prepareReplacement($bot, $ready['id']);

    expect(Cache::get('nw05:confirm:'.$ready['actor']->id))->toBeArray()
        ->and(nw05MutationCount())->toBe(0);
});

it('rejects a management hostname already used by another Node even without a matching Host', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi(sharedNodeManagementHostname: true);

    expect(fn () => app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']))
        ->toThrow(RuntimeException::class);
    expect(nw05MutationCount())->toBe(0);
});

it('renders the pre-install replacement review Rich-first with preserved fallback actions', function (): void {
    $keyboard = null;
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendRichMessage')->once()->andReturnUsing(function (...$arguments) use (&$keyboard): null {
        foreach ($arguments as $argument) {
            if ($argument instanceof InputRichMessage) {
                expect($argument->is_rtl)->toBeTrue()
                    ->and($argument->html)->toContain('بازبینی جایگزینی سرور')
                    ->toContain('fr.coreflare.ir', '1.1.1.1', 'Germany', 'VLESS');
            }
            if ($argument instanceof InlineKeyboardMarkup) {
                $keyboard = $argument;
            }
        }

        return null;
    });
    $draft = [
        'replacement' => [
            'uuid' => NW05_NODE,
            'address' => 'fr.coreflare.ir',
            'inboundUuids' => [NW05_INBOUND],
        ],
        'name' => 'Germany',
        'ip' => NW05_NEW_IP,
        'port' => 22,
        'profile' => ['name' => 'VLESS'],
        'token' => 'aabbccdd',
    ];
    $ui = app(AdminNodeSetupUi::class);
    $method = new ReflectionMethod($ui, 'previewPrompt');
    $method->invoke($ui, $bot, $draft);

    expect($keyboard)->toBeInstanceOf(InlineKeyboardMarkup::class)
        ->and(json_encode($keyboard, JSON_THROW_ON_ERROR))->toContain('nw1:scan:aabbccdd');
});

it('canonicalizes legacy DNS checkpoint hostnames and preserves the Host domain during IPv4 cutover', function (): void {
    $ready = nw05ReplacementReady();
    $status = Cache::get('nw02:status:'.$ready['id']);
    $status['replacement']['address'] = 'FR.coreflare.ir';
    Cache::put('nw02:status:'.$ready['id'], $status, now()->addHours(3));

    $api = nw05ReplacementApi();
    $api->node['address'] = 'FR.coreflare.ir';
    $api->hosts[0]['address'] = 'FR.coreflare.ir';
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);

    expect($review['node']['address'])->toBe('FR.coreflare.ir')
        ->and(array_column($review['dnsRecords'], 'hostname'))->toBe(['fr.coreflare.ir', 'xhttp.coreflare.ir']);

    $action->apply($ready['actor']->id, $ready['id'], $review);

    expect($api->node['address'])->toBe(NW05_NEW_IP)
        ->and($api->hosts[0]['address'])->toBe('FR.coreflare.ir')
        ->and($api->records[NW05_RECORD_NODE]['name'])->toBe('fr.coreflare.ir')
        ->and($api->records[NW05_RECORD_NODE]['content'])->toBe(NW05_NEW_IP)
        ->and($api->records[NW05_RECORD_XHTTP]['content'])->toBe(NW05_NEW_IP);
});

it('accepts an IP-only replacement for an existing Node name containing a pipe', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi();
    $api->node['name'] = 'Netherlands | AMSTERDAM';
    $api->nodes[0]['name'] = 'Netherlands | AMSTERDAM';
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendMessage')->andReturnNull();

    $ui = app(AdminNodeSetupUi::class);
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$ready['actor']->id);
    $ui->beginReplacement($bot, NW05_NODE);
    $ui->beginInstallReplacement($bot, NW05_NODE);

    $initial = Cache::get($key);
    expect($initial)->toBeArray()
        ->and($initial['stage'])->toBe('ip')
        ->and($initial['name'])->toBe('Netherlands | AMSTERDAM')
        ->and($initial['replacement']['uuid'])->toBe(NW05_NODE);

    // Invalid and composite values cannot advance the IP-only stage.
    expect($ui->text($bot, '127.0.0.1'))->toBeTrue();
    expect(Cache::get($key)['stage'])->toBe('ip');
    expect($ui->text($bot, 'Other | '.NW05_NEW_IP))->toBeTrue();
    expect(Cache::get($key)['stage'])->toBe('ip');

    expect($ui->text($bot, NW05_NEW_IP))->toBeTrue();
    $draft = Cache::get($key);
    expect($draft['stage'])->toBe('port')
        ->and($draft['ip'])->toBe(NW05_NEW_IP)
        ->and($draft['name'])->toBe('Netherlands | AMSTERDAM')
        ->and($draft['replacement'])->toBe($initial['replacement'])
        ->and($draft['profile'])->toBe($initial['profile'])
        ->and($draft['activeInbounds'])->toBe($initial['activeInbounds']);

    // Rewinding to the IP stage must preserve the original name too.
    $ui->stepBack($bot);
    expect(Cache::get($key)['stage'])->toBe('ip')
        ->and(Cache::get($key)['name'])->toBe('Netherlands | AMSTERDAM');

    // Damaged or expired name state must fail closed, not substitute input text.
    $damaged = Cache::get($key);
    unset($damaged['name']);
    Cache::put($key, $damaged, now()->addMinutes(10));
    expect($ui->text($bot, NW05_NEW_IP))->toBeTrue();
    expect(Cache::get($key)['stage'])->toBe('ip');

    Cache::put($key, $initial, now()->addMinutes(10));
    expect($ui->text($bot, NW05_NEW_IP))->toBeTrue();
    expect(Cache::get($key)['stage'])->toBe('port');

    expect(nw05MutationCount())->toBe(0);
});

/** @return array{purchase:int,server:object} */
function nw05CloudPurchase(User $actor): array
{
    config()->set('services.arianet_cloud.read_token', 'ari04c-fixture-token');
    config()->set('services.arianet_cloud.purchase_enabled', false);
    $purchase = DB::table('arianet_cloud_purchases')->insertGetId([
        'actor_user_id' => $actor->id,
        'token_hash' => str_repeat('a', 64),
        'name' => 'DenaServer',
        'datacenter' => 'ovh',
        'plan_id' => 7,
        'image' => 'ubuntu-24.04',
        'ssh_key_id' => 132,
        'quote_hash' => str_repeat('b', 64),
        'hourly_rials' => 18770,
        'monthly_rials' => 13709910,
        'minimum_rials' => 18770,
        'status' => 'completed',
        'server_id' => 918,
        'action_id' => 702,
        'expires_at' => now()->subHour(),
        'confirmed_at' => now()->subHours(2),
        'created_at' => now()->subHours(2),
        'updated_at' => now()->subHour(),
    ]);
    $server = (object) ['ipv4' => NW05_NEW_IP, 'status' => 'running'];
    Http::fake(static function (Request $request) use ($server) {
        if ($request->method() !== 'GET') {
            return null;
        }

        return match ($request->url()) {
            'https://api.ariaservice.net/cloud/v1/actions/702' => Http::response(['data' => [
                'id' => 702, 'command' => 'create', 'status' => 'success',
                'resource' => ['id' => 918, 'type' => 'server'],
            ]]),
            'https://api.ariaservice.net/cloud/v1/servers/918' => Http::response(['data' => [
                'id' => 918, 'name' => 'DenaServer', 'datacenter' => 'ovh', 'plan_id' => 7,
                'ipv4' => $server->ipv4, 'status' => $server->status,
            ]]),
            default => null,
        };
    });

    return ['purchase' => (int) $purchase, 'server' => $server];
}

it('NW-05 creates a credential-free checkpoint for a preinstalled Node and reuses the normal replacement preview', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();
    Queue::fake();

    $existing = Cache::get('nw02:status:'.$ready['id']);
    $name = $existing['replacement']['name'];
    $identifier = app(ManageNodeInstallation::class)->prepareReadyReplacement($ready['actor']->id, [
        'name' => $name,
        'ip' => NW05_NEW_IP,
        'port' => 22,
        'username' => 'root',
        'host' => ['knownHost' => NW05_NEW_IP.' ssh-ed25519 '.base64_encode(str_repeat('x', 32))],
        'replacement' => $existing['replacement'],
    ]);

    $checkpoint = Cache::get('nw02:status:'.$identifier);
    expect($checkpoint)->toMatchArray([
        'owner' => $ready['actor']->id,
        'ip' => NW05_NEW_IP,
        'name' => $name,
        'state' => 'running',
        'preparedNode' => true,
        'replacement' => $existing['replacement'],
    ])->and(Cache::get('nw02:access:'.$identifier))->toBeNull()
        ->and(Cache::get('nw02:last:'.$ready['actor']->id))->toBe($identifier);

    $review = app(ReplaceAdminNode::class)->preview($ready['actor']->id, $identifier);
    expect($review['newIp'])->toBe(NW05_NEW_IP)
        ->and($review['node']['uuid'])->toBe(NW05_NODE);

    Queue::assertNothingPushed();
    Http::assertNotSent(static fn (Request $request): bool => str_contains($request->url(), '/api/keygen'));
    expect(nw05MutationCount())->toBe(0);
});

it('uses the same IPv4 cutover for a verified preinstalled VPS', function (): void {
    $ready = nw05ReplacementReady();
    $api = nw05ReplacementApi();
    Queue::fake();
    $existing = Cache::get('nw02:status:'.$ready['id']);
    $identifier = app(ManageNodeInstallation::class)->prepareReadyReplacement($ready['actor']->id, [
        'name' => $existing['replacement']['name'],
        'ip' => NW05_NEW_IP,
        'port' => 22,
        'username' => 'root',
        'host' => ['knownHost' => NW05_NEW_IP.' ssh-ed25519 '.base64_encode(str_repeat('x', 32))],
        'replacement' => $existing['replacement'],
    ]);
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $identifier);
    $action->apply($ready['actor']->id, $identifier, $review);

    expect($api->node['address'])->toBe(NW05_NEW_IP)
        ->and($api->hosts[0]['address'])->toBe('fr.coreflare.ir')
        ->and($action->progress($ready['actor']->id, $identifier)['stage'])->toBe('completed')
        ->and(nw05MutationCount())->toBe(3);
    Queue::assertNothingPushed();
});

it('uses the verified purchased VPS IPv4 for cutover', function (): void {
    $ready = nw05ReplacementReady();
    $cloud = nw05CloudPurchase($ready['actor']);
    $api = nw05ReplacementApi();
    $key = 'nw02:status:'.$ready['id'];
    $state = Cache::get($key);
    $state['cloudPurchaseId'] = $cloud['purchase'];
    Cache::put($key, $state, now()->addHours(3));

    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    $action->apply($ready['actor']->id, $ready['id'], $review);

    expect($api->node['address'])->toBe($cloud['server']->ipv4)
        ->and($api->hosts[0]['address'])->toBe('fr.coreflare.ir')
        ->and($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('completed')
        ->and(nw05MutationCount())->toBe(3);
});

it('NW-05 rejects malformed SSH identity and a stale Node snapshot before preparing a ready replacement', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();
    $existing = Cache::get('nw02:status:'.$ready['id']);
    $payload = [
        'name' => $existing['replacement']['name'],
        'ip' => NW05_NEW_IP,
        'port' => 22,
        'username' => 'root',
        'host' => ['knownHost' => '8.8.8.8 ssh-ed25519 '.base64_encode(str_repeat('x', 32))],
        'replacement' => $existing['replacement'],
    ];
    $manager = app(ManageNodeInstallation::class);

    expect(fn () => $manager->prepareReadyReplacement($ready['actor']->id, $payload))
        ->toThrow(RuntimeException::class);

    $payload['host']['knownHost'] = NW05_NEW_IP.' ssh-ed25519 '.base64_encode(str_repeat('x', 32));
    $payload['replacement']['name'] = 'Changed Node';
    expect(fn () => $manager->prepareReadyReplacement($ready['actor']->id, $payload))
        ->toThrow(RuntimeException::class);

    expect(Cache::get('nw02:last:'.$ready['actor']->id))->toBe($ready['id'])
        ->and(Cache::get('nw02:status:'.$ready['id']))->not->toBeNull()
        ->and(nw05MutationCount())->toBe(0);
});

it('NW-05 offers prepared and automatic replacement paths and keeps their checkpoints distinct', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();

    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendMessage')->andReturnNull();

    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$ready['actor']->id);
    Cache::put($key, ['stage' => 'secret', 'secret' => 'stale-encrypted-value'], now()->addMinutes(10));
    Cache::put('nw02:ready:'.$ready['actor']->id, ['installToken' => str_repeat('a', 32)], now()->addMinutes(10));
    Cache::put('nw05:confirm:'.$ready['actor']->id, ['token' => str_repeat('b', 32)], now()->addMinutes(10));
    Cache::put('nw05:ready:confirm:'.$ready['actor']->id, ['token' => str_repeat('c', 32)], now()->addMinutes(10));
    $ui = app(AdminNodeSetupUi::class);
    $ui->beginReplacement($bot, NW05_NODE);
    expect(Cache::get($key))->toBeNull()
        ->and(Cache::get('nw02:ready:'.$ready['actor']->id))->toBeNull()
        ->and(Cache::get('nw05:confirm:'.$ready['actor']->id))->toBeNull()
        ->and(Cache::get('nw05:ready:confirm:'.$ready['actor']->id))->toBeNull();

    $router = Nutgram::fake();
    $router->setCommonUser(TelegramUser::make(985501, false, 'Operator'));
    $router->setCommonChat(Chat::make(985501, ChatType::PRIVATE));
    // Register the production Admin routes on the real Nutgram dispatcher.
    (static function (Nutgram $bot): void {
        require base_path('app/Interfaces/Telegram/routes/admin.php');
    })($router);
    $router->hearCallbackQueryData('nw5:ready:'.NW05_NODE)->reply()
        ->assertCalled('answerCallbackQuery')->assertCalled('editMessageText');
    expect(Cache::get($key)['preparedNode'])->toBeTrue();

    $ui->beginInstallReplacement($bot, NW05_NODE);
    expect(Cache::get($key)['preparedNode'] ?? false)->toBeFalse();
});

it('NW-05 verifies and confirms a prepared Node through the Admin router without installation or provider writes', function (): void {
    $ready = nw05ReplacementReady();
    nw05ReplacementApi();
    Queue::fake();

    $state = Cache::get('nw02:status:'.$ready['id']);
    $token = str_repeat('e', 32);
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$ready['actor']->id);
    $knownHost = NW05_NEW_IP.' ssh-ed25519 '.base64_encode(str_repeat('x', 32));
    Cache::put($key, [
        'stage' => 'trust',
        'token' => $token,
        'name' => $state['replacement']['name'],
        'ip' => NW05_NEW_IP,
        'port' => 22,
        'username' => 'root',
        'authMode' => 'password',
        'secret' => Crypt::encryptString('prepared-node-test-password'),
        'host' => ['fingerprint' => 'SHA256:test', 'knownHost' => $knownHost],
        'replacement' => $state['replacement'],
        'preparedNode' => true,
    ], now()->addMinutes(10));

    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendMessage')->andReturnNull();

    nw05WithFakeSsh('Linux|running|true|remnawave/node:3.4.6', function () use ($bot, $token): void {
        app(AdminNodeSetupUi::class)->trust($bot, $token);
    });

    $confirmation = Cache::get('nw05:ready:confirm:'.$ready['actor']->id);
    expect($confirmation)->toMatchArray([
        'owner' => $ready['actor']->id,
        'ip' => NW05_NEW_IP,
        'name' => $state['replacement']['name'],
        'image' => 'remnawave/node:3.4.6',
        'os' => 'Linux',
    ])->and(is_array($confirmation) && ! array_key_exists('secret', $confirmation))->toBeTrue()
        ->and(Cache::get($key))->toBeNull()
        ->and(Cache::get('nw02:ready:'.$ready['actor']->id))->toBeNull();

    $router = Nutgram::fake();
    $router->setCommonUser(TelegramUser::make(985501, false, 'Operator'));
    $router->setCommonChat(Chat::make(985501, ChatType::PRIVATE));
    (static function (Nutgram $bot): void {
        require base_path('app/Interfaces/Telegram/routes/admin.php');
    })($router);
    // Before the fix, the broad ready:{uuid} handler also runs and overwrites the preview with an error.
    $router->hearCallbackQueryData('nw5:ready:confirm:'.$confirmation['token'])->reply()
        ->assertCalled('answerCallbackQuery')->assertCalled('editMessageText');

    $identifier = Cache::get('nw02:last:'.$ready['actor']->id);
    expect($identifier)->toBeString()->not->toBe($ready['id']);
    $preview = Cache::get('nw05:confirm:'.$ready['actor']->id);
    expect($preview['id'])->toBe($identifier)
        ->and($preview['expected']['newIp'])->toBe(NW05_NEW_IP)
        ->and($preview['expected']['node']['uuid'])->toBe(NW05_NODE)
        ->and(Cache::get('nw05:ready:confirm:'.$ready['actor']->id))->toBeNull()
        ->and(Cache::get($key))->toBeNull()
        ->and(Cache::get('nw02:access:'.$identifier))->toBeNull();

    Queue::assertNothingPushed();
    expect(nw05MutationCount())->toBe(0);
});

it('ARI-04C selects an existing Node and prefills the normal NW-05 preview without SSH or provider mutations', function (): void {
    $ready = nw05ReplacementReady();
    $cloud = nw05CloudPurchase($ready['actor']);
    nw05ReplacementApi();
    Queue::fake();

    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $html = '';
    $keyboard = '';
    $bot->shouldReceive('sendRichMessage')->andReturnUsing(function (...$arguments) use (&$html, &$keyboard): null {
        foreach ($arguments as $argument) {
            if ($argument instanceof InputRichMessage) {
                $html = $argument->html;
            }
            if ($argument instanceof InlineKeyboardMarkup) {
                $keyboard = json_encode($argument, JSON_THROW_ON_ERROR);
            }
        }

        return null;
    });
    $bot->shouldReceive('sendMessage')->andReturnNull();

    app(AdminArianetPurchaseUi::class)->readinessPurchase($bot, (string) $cloud['purchase'], '1');
    expect($html)->toContain('DenaServer', NW05_NEW_IP, 'اتصال SSH بررسی نشده')
        ->and($keyboard)->toContain('ari8:r:'.$cloud['purchase'].':'.NW05_NODE);

    $ui = app(AdminNodeSetupUi::class);
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$ready['actor']->id);
    $ui->beginPurchasedReplacement($bot, (string) $cloud['purchase'], NW05_NODE);
    $draft = Cache::get($key);
    expect($draft['stage'])->toBe('preview')
        ->and($draft['cloudPurchaseId'])->toBe($cloud['purchase'])
        ->and($draft['ip'])->toBe(NW05_NEW_IP)
        ->and($draft['port'])->toBe(22)
        ->and($draft['username'])->toBe('root')
        ->and($draft['authMode'])->toBe('key')
        ->and($draft['replacement']['uuid'])->toBe(NW05_NODE)
        ->and(array_key_exists('secret', $draft))->toBeFalse()
        ->and($keyboard)->toContain('nw1:scan:')
        ->not->toContain('nw2:start:');
    $ui->stepBack($bot);
    expect(Cache::get($key))->toBeNull();
    Queue::assertNothingPushed();
    expect(nw05MutationCount())->toBe(0);
});

it('ARI-04C blocks a shared Host or changed Cloud IP before handing off or transferring DNS', function (): void {
    $ready = nw05ReplacementReady();
    $cloud = nw05CloudPurchase($ready['actor']);
    $api = nw05ReplacementApi(sharedHost: true);
    $bot = Mockery::mock(Nutgram::class);
    $bot->shouldReceive('chat')->andReturn(Chat::make(985501, ChatType::PRIVATE));
    $bot->shouldReceive('user')->andReturn(TelegramUser::make(985501, false, 'Operator'));
    $bot->shouldReceive('isCallbackQuery')->andReturn(false);
    $bot->shouldReceive('sendMessage')->andReturnNull();
    $ui = app(AdminNodeSetupUi::class);
    $key = TelegramBotContext::current()->cacheKey('nw01:draft:'.$ready['actor']->id);
    $ui->beginPurchasedReplacement($bot, (string) $cloud['purchase'], NW05_NODE);
    expect(Cache::get($key))->toBeNull();

    foreach ($api->hosts as $i => $host) {
        $api->hosts[$i]['nodes'] = [NW05_NODE];
    }
    $status = Cache::get('nw02:status:'.$ready['id']);
    $status['cloudPurchaseId'] = $cloud['purchase'];
    Cache::put('nw02:status:'.$ready['id'], $status, now()->addHours(3));
    $replacement = app(ReplaceAdminNode::class);
    $review = $replacement->preview($ready['actor']->id, $ready['id']);
    $cloud['server']->ipv4 = '194.5.192.133';
    expect(fn () => $replacement->apply($ready['actor']->id, $ready['id'], $review))
        ->toThrow(RuntimeException::class, 'IPv4 changed');
    expect(nw05MutationCount())->toBe(0);
});

it('ARI-04C carries the verified purchase to NW-02 and refuses stale queued destinations before SSH', function (): void {
    $ready = nw05ReplacementReady();
    $cloud = nw05CloudPurchase($ready['actor']);
    nw05ReplacementApi();
    Queue::fake();
    config()->set('queue.default', 'database');
    $state = Cache::get('nw02:status:'.$ready['id']);
    $draft = [
        'cloudPurchaseId' => $cloud['purchase'],
        'name' => $state['name'],
        'replacement' => $state['replacement'],
        'ip' => NW05_NEW_IP, 'port' => 22, 'username' => 'root', 'authMode' => 'key',
        'host' => ['knownHost' => NW05_NEW_IP.' ssh-ed25519 fixture'],
    ];
    $installer = app(ManageNodeInstallation::class);
    $id = $installer->enqueue($ready['actor']->id, $draft);
    expect(Cache::get('nw02:status:'.$id)['cloudPurchaseId'])->toBe($cloud['purchase']);
    Queue::assertPushed(InstallRemnawaveNode::class, 1);
    $cloud['server']->ipv4 = '194.5.192.133';
    $installer->launch($id);
    expect(Cache::get('nw02:status:'.$id)['state'])->toBe('uncertain');
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/api/keygen'));
    expect(nw05MutationCount())->toBe(0);
});

it('ignores historical Cloud IPv4 journals and NW-05 receipts but protects actual concurrent execution', function (): void {
    $ready = nw05ReplacementReady();
    DB::table('arianet_cloud_ipv4_changes')->insert([
        'cloud_server_id' => 101244544731,
        'active_server_id' => 101244544731,
        'actor_user_id' => $ready['actor']->id,
        'token_hash' => hash('sha256', 'nw05-stale'),
        'snapshot_hash' => hash('sha256', 'nw05-stale-snapshot'),
        'old_ipv4' => '9.9.9.8',
        'new_ipv4' => NW05_OLD_IP,
        'fee_rials' => 0,
        'free_left' => 1,
        'status' => 'awaiting_coordination',
        'action_id' => 229,
        'expires_at' => now()->addMinutes(10),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $stale = str_repeat('a', 32);
    Cache::put('nw05:host:'.NW05_OLD_IP, $stale, now()->addHours(3));
    Cache::put('nw05:state:'.$stale, ['stage' => 'awaiting_client_test'], now()->addHours(3));
    // Historical installer pointers must not block an already prepared cutover.
    Cache::put('nw02:active-host:'.NW05_OLD_IP, $stale, now()->addHours(3));
    $api = nw05ReplacementApi(beforeMutation: static function (Request $request): void {
        expect(Cache::lock(ManageAdminArianetOperations::hostLock(NW05_OLD_IP), 1)->get())->toBeFalse()
            ->and(Cache::lock(ManageAdminArianetOperations::hostLock(NW05_NEW_IP), 1)->get())->toBeFalse();
    });
    $action = app(ReplaceAdminNode::class);
    $review = $action->preview($ready['actor']->id, $ready['id']);
    $action->apply($ready['actor']->id, $ready['id'], $review);

    expect($action->progress($ready['actor']->id, $ready['id'])['stage'])->toBe('completed')
        ->and($api->node['address'])->toBe(NW05_NEW_IP)
        ->and(nw05MutationCount())->toBe(3)
        ->and(DB::table('arianet_cloud_ipv4_changes')->value('status'))->toBe('awaiting_coordination')
        ->and(Cache::get('nw05:host:'.NW05_NEW_IP))->toBeNull();
    Cache::forget('nw02:active-host:'.NW05_OLD_IP);
    ManageAdminArianetOperations::assertHostAvailable(NW05_OLD_IP);
    ManageAdminArianetOperations::assertHostAvailable(NW05_NEW_IP);
    foreach ([NW05_OLD_IP, NW05_NEW_IP] as $ip) {
        $lock = Cache::lock(ManageAdminArianetOperations::hostLock($ip), 1);
        expect($lock->get())->toBeTrue();
        $lock->release();
    }
});

/** @return array{actor:User,id:string} */
function fip04aReady(bool $direct = true): array
{
    $ready = nw05ReplacementReady($direct);
    // FIP-04A must not depend on an installation or purchase receipt.
    Cache::forget('nw02:status:'.$ready['id']);
    Cache::forget('nw02:last:'.$ready['actor']->id);
    config()->set('services.arianet_cloud.read_token', 'fip04a-test-token');
    config()->set('services.arianet_cloud.floating_guest_enabled', true);
    config()->set('services.arianet_cloud.floating_operations_enabled', true);
    foreach ([81 => NW05_NEW_IP, 82 => '9.9.9.9', 83 => '8.8.8.8'] as $id => $ip) {
        $server = $id === 83 ? 91 : 90;
        $primary = $id === 83 ? '4.2.2.2' : NW05_OLD_IP;
        DB::table('arianet_cloud_floating_operations')->insert([
            'actor_user_id' => $ready['actor']->id, 'floating_id' => $id,
            'active_key' => null, 'operation' => 'configure', 'token_hash' => hash('sha256', 'fip04a-fixture-'.$id),
            'snapshot' => json_encode([
                'id' => $id, 'ip' => $ip, 'serverId' => $server, 'targetIp' => $primary,
                'datacenter' => 'ovh', 'knownHost' => $primary.' ssh-ed25519 fixture',
                'fingerprint' => 'SHA256:fixture',
                'guestResult' => ['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified'],
            ], JSON_THROW_ON_ERROR),
            'status' => 'completed', 'expires_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    return $ready;
}

function fip04aCloud(Request $request)
{
    $url = $request->url();
    $path = parse_url($url, PHP_URL_PATH);
    if ($request->method() !== 'GET') {
        throw new RuntimeException('FIP-04A must not mutate Arianet.');
    }
    $servers = [
        ['id' => 90, 'name' => 'Germany', 'datacenter' => 'ovh', 'ipv4' => NW05_OLD_IP, 'status' => 'running', 'locked' => false],
        ['id' => 91, 'name' => 'Other', 'datacenter' => 'ovh', 'ipv4' => '4.2.2.2', 'status' => 'running', 'locked' => false],
    ];
    $ips = [
        ['id' => 81, 'name' => 'Floating-1', 'datacenter' => 'ovh', 'type' => 'ipv4', 'ip' => NW05_NEW_IP,
            'server_id' => config('fip04a.fixture.target_server', 90), 'status' => 'active', 'protection_delete' => false],
        ['id' => 82, 'name' => 'Floating-2', 'datacenter' => 'ovh', 'type' => 'ipv4', 'ip' => '9.9.9.9',
            'server_id' => 90, 'status' => 'active', 'protection_delete' => false],
        ['id' => 83, 'name' => 'Other-server', 'datacenter' => 'ovh', 'type' => 'ipv4', 'ip' => '8.8.8.8',
            'server_id' => 91, 'status' => 'active', 'protection_delete' => false],
        ['id' => 84, 'name' => 'Not configured', 'datacenter' => 'ovh', 'type' => 'ipv4', 'ip' => '208.67.222.222',
            'server_id' => 90, 'status' => 'active', 'protection_delete' => false],
    ];
    if ($path === '/cloud/v1/servers' || $path === '/cloud/v1/floating-ips') {
        $rows = $path === '/cloud/v1/servers' ? $servers : $ips;

        return Http::response(['data' => $rows, 'meta' => ['pagination' => ['page' => 1, 'last_page' => 1, 'total' => count($rows)]]]);
    }
    if (preg_match('~/floating-ips/([0-9]+)/actions$~', (string) $path) === 1) {
        return Http::response(['data' => []]);
    }
    if (preg_match('~/(servers|floating-ips)/([0-9]+)$~', (string) $path, $match) === 1) {
        $row = collect($match[1] === 'servers' ? $servers : $ips)->firstWhere('id', (int) $match[2]);

        return Http::response(['data' => $row]);
    }

    throw new RuntimeException('Unexpected FIP-04A Cloud read.');
}

it('FIP-04A switches between two configured same-server addresses using the existing Node Host and DNS cutover', function (): void {
    $ready = fip04aReady();
    $remote = nw05ReplacementApi(directIpNode: true, cloud: fip04aCloud(...));
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    foreach ([81 => NW05_NEW_IP, 82 => '9.9.9.9'] as $id => $ip) {
        $guest->shouldReceive('run')->once()->with(NW05_OLD_IP, $ip, $id, NW05_OLD_IP.' ssh-ed25519 fixture', 'SHA256:fixture', 'inspect')
            ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
        $guest->shouldReceive('assertTcpReady')->once()->withArgs(static function (string $address, array $ports) use ($ip): bool {
            sort($ports);

            return $address === $ip && $ports === [443, 2222, 8443];
        });
    }
    $guest->shouldNotReceive('host');
    app()->instance(FloatingIpv4Guest::class, $guest);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $actor = $ready['actor']->id;
    $registry = app(NetworkIpRegistry::class);
    $registry->capturePrimary('node_management', NW05_NODE, NW05_OLD_IP);
    $initial = $ops->activationCandidates($actor, NW05_NODE);
    expect(array_column($initial['items'], 'id'))->toBe([81, 82])
        ->and($initial['sourceId'])->toBeNull();
    foreach ([81 => NW05_NEW_IP, 82 => '9.9.9.9'] as $id => $ip) {
        $before = nw05MutationCount();
        $intent = $ops->prepareActivation($actor, NW05_NODE, $id);
        expect(nw05MutationCount())->toBe($before);
        $ops->confirm($actor, $intent['id'], $intent['token']);
        $status = $ops->status($actor, $intent['id']);
        expect($status['status'])->toBe('completed')
            ->and($status['snapshot']['cutoverResult']['nodeAddressStage'])->toBe('verified')
            ->and($remote->node['uuid'])->toBe(NW05_NODE)
            ->and($remote->node['address'])->toBe($ip)
            ->and($remote->node['port'])->toBe(2222)
            ->and($remote->node['configProfile']['activeConfigProfileUuid'])->toBe(NW05_PROFILE)
            ->and($remote->hosts[0]['address'])->toBe($ip)
            ->and($remote->hosts[1]['address'])->toBe('xhttp.coreflare.ir')
            ->and($remote->records[NW05_RECORD_XHTTP]['content'])->toBe($ip)
            ->and($remote->records[NW05_RECORD_XHTTP]['proxied'])->toBeTrue()
            ->and(nw05MutationCount())->toBe($before + 3)
            ->and(fn () => $ops->confirm($actor, $intent['id'], $intent['token']))->toThrow(RuntimeException::class);
    }
    $next = $ops->activationCandidates($actor, NW05_NODE);
    expect(array_column($next['items'], 'id'))->toBe([0, 81])
        ->and($next['sourceId'])->toBe(82)
        ->and($registry->nodeHistory(NW05_NEW_IP)['releasedAt'])->not->toBeNull()
        ->and($registry->nodeHistory('9.9.9.9')['releasedAt'])->toBeNull();
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), 'api.ariaservice.net') && $r->method() !== 'GET');
});

it('FIP-04A rejects a stale allocation and another server or unconfigured address without changing any provider', function (): void {
    $ready = fip04aReady();
    nw05ReplacementApi(directIpNode: true, cloud: fip04aCloud(...));
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldNotReceive('run');
    $guest->shouldNotReceive('assertTcpReady');
    app()->instance(FloatingIpv4Guest::class, $guest);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $actor = $ready['actor']->id;
    expect(fn () => $ops->prepareActivation($actor, NW05_NODE, 83))->toThrow(RuntimeException::class)
        ->and(fn () => $ops->prepareActivation($actor, NW05_NODE, 84))->toThrow(RuntimeException::class);
    $intent = $ops->prepareActivation($actor, NW05_NODE, 81);
    config()->set('fip04a.fixture.target_server', 91);
    expect(fn () => $ops->confirm($actor, $intent['id'], $intent['token']))->toThrow(NodeReplacementPreflightFailed::class)
        ->and($ops->status($actor, $intent['id'])['status'])->toBe('expired')
        ->and(nw05MutationCount())->toBe(0);
});

it('FIP-04A refuses to switch when the fresh guest address or SSH identity is not verified', function (): void {
    $ready = fip04aReady();
    nw05ReplacementApi(directIpNode: true, cloud: fip04aCloud(...));
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('run')->once()->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'different_host']);
    $guest->shouldNotReceive('assertTcpReady');
    app()->instance(FloatingIpv4Guest::class, $guest);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $actor = $ready['actor']->id;
    $intent = $ops->prepareActivation($actor, NW05_NODE, 81);
    expect(fn () => $ops->confirm($actor, $intent['id'], $intent['token']))->toThrow(NodeReplacementPreflightFailed::class)
        ->and(nw05MutationCount())->toBe(0);
});

it('FIP-04A preserves partial results and performs GET-only reconciliation from durable targets after receipt loss', function (): void {
    $ready = fip04aReady(false);
    $remote = nw05ReplacementApi(failDnsWrite: true, cloud: fip04aCloud(...));
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('run')->once()->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
    $guest->shouldReceive('assertTcpReady')->once();
    app()->instance(FloatingIpv4Guest::class, $guest);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $actor = $ready['actor']->id;
    $intent = $ops->prepareActivation($actor, NW05_NODE, 81);
    $ops->confirm($actor, $intent['id'], $intent['token']);
    expect($ops->status($actor, $intent['id'])['status'])->toBe('uncertain')
        ->and(nw05MutationCount())->toBe(1)
        ->and(fn () => $ops->confirm($actor, $intent['id'], $intent['token']))->toThrow(RuntimeException::class);
    Cache::forget('nw05:state:'.$intent['snapshot']['cutoverId']);
    $ops->reconcile($actor, $intent['id']);
    expect($ops->status($actor, $intent['id'])['status'])->toBe('uncertain')
        ->and(nw05MutationCount())->toBe(1);
    // Simulate manual external reconciliation. The app itself must not replay PATCH.
    $remote->records[NW05_RECORD_NODE]['content'] = NW05_NEW_IP;
    $remote->records[NW05_RECORD_XHTTP]['content'] = NW05_NEW_IP;
    $remote->node['address'] = NW05_NEW_IP;
    $remote->nodes[0]['address'] = NW05_NEW_IP;
    $ops->reconcile($actor, $intent['id']);
    expect($ops->status($actor, $intent['id'])['status'])->toBe('completed')
        ->and(nw05MutationCount())->toBe(1);
});

it('FIP-04A exposes the private Node choice and confirmation routes with no mutation before confirmation', function (): void {
    $ready = fip04aReady();
    nw05ReplacementApi(directIpNode: true, cloud: fip04aCloud(...));
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(985501, false, 'Root'));
    $bot->setCommonChat(Chat::make(985501, ChatType::PRIVATE));
    $bot->hearCallbackQueryData('f4:list:'.NW05_NODE.':1')->reply()->assertCalled('editMessageText');
    $bot->hearCallbackQueryData('f4:pick:'.NW05_NODE.':81')->reply()->assertCalled('editMessageText');
    expect(DB::table('arianet_cloud_floating_operations')->where('operation', 'activate')->where('status', 'prepared')->count())->toBe(1)
        ->and(nw05MutationCount())->toBe(0);
    $bot->setCommonChat(Chat::make(-1001234, ChatType::GROUP));
    $bot->hearCallbackQueryData('f4:pick:'.NW05_NODE.':82')->reply();
    expect(DB::table('arianet_cloud_floating_operations')->where('operation', 'activate')->count())->toBe(1);
});

it('FIP-04B returns to the verified primary without contacting the failing floating endpoint or inventing IP allocations', function (): void {
    $ready = fip04aReady();
    $remote = nw05ReplacementApi(directIpNode: true, cloud: fip04aCloud(...));
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('run')->once()->with(NW05_OLD_IP, NW05_NEW_IP, 81, NW05_OLD_IP.' ssh-ed25519 fixture', 'SHA256:fixture', 'inspect')
        ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
    $guest->shouldReceive('assertTcpReady')->once()->with(NW05_NEW_IP, Mockery::type('array'));
    $guest->shouldReceive('host')->once()->with(NW05_OLD_IP)->andReturn(['knownHost' => NW05_OLD_IP.' ssh-ed25519 fixture', 'fingerprint' => 'SHA256:fixture']);
    $guest->shouldReceive('assertTcpReady')->once()->with(NW05_OLD_IP, Mockery::type('array'));
    app()->instance(FloatingIpv4Guest::class, $guest);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $actor = $ready['actor']->id;
    $registry = app(NetworkIpRegistry::class);
    $registry->capturePrimary('node_management', NW05_NODE, NW05_OLD_IP);
    $intent = $ops->prepareActivation($actor, NW05_NODE, 81);
    $ops->confirm($actor, $intent['id'], $intent['token']);
    expect($ops->status($actor, $intent['id'])['status'])->toBe('completed')
        ->and($registry->nodeHistory('9.9.9.9'))->toBeNull();
    $back = $ops->prepareActivation($actor, NW05_NODE, 0);
    expect($back['snapshot']['destinationPrimary'])->toBeTrue()
        ->and($back['snapshot']['ip'])->toBe(NW05_OLD_IP)
        ->and($back['snapshot']['cutover']['oldIp'])->toBe(NW05_NEW_IP)
        ->and(nw05MutationCount())->toBe(3);
    $ops->confirm($actor, $back['id'], $back['token']);
    expect($ops->status($actor, $back['id'])['status'])->toBe('completed')
        ->and($remote->node['address'])->toBe(NW05_OLD_IP)
        ->and($remote->hosts[0]['address'])->toBe(NW05_OLD_IP)
        ->and($remote->records[NW05_RECORD_XHTTP]['content'])->toBe(NW05_OLD_IP)
        ->and($registry->nodeHistory(NW05_OLD_IP)['count'])->toBe(2)
        ->and($registry->nodeHistory(NW05_OLD_IP)['releasedAt'])->toBeNull()
        ->and($registry->nodeHistory(NW05_NEW_IP)['releasedAt'])->not->toBeNull()
        ->and($registry->nodeHistory('9.9.9.9'))->toBeNull()
        ->and(array_column($ops->activationCandidates($actor, NW05_NODE)['items'], 'id'))->toBe([81, 82])
        ->and(nw05MutationCount())->toBe(6);
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), 'api.ariaservice.net') && $r->method() !== 'GET');
});

it('FIP-04B rejects a changed primary host identity before any address write', function (): void {
    $ready = fip04aReady();
    $remote = nw05ReplacementApi(directIpNode: true, cloud: fip04aCloud(...));
    $remote->node['address'] = NW05_NEW_IP;
    $remote->nodes[0]['address'] = NW05_NEW_IP;
    $remote->hosts[0]['address'] = NW05_NEW_IP;
    $remote->records[NW05_RECORD_XHTTP]['content'] = NW05_NEW_IP;
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('host')->once()->andReturn(['knownHost' => 'changed', 'fingerprint' => 'SHA256:changed']);
    $guest->shouldNotReceive('run');
    $guest->shouldNotReceive('assertTcpReady');
    app()->instance(FloatingIpv4Guest::class, $guest);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $actor = $ready['actor']->id;
    $back = $ops->prepareActivation($actor, NW05_NODE, 0);
    expect(fn () => $ops->confirm($actor, $back['id'], $back['token']))->toThrow(NodeReplacementPreflightFailed::class)
        ->and($ops->status($actor, $back['id'])['status'])->toBe('expired')
        ->and(nw05MutationCount())->toBe(0);
});

it('FIP-04B rotates spare regional probe capacity over exact ready addresses without affecting Node incidents or fabricating bank membership', function (): void {
    fip04aReady();
    config()->set('filtering.regional_monitor_enabled', true);
    config()->set('filtering.regional_alerts_enabled', false);
    Sleep::fake();
    $selected = [];
    $metadata = [];
    for ($i = 1; $i <= 4; $i++) {
        $metadata['ir'.$i.'.node.check-host.net'] = [
            'asn' => 'AS'.(1000 + $i), 'location' => ['ir', 'Iran', $i <= 2 ? 'Tehran' : 'Shiraz'],
        ];
    }
    $remote = nw05ReplacementApi(directIpNode: true, cloud: fip04aCloud(...), regional: static function (Request $request) use (&$selected, $metadata) {
        $url = $request->url();
        if (str_ends_with($url, '/nodes/hosts')) {
            return Http::response(['nodes' => $metadata]);
        }
        if (str_contains($url, '/check-tcp?')) {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $target = (string) $query['host'];
            $selected[] = $target;
            $id = str_replace(['.', ':'], '-', $target);

            return Http::response(['ok' => 1, 'request_id' => $id, 'nodes' => $metadata]);
        }
        if (str_contains($url, '/check-result/')) {
            $id = basename($url);
            $ip = implode('.', array_slice(explode('-', $id), 0, 4));
            $result = [];
            foreach (array_keys($metadata) as $name) {
                $result[$name] = $ip === NW05_NEW_IP ? [['error' => 'Timeout']] : [['time' => 0.02, 'address' => $ip]];
            }

            return Http::response($result);
        }

        throw new RuntimeException('Unexpected regional fixture request.');
    });
    // The verified direct Host, not a proxied domain or management port,
    // determines the service port for both active and alternative addresses.
    $remote->hosts[1]['isDisabled'] = true;
    $registry = app(NetworkIpRegistry::class);
    $registry->capturePrimary('node_management', NW05_NODE, '9.9.9.9');
    $registry->capturePrimary('node_management', NW05_NODE, NW05_OLD_IP);
    $scan = app(ScanRegionalFiltering::class);
    expect($scan->scan())->toBe(1)
        ->and($selected)->toBe([NW05_OLD_IP.':443', NW05_NEW_IP.':443'])
        ->and(StandbyIpv4Observation::latest(90, NW05_NODE, NW05_NEW_IP)['round'])->toBe('likely')
        ->and(StandbyIpv4Observation::latest(91, NW05_NODE, NW05_NEW_IP))->toBeNull()
        ->and($registry->nodeHistory(NW05_NEW_IP))->toBeNull()
        ->and(DB::table('filtering_checks')->count())->toBe(1)
        ->and(DB::table('filtering_incidents')->count())->toBe(0);
    $this->travel(10)->minutes();
    expect($scan->scan())->toBe(1)
        ->and($selected)->toBe([NW05_OLD_IP.':443', NW05_NEW_IP.':443', NW05_OLD_IP.':443', '9.9.9.9:443'])
        ->and(StandbyIpv4Observation::latest(90, NW05_NODE, '9.9.9.9')['round'])->toBe('clear')
        ->and($registry->nodeHistory('9.9.9.9')['health'])->toBe(NetworkIpRegistry::HEALTH_CLEAR)
        ->and($registry->nodeHistory('9.9.9.9')['releasedAt'])->not->toBeNull()
        ->and(DB::table('filtering_checks')->count())->toBe(2)
        ->and(DB::table('filtering_incidents')->count())->toBe(0);
    $this->travel(10)->minutes();
    expect($scan->scan(NW05_NODE))->toBe(1)
        ->and(count($selected))->toBe(5)
        ->and(nw05MutationCount())->toBe(0);
    $this->travel(61)->minutes();
    expect(StandbyIpv4Observation::latest(90, NW05_NODE, NW05_NEW_IP))->toBeNull();
});

/** Fake the one paid purchase and assignment, retaining the existing server inventory. */
function fip05bCloud(bool $withOld = false, bool $failDelete = false, bool $withSibling = false): Closure
{
    $resource = null;
    $action = 'create';
    $old = $withOld ? ['id' => 81, 'name' => 'Floating-1', 'datacenter' => 'ovh',
        'type' => 'ipv4', 'ip' => NW05_NEW_IP, 'server_id' => 90,
        'status' => 'active', 'protection_delete' => false] : null;

    return static function (Request $request) use (&$resource, &$action, &$old, $withOld, $failDelete, $withSibling) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $method = $request->method();
        if ($withOld && $path === '/cloud/v1/floating-ips/81' && $method === 'GET') {
            return $old === null ? Http::response(['code' => 'not_found'], 404) : Http::response(['data' => $old]);
        }
        if ($withOld && $path === '/cloud/v1/floating-ips/81/actions/unassign' && $method === 'POST' && $old !== null) {
            $old['server_id'] = null;

            return Http::response(['action_id' => 907], 202);
        }
        if ($withOld && $path === '/cloud/v1/floating-ips/81' && $method === 'DELETE' && $old !== null) {
            if ($failDelete) {
                return Http::response([], 503);
            }
            $old = null;

            return Http::response(['action_id' => 908], 202);
        }
        if ($withOld && in_array($path, ['/cloud/v1/actions/907', '/cloud/v1/actions/908'], true)) {
            return Http::response(['data' => ['id' => (int) basename($path),
                'command' => str_ends_with($path, '907') ? 'unassign' : 'delete',
                'status' => 'success', 'resource' => ['type' => 'floating_ip', 'id' => 81]]]);
        }
        if ($path === '/cloud/v1/floating-ips' && $method === 'POST') {
            if ($resource !== null) {
                throw new RuntimeException('Unexpected duplicate purchase.');
            }
            $resource = ['id' => 85, 'name' => $request['name'], 'type' => 'ipv4',
                'datacenter' => 'ovh', 'ip' => '208.67.220.220', 'server_id' => null,
                'status' => 'active', 'protection_delete' => false];

            return Http::response(['data' => $resource, 'action_id' => 905], 201);
        }
        if ($path === '/cloud/v1/floating-ips/85/actions/assign' && $method === 'POST' && $resource !== null) {
            $resource['server_id'] = $request['server_id'];
            $action = 'assign';

            return Http::response(['action_id' => 906], 202);
        }
        if ($path === '/cloud/v1/actions/905' || $path === '/cloud/v1/actions/906') {
            return Http::response(['data' => ['id' => (int) basename($path), 'command' => $action,
                'status' => 'success', 'resource' => ['type' => 'floating_ip', 'id' => 85]]]);
        }
        if ($path === '/cloud/v1/floating-ips/85' && $resource !== null) {
            return Http::response(['data' => $resource]);
        }
        if ($path === '/cloud/v1/floating-ips') {
            $rows = array_values(array_filter([$old, $resource], 'is_array'));
            if ($withSibling) {
                $rows[] = ['id' => 82, 'name' => 'Floating-2', 'datacenter' => 'ovh', 'type' => 'ipv4',
                    'ip' => '9.9.9.9', 'server_id' => 90, 'status' => 'active', 'protection_delete' => false];
            }

            return Http::response(['data' => $rows, 'meta' => ['pagination' => ['page' => 1, 'last_page' => 1, 'total' => count($rows)]]]);
        }
        if ($path === '/cloud/v1/datacenters') {
            return Http::response(['data' => [['code' => 'ovh', 'name' => 'OVH', 'features' => ['floating_ips']]]]);
        }
        if ($path === '/cloud/v1/pricing') {
            return Http::response(['data' => [['sku' => 'floating_ipv4', 'datacenter' => 'ovh',
                'currency' => 'IRR', 'unit' => 'hour', 'is_active' => true,
                'hourly_price' => 137.5, 'monthly_price' => 100375]]]);
        }
        if ($path === '/cloud/v1/limits') {
            return Http::response(['data' => [['datacenter' => 'ovh', 'limits' => [
                ['resource' => 'floating_ips', 'used' => 1, 'limit' => 5],
            ]]]]);
        }

        return fip04aCloud($request);
    };
}

it('FIP-05B rotates one paid IPv4 through a durable queue and two domains, or retains the old allocation on an uncertain DNS write', function (bool $failDnsWrite): void {
    $ready = fip04aReady(false);
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    Queue::fake();
    $remote = nw05ReplacementApi(failDnsWrite: $failDnsWrite, beforeMutation: static function (Request $request): void {
        if ($request->method() !== 'PATCH') {
            return;
        }
        $row = DB::table('arianet_cloud_floating_operations')->where('operation', 'activate')->where('status', 'reserved')->first();
        expect($row)->not->toBeNull();
        $transfer = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR)['transferState'];
        $claimed = collect([...$transfer['dnsRecords'], ...$transfer['directHosts'], ...$transfer['nodeTargets']])
            ->where('stage', 'uncertain')->values();
        expect($claimed)->toHaveCount(1);
        $target = $claimed[0];
        if (isset($target['record'])) {
            expect($request->url())->toEndWith('/dns_records/'.$target['record']['id']);
        } else {
            expect($request['uuid'])->toBe($target['uuid']);
        }
    }, cloud: fip05bCloud());
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('host')->with(NW05_OLD_IP)->andReturn(['knownHost' => NW05_OLD_IP.' ssh-ed25519 fixture', 'fingerprint' => 'SHA256:fixture']);
    foreach (['configure', 'inspect'] as $mode) {
        $guest->shouldReceive('run')->once()->with(NW05_OLD_IP, '208.67.220.220', 85, NW05_OLD_IP.' ssh-ed25519 fixture', 'SHA256:fixture', $mode)
            ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
    }
    $guest->shouldReceive('assertTcpReady')->once()->withArgs(static function (string $ip, array $ports): bool {
        sort($ports);

        return $ip === '208.67.220.220' && $ports === [443, 2222, 8443];
    });
    app()->instance(FloatingIpv4Guest::class, $guest);
    $actor = $ready['actor']->id;
    $registry = app(NetworkIpRegistry::class);
    $registry->capturePrimary('node_management', NW05_NODE, NW05_OLD_IP);
    $rotation = app(ManageSmartFloatingIpRotation::class);
    $intent = $rotation->prepare($actor, NW05_NODE);
    expect(array_column($intent['snapshot']['plan']['dnsRecords'], 'hostname'))->toBe(['fr.coreflare.ir', 'xhttp.coreflare.ir'])
        ->and(nw05MutationCount())->toBe(0);
    expect(collect(Http::recorded())->filter(static fn (array $pair): bool => $pair[0]->method() === 'GET' && $pair[0]->url() === 'https://rw.nw05.test/api/nodes/'.NW05_NODE))->toHaveCount(1);
    $rotation->confirm($actor, $intent['id'], $intent['token']);
    Queue::assertPushed(ContinueSmartFloatingIpRotationJob::class);
    expect(nw05MutationCount())->toBe(0)
        ->and(fn () => $rotation->confirm($actor, $intent['id'], $intent['token']))->toThrow(RuntimeException::class)
        ->and(fn () => SmartFloatingIpRotationGuard::assertFree(serverId: 90))->toThrow(RuntimeException::class)
        ->and(fn () => SmartFloatingIpRotationGuard::assertFree(address: 'xhttp.coreflare.ir'))->toThrow(RuntimeException::class);
    SmartFloatingIpRotationGuard::assertFree(serverId: 91);

    expect($rotation->advance($actor, $intent['id']))->toBeFalse();
    expect(fn () => SmartFloatingIpRotationGuard::assertFree(floatingId: 85))->toThrow(RuntimeException::class)
        ->and($registry->nodeHistory('208.67.220.220'))->toBeNull();
    for ($i = 0; $i < 25; $i++) {
        $before = nw05MutationCount();
        $done = $rotation->advance($actor, $intent['id']);
        expect(nw05MutationCount() - $before)->toBeLessThanOrEqual(1);
        $state = $rotation->status($actor, $intent['id']);
        if ($state['status'] === 'activating') {
            $child = app(ManageAdminArianetFloatingIps::class)->status($actor, $state['snapshot']['childId']);
            Cache::forget('nw05:state:'.$child['snapshot']['cutoverId']);
        }
        if ($done) {
            break;
        }
    }

    $status = $rotation->status($actor, $intent['id']);
    if ($failDnsWrite) {
        expect($status['status'])->toBe('review')
            ->and($status['snapshot']['lastFailure']['stage'])->toBe('dns_update')
            ->and($status['snapshot']['lastFailure']['http_status'])->toBe(503)
            ->and($remote->node['address'])->toBe('fr.coreflare.ir')
            ->and($remote->records[NW05_RECORD_NODE]['content'])->toBe(NW05_OLD_IP)
            ->and($registry->nodeHistory('208.67.220.220'))->toBeNull()
            ->and($registry->nodeHistory(NW05_OLD_IP)['releasedAt'])->toBeNull()
            ->and(nw05MutationCount())->toBe(3);
        $rotation->inspect($actor, $intent['id']);
        $rotation->advance($actor, $intent['id']);
        expect($rotation->status($actor, $intent['id'])['status'])->toBe('review')
            ->and(nw05MutationCount())->toBe(3)
            ->and(fn () => SmartFloatingIpRotationGuard::assertFree(serverId: 90))->toThrow(RuntimeException::class);

        return;
    }
    expect($status['status'])->toBe('switched')
        ->and($status['snapshot']['childStatus'])->toBe('completed')
        ->and($status['snapshot']['bankRecorded'])->toBeTrue()
        ->and($remote->node['address'])->toBe('208.67.220.220')
        ->and($remote->records[NW05_RECORD_NODE]['content'])->toBe('208.67.220.220')
        ->and($remote->records[NW05_RECORD_XHTTP]['content'])->toBe('208.67.220.220')
        ->and($remote->records[NW05_RECORD_NODE]['proxied'])->toBeFalse()
        ->and($remote->records[NW05_RECORD_XHTTP]['proxied'])->toBeTrue()
        ->and($registry->nodeHistory('208.67.220.220')['resource'])->toBe(NW05_NODE)
        ->and($registry->nodeHistory(NW05_OLD_IP)['releasedAt'])->not->toBeNull()
        ->and(nw05MutationCount())->toBe(5);
    $rotation->advance($actor, $intent['id']);
    expect(nw05MutationCount())->toBe(5);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'DELETE' || str_ends_with($request->url(), '/actions/unassign'));
    SmartFloatingIpRotationGuard::assertFree(serverId: 90);
})->with([false, true]);

it('FIP-05C retires only the approved old floating resource after TTL and a real client acceptance, or safely retains it on a failed check', function (string $scenario): void {
    $ready = fip04aReady(false);
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    Queue::fake();
    $remote = nw05ReplacementApi(cloud: fip05bCloud(withOld: true, failDelete: $scenario === 'uncertain_delete'));
    foreach ($remote->records as &$record) {
        $record['content'] = NW05_NEW_IP;
        $record['ttl'] = 600;
    }
    unset($record);
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('host')->with(NW05_OLD_IP)->andReturn(['knownHost' => NW05_OLD_IP.' ssh-ed25519 fixture', 'fingerprint' => 'SHA256:fixture']);
    foreach (['configure', 'inspect'] as $mode) {
        $guest->shouldReceive('run')->once()->with(NW05_OLD_IP, '208.67.220.220', 85, NW05_OLD_IP.' ssh-ed25519 fixture', 'SHA256:fixture', $mode)
            ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
    }
    $retire = in_array($scenario, ['success', 'uncertain_delete'], true);
    if ($retire) {
        $guest->shouldReceive('run')->once()->with(NW05_OLD_IP, NW05_NEW_IP, 81, NW05_OLD_IP.' ssh-ed25519 fixture', 'SHA256:fixture', 'remove')
            ->andReturn(['state' => 'absent', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'not_applicable']);
    }
    $guest->shouldReceive('assertTcpReady')->times($retire ? 2 : 1);
    app()->instance(FloatingIpv4Guest::class, $guest);
    $actor = $ready['actor']->id;
    $registry = app(NetworkIpRegistry::class);
    $registry->capturePrimary('node_management', NW05_NODE, NW05_NEW_IP);
    $rotation = app(ManageSmartFloatingIpRotation::class);
    $intent = $rotation->prepare($actor, NW05_NODE);
    expect($intent['snapshot']['retirement']['id'])->toBe(81);
    $rotation->confirm($actor, $intent['id'], $intent['token']);
    for ($i = 0; $i < 25; $i++) {
        if ($rotation->advance($actor, $intent['id'])) {
            break;
        }
    }
    $status = $rotation->status($actor, $intent['id']);
    expect($status['status'])->toBe('switched')
        ->and($status['snapshot']['retireAfter'] - $status['snapshot']['switchedAt'])->toBe(600)
        ->and(fn () => $rotation->acceptClient($actor, $intent['id']))->toThrow(RuntimeException::class)
        ->and(nw05MutationCount())->toBe(5);
    SmartFloatingIpRotationGuard::assertFree(serverId: 90);

    $this->travel(11)->minutes();
    if ($scenario === 'no_health') {
        expect(fn () => $rotation->acceptClient($actor, $intent['id']))->toThrow(RuntimeException::class)
            ->and($rotation->status($actor, $intent['id'])['status'])->toBe('switched')
            ->and(nw05MutationCount())->toBe(5);
        SmartFloatingIpRotationGuard::assertFree(serverId: 90);

        return;
    }
    $registry->recordRegionalObservation('208.67.220.220', 'clear', now());
    if ($scenario === 'other_dns') {
        $remote->records[NW05_RECORD_PEER] = ['id' => NW05_RECORD_PEER, 'name' => 'other.coreflare.ir',
            'type' => 'A', 'content' => NW05_NEW_IP, 'proxied' => false, 'ttl' => 300];
    }
    $rotation->acceptClient($actor, $intent['id']);
    expect(fn () => $rotation->acceptClient($actor, $intent['id']))->toThrow(RuntimeException::class);
    for ($i = 0; $i < 8; $i++) {
        if ($rotation->advance($actor, $intent['id'])) {
            break;
        }
    }
    $status = $rotation->status($actor, $intent['id']);
    if ($scenario === 'other_dns') {
        expect($status['status'])->toBe('retained')->and(nw05MutationCount())->toBe(5);
        SmartFloatingIpRotationGuard::assertFree(serverId: 90);

        return;
    }

    expect($status['status'])->toBe($scenario === 'uncertain_delete' ? 'review' : 'completed')
        ->and($status['snapshot']['bankRecorded'])->toBeTrue()
        ->and($registry->nodeHistory(NW05_NEW_IP)['releasedAt'])->not->toBeNull()
        ->and($registry->nodeHistory('208.67.220.220')['releasedAt'])->toBeNull()
        ->and(nw05MutationCount())->toBe(7);
    $rotation->advance($actor, $intent['id']);
    expect(nw05MutationCount())->toBe(7);
    Http::assertNotSent(static fn (Request $r): bool => str_contains($r->url(), '/servers/90') && $r->method() !== 'GET');
    SmartFloatingIpRotationGuard::assertFree(serverId: 90);
    if ($scenario === 'uncertain_delete') {
        expect(fn () => app(ManageAdminArianetFloatingIps::class)->prepareOperation($actor, 81, 'delete'))->toThrow(RuntimeException::class);
    }
})->with(['success', 'no_health', 'other_dns', 'uncertain_delete']);

it('rotates a shared ingress once and preserves separate management endpoints', function (bool $sharedManagement): void {
    $ready = fip04aReady(false);
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    Queue::fake();
    $remote = nw05ReplacementApi(cloud: fip05bCloud());
    $peer = $remote->node;
    $peer['uuid'] = NW05_OTHER_NODE;
    $peer['name'] = 'Amsterdam';
    $peer['address'] = $sharedManagement ? 'nl01.coreflare.ir' : '130.94.2.7';
    $remote->nodes[] = $peer;
    $remote->hosts[1]['nodes'] = [NW05_OTHER_NODE];
    if ($sharedManagement) {
        $remote->records[NW05_RECORD_PEER] = [...$remote->records[NW05_RECORD_XHTTP],
            'id' => NW05_RECORD_PEER, 'name' => 'nl01.coreflare.ir', 'proxied' => false];
        $remote->hosts[1]['address'] = 'nl01.coreflare.ir';
        unset($remote->records[NW05_RECORD_XHTTP]);
    }
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('host')->with(NW05_OLD_IP)->andReturn(['knownHost' => NW05_OLD_IP.' ssh-ed25519 fixture', 'fingerprint' => 'SHA256:fixture']);
    foreach (['configure', 'inspect'] as $mode) {
        $guest->shouldReceive('run')->once()->with(NW05_OLD_IP, '208.67.220.220', 85, NW05_OLD_IP.' ssh-ed25519 fixture', 'SHA256:fixture', $mode)
            ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
    }
    $guest->shouldReceive('assertTcpReady')->once()->withArgs(static function (string $ip, array $ports): bool {
        sort($ports);

        return $ip === '208.67.220.220' && $ports === [443, 2222, 8443];
    });
    app()->instance(FloatingIpv4Guest::class, $guest);
    $actor = $ready['actor']->id;
    if ($sharedManagement) {
        DB::table('arianet_cloud_node_links')->insert([
            'cloud_server_id' => 90, 'node_uuid' => NW05_OTHER_NODE,
            'created_by' => $actor, 'updated_by' => $actor,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $registry = app(NetworkIpRegistry::class);
    $registry->capturePrimary('node_management', NW05_NODE, NW05_OLD_IP);
    $registry->capturePrimary('node_management', NW05_OTHER_NODE, $sharedManagement ? NW05_OLD_IP : '130.94.2.7');
    $rotation = app(ManageSmartFloatingIpRotation::class);
    $intent = $rotation->prepare($actor, NW05_NODE);
    expect(array_column($intent['snapshot']['plan']['dnsRecords'], 'hostname'))->toBe($sharedManagement
        ? ['fr.coreflare.ir', 'nl01.coreflare.ir'] : ['fr.coreflare.ir', 'xhttp.coreflare.ir'])
        ->and(nw05MutationCount())->toBe(0);
    $rotation->confirm($actor, $intent['id'], $intent['token']);
    expect($rotation->recent($actor, NW05_OTHER_NODE))->toBe($intent['id'])
        ->and(fn () => SmartFloatingIpRotationGuard::assertFree(nodeUuid: NW05_OTHER_NODE))->toThrow(RuntimeException::class);
    for ($i = 0; $i < 25; $i++) {
        if ($rotation->advance($actor, $intent['id'])) {
            break;
        }
    }

    expect($rotation->status($actor, $intent['id'])['status'])->toBe('switched')
        ->and($remote->records[NW05_RECORD_NODE]['content'])->toBe('208.67.220.220')
        ->and($remote->records[$sharedManagement ? NW05_RECORD_PEER : NW05_RECORD_XHTTP]['content'])->toBe('208.67.220.220')
        ->and($remote->records[$sharedManagement ? NW05_RECORD_PEER : NW05_RECORD_XHTTP]['proxied'])->toBe(! $sharedManagement)
        ->and($remote->nodes[1]['address'])->toBe($peer['address'])
        ->and($remote->node['address'])->toBe($sharedManagement ? 'fr.coreflare.ir' : '208.67.220.220')
        ->and($registry->hasActiveNode('208.67.220.220', NW05_NODE))->toBeTrue()
        ->and($registry->hasActiveNode('208.67.220.220', NW05_OTHER_NODE))->toBe($sharedManagement)
        ->and(nw05MutationCount())->toBe($sharedManagement ? 4 : 5);
    if (! $sharedManagement) {
        expect($registry->hasActiveNode('130.94.2.7', NW05_OTHER_NODE))->toBeTrue();
    }
    SmartFloatingIpRotationGuard::assertFree(serverId: 90);
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'DELETE');
})->with([true, false]);

it('rejects shared management peers in the ordinary single Node replacement path', function (): void {
    $ready = nw05ReplacementReady();
    $remote = nw05ReplacementApi(sharedNodeManagementHostname: true);
    expect(fn () => app(ReplaceAdminNode::class)->preview($ready['actor']->id, $ready['id']))->toThrow(RuntimeException::class)
        ->and(nw05MutationCount())->toBe(0);
});

it('does not buy an address if the approved shared ingress changed before confirmation', function (): void {
    $ready = fip04aReady(false);
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    Queue::fake();
    $remote = nw05ReplacementApi(cloud: fip05bCloud());
    $peer = $remote->node;
    $peer['uuid'] = NW05_OTHER_NODE;
    $peer['name'] = 'Amsterdam';
    $peer['address'] = '130.94.2.7';
    $remote->nodes[] = $peer;
    $remote->hosts[1]['nodes'] = [NW05_OTHER_NODE];
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('host')->with(NW05_OLD_IP)->andReturn(['knownHost' => NW05_OLD_IP.' ssh-ed25519 fixture', 'fingerprint' => 'SHA256:fixture']);
    app()->instance(FloatingIpv4Guest::class, $guest);
    $actor = $ready['actor']->id;
    $rotation = app(ManageSmartFloatingIpRotation::class);
    $intent = $rotation->prepare($actor, NW05_NODE);
    $remote->hosts[1]['nodes'] = [NW05_NODE];
    expect(fn () => $rotation->confirm($actor, $intent['id'], $intent['token']))->toThrow(RuntimeException::class)
        ->and(nw05MutationCount())->toBe(0);
    Queue::assertNothingPushed();
});

it('shows the specific smart rotation preflight failure and recovery actions without a purchase', function (bool $quota): void {
    fip04aReady(false);
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    config()->set('telegram_notifications.operational_alerts_enabled', false);
    Log::spy();
    $cloud = fip05bCloud();
    nw05ReplacementApi(cloud: static function (Request $request) use ($cloud) {
        if (str_ends_with($request->url(), '/limits')) {
            return Http::response(['data' => [['datacenter' => 'ovh', 'limits' => [
                ['resource' => 'floating_ips', 'used' => 5, 'limit' => 5],
            ]]]]);
        }

        return $cloud($request);
    });
    if (! $quota) {
        config()->set('services.cloudflare.dns_writes_enabled', false);
    }
    $bot = Nutgram::fake();
    require base_path('app/Interfaces/Telegram/routes/admin.php');
    $bot->setCommonUser(TelegramUser::make(985501, false, 'Root'));
    $bot->setCommonChat(Chat::make(985501, ChatType::PRIVATE));
    $bot->hearCallbackQueryData('f5:pick:'.NW05_NODE.':0')->reply()
        ->assertRaw(static function (NutgramRequest $request) use ($quota): bool {
            $payload = FakeNutgram::getActualData($request);
            $rich = is_string($payload['rich_message'] ?? null)
                ? json_decode($payload['rich_message'], true, flags: JSON_THROW_ON_ERROR)
                : ($payload['rich_message'] ?? []);
            $html = (string) ($rich['html'] ?? $payload['text'] ?? '');
            $buttons = json_encode($payload['reply_markup'] ?? [], JSON_THROW_ON_ERROR);

            return str_contains($html, $quota ? 'Floating IPv4 quota is exhausted.' : 'Cloudflare writes are disabled.')
                && str_contains($html, $quota ? 'سهمیه آی‌پی شناور این دیتاسنتر پر شده است.' : 'مجوز تغییر DNS غیرفعال است.')
                && str_contains($buttons, 'f5:begin:'.NW05_NODE)
                && str_contains($buttons, 'fip:list:1')
                && str_contains($buttons, 'syslog:list:all:1')
                && ! str_contains($buttons, 'f5:confirm:')
                && ! str_contains($html, 'fip04a-test-token');
        }, index: 1);

    expect(nw05MutationCount())->toBe(0)
        ->and(DB::table('arianet_cloud_floating_operations')->where('operation', 'rotation')->count())->toBe(0);
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message, array $context): bool => $message === 'denagate.operation.cloud_operation'
        && ($context['diagnostic'] ?? null) === ($quota ? 'Floating IPv4 quota is exhausted.' : 'Cloudflare writes are disabled.'))
        ->once();
})->with([true, false]);

it('releases a deleted former server coordination only for a verified current owner', function (string $scenario): void {
    $ready = fip04aReady(false);
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    Queue::fake();
    $cloud = fip05bCloud();
    nw05ReplacementApi(cloud: static function (Request $request) use ($cloud, $scenario) {
        if (str_ends_with($request->url(), '/servers/92')) {
            return match ($scenario) {
                'missing', 'uncertain_step', 'unknown_result' => Http::response(['code' => 'not_found'], 404),
                'unavailable' => Http::response([], 503),
                default => Http::response(['data' => ['id' => 92, 'ipv4' => '4.4.4.4', 'status' => 'running']]),
            };
        }

        return $cloud($request);
    });
    $actor = $ready['actor']->id;
    $checkpoint = $scenario === 'uncertain_step' ? json_encode([
        'mode' => 'automatic-ipv4', 'stage' => 'applying',
        'steps' => [['kind' => 'node', 'state' => 'uncertain']],
    ], JSON_THROW_ON_ERROR) : null;
    $id = DB::table('arianet_cloud_ipv4_changes')->insertGetId([
        'cloud_server_id' => 92, 'active_server_id' => 92, 'actor_user_id' => $actor,
        'token_hash' => str_repeat('a', 64), 'snapshot_hash' => str_repeat('b', 64),
        'old_ipv4' => NW05_OLD_IP, 'new_ipv4' => '4.4.4.4',
        'fee_rials' => 0, 'free_left' => 1,
        'status' => $scenario === 'unknown_result' ? 'needs_review' : 'awaiting_coordination',
        'coordination_state' => $checkpoint, 'action_id' => 700,
        'expires_at' => now()->subDay(), 'created_at' => now()->subDays(2), 'updated_at' => now()->subDay(),
    ]);
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    if ($scenario === 'missing') {
        $guest->shouldReceive('host')->once()->with(NW05_OLD_IP)
            ->andReturn(['knownHost' => NW05_OLD_IP.' ssh-ed25519 fixture', 'fingerprint' => 'SHA256:fixture']);
    } else {
        $guest->shouldNotReceive('host');
    }
    app()->instance(FloatingIpv4Guest::class, $guest);
    $rotation = app(ManageSmartFloatingIpRotation::class);

    // Without verified current ownership the generic IP guard must not retire history.
    expect(fn () => ManageAdminArianetOperations::assertNoHostOperation(NW05_OLD_IP))->toThrow(RuntimeException::class);
    if ($scenario === 'missing') {
        $intent = $rotation->prepare($actor, NW05_NODE);
        expect($intent['snapshot']['serverId'])->toBe(90);
    } else {
        expect(fn () => $rotation->prepare($actor, NW05_NODE))->toThrow(RuntimeException::class);
    }
    $saved = DB::table('arianet_cloud_ipv4_changes')->find($id);
    expect($saved->status)->toBe(match ($scenario) {
        'missing' => 'superseded',
        'unknown_result' => 'needs_review',
        default => 'awaiting_coordination',
    })->and($saved->active_server_id)->toBe($scenario === 'missing' ? null : 92)
        ->and($saved->old_ipv4)->toBe(NW05_OLD_IP)
        ->and($saved->new_ipv4)->toBe('4.4.4.4')
        ->and($saved->action_id)->toBe(700)
        ->and(nw05MutationCount())->toBe(0);
    Queue::assertNothingPushed();
})->with(['missing', 'live', 'unavailable', 'uncertain_step', 'unknown_result']);

it('releases the rotation when a queued preflight fails before the purchase', function (): void {
    $ready = fip04aReady(false);
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    Queue::fake();
    nw05ReplacementApi(cloud: fip05bCloud());
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('host')->with(NW05_OLD_IP)->andReturn([
        'knownHost' => NW05_OLD_IP.' ssh-ed25519 fixture', 'fingerprint' => 'SHA256:fixture',
    ]);
    app()->instance(FloatingIpv4Guest::class, $guest);
    $actor = $ready['actor']->id;
    $rotation = app(ManageSmartFloatingIpRotation::class);
    $intent = $rotation->prepare($actor, NW05_NODE);
    $rotation->confirm($actor, $intent['id'], $intent['token']);
    config()->set('services.cloudflare.dns_writes_enabled', false);

    expect($rotation->advance($actor, $intent['id']))->toBeTrue()
        ->and($rotation->status($actor, $intent['id'])['status'])->toBe('failed')
        ->and($rotation->status($actor, $intent['id'])['snapshot']['reviewStage'])->toBe('queued')
        ->and(DB::table('arianet_cloud_floating_operations')->where('id', $intent['id'])->value('active_key'))->toBeNull()
        ->and(DB::table('arianet_cloud_floating_operations')->where('operation', 'create')->count())->toBe(0);
    SmartFloatingIpRotationGuard::assertFree(serverId: 90);
    config()->set('services.cloudflare.dns_writes_enabled', true);
    expect($rotation->prepare($actor, NW05_NODE)['id'])->not->toBe($intent['id'])
        ->and(nw05MutationCount())->toBe(0);
});

it('replaces an abandoned unconfirmed smart rotation preview without another reservation', function (): void {
    $ready = fip04aReady(false);
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    Queue::fake();
    nw05ReplacementApi(cloud: fip05bCloud());
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('host')->with(NW05_OLD_IP)->andReturn([
        'knownHost' => NW05_OLD_IP.' ssh-ed25519 fixture', 'fingerprint' => 'SHA256:fixture',
    ]);
    app()->instance(FloatingIpv4Guest::class, $guest);
    $actor = $ready['actor']->id;
    $rotation = app(ManageSmartFloatingIpRotation::class);
    $first = $rotation->prepare($actor, NW05_NODE);
    $second = $rotation->prepare($actor, NW05_NODE);

    expect($rotation->status($actor, $first['id'])['status'])->toBe('expired')
        ->and($rotation->status($actor, $second['id'])['status'])->toBe('prepared')
        ->and(DB::table('arianet_cloud_floating_operations')->whereNotNull('active_key')->count())->toBe(1)
        ->and(fn () => $rotation->confirm($actor, $first['id'], $first['token']))->toThrow(RuntimeException::class)
        ->and(nw05MutationCount())->toBe(0);
    Queue::assertNothingPushed();
});

it('continues a durable ready transfer after a transient read but never replays an interrupted claimed target', function (bool $claimed): void {
    $ready = fip04aReady(false);
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    Queue::fake();
    $cloud = fip05bCloud();
    $failRead = false;
    $remote = nw05ReplacementApi(cloud: static function (Request $request) use ($cloud, &$failRead) {
        if ($failRead && $request->method() === 'GET' && str_ends_with($request->url(), '/floating-ips/85')) {
            return Http::response([], 503);
        }

        return $cloud($request);
    });
    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('host')->with(NW05_OLD_IP)->andReturn([
        'knownHost' => NW05_OLD_IP.' ssh-ed25519 fixture', 'fingerprint' => 'SHA256:fixture',
    ]);
    foreach (['configure', 'inspect'] as $mode) {
        $guest->shouldReceive('run')->once()->with(NW05_OLD_IP, '208.67.220.220', 85, NW05_OLD_IP.' ssh-ed25519 fixture', 'SHA256:fixture', $mode)
            ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
    }
    $guest->shouldReceive('assertTcpReady')->once();
    app()->instance(FloatingIpv4Guest::class, $guest);
    $actor = $ready['actor']->id;
    $rotation = app(ManageSmartFloatingIpRotation::class);
    $ops = app(ManageAdminArianetFloatingIps::class);
    $intent = $rotation->prepare($actor, NW05_NODE);
    $rotation->confirm($actor, $intent['id'], $intent['token']);
    $childId = null;
    $snapshot = [];
    for ($i = 0; $i < 25; $i++) {
        expect($rotation->advance($actor, $intent['id']))->toBeFalse();
        $parent = $rotation->status($actor, $intent['id']);
        if ($parent['status'] !== 'activating') {
            continue;
        }
        $childId = $parent['snapshot']['childId'];
        $snapshot = $ops->status($actor, $childId)['snapshot'];
        if (($snapshot['transferState']['dnsRecords'][0]['stage'] ?? null) === 'verified') {
            break;
        }
    }
    expect($childId)->not->toBeNull()
        ->and(array_column($snapshot['transferState']['dnsRecords'], 'stage'))->toBe(['verified', 'ready'])
        ->and(nw05MutationCount())->toBe(3);
    Cache::forget('nw05:state:'.$snapshot['cutoverId']);

    if ($claimed) {
        // Simulate process death after the next target was durably claimed.
        // Even a still-old GET value must not authorize repeating its PATCH.
        $snapshot['transferState']['dnsRecords'][1]['stage'] = 'uncertain';
        DB::table('arianet_cloud_floating_operations')->where('id', $childId)->update([
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);
        expect($rotation->advance($actor, $intent['id']))->toBeFalse()
            ->and($ops->status($actor, $childId)['status'])->toBe('uncertain');
        expect($rotation->advance($actor, $intent['id']))->toBeTrue();
        $rotation->inspect($actor, $intent['id']);
        expect($rotation->status($actor, $intent['id'])['status'])->toBe('review')
            ->and(nw05MutationCount())->toBe(3)
            ->and($remote->records[NW05_RECORD_XHTTP]['content'])->toBe(NW05_OLD_IP);

        return;
    }

    $failRead = true;
    $delay = null;
    expect($rotation->advance($actor, $intent['id'], $delay))->toBeFalse()
        ->and($delay)->toBe(10)
        ->and($ops->status($actor, $childId)['status'])->toBe('reserved')
        ->and(array_column($ops->status($actor, $childId)['snapshot']['transferState']['dnsRecords'], 'stage'))->toBe(['verified', 'ready'])
        ->and(nw05MutationCount())->toBe(3);
    $failRead = false;
    for ($i = 0; $i < 10; $i++) {
        if ($rotation->advance($actor, $intent['id'], $delay)) {
            break;
        }
        expect($delay)->toBe(1);
    }
    expect($rotation->status($actor, $intent['id'])['status'])->toBe('switched')
        ->and(nw05MutationCount())->toBe(5);
})->with([false, true]);


it('rotates only the chosen floating ingress on a server with two floating addresses and preserves the management IP', function (bool $failDnsWrite): void {
    $ready = fip04aReady();
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    Queue::fake();
    $remote = nw05ReplacementApi(emptyMembership: true, directIpNode: true, failDnsWrite: $failDnsWrite,
        cloud: fip05bCloud(withOld: true, withSibling: true));
    $remote->hosts[0]['address'] = 'fr.coreflare.ir';
    foreach ($remote->records as &$record) {
        $record['content'] = NW05_NEW_IP;
        $record['ttl'] = 300;
    }
    unset($record);
    $remote->hosts[] = [...$remote->hosts[0], 'uuid' => NW05_HOST_OTHER, 'address' => 'ae1.coreflare.ir'];
    $remote->records[NW05_RECORD_PEER] = [...$remote->records[NW05_RECORD_NODE],
        'id' => NW05_RECORD_PEER, 'name' => 'ae1.coreflare.ir', 'content' => '9.9.9.9'];

    $guest = Mockery::mock(FloatingIpv4Guest::class);
    $guest->shouldReceive('host')->with(NW05_OLD_IP)->andReturn([
        'knownHost' => NW05_OLD_IP.' ssh-ed25519 fixture', 'fingerprint' => 'SHA256:fixture',
    ]);
    foreach (['configure', 'inspect'] as $mode) {
        $guest->shouldReceive('run')->once()->with(NW05_OLD_IP, '208.67.220.220', 85, NW05_OLD_IP.' ssh-ed25519 fixture', 'SHA256:fixture', $mode)
            ->andReturn(['state' => 'managed', 'interface' => 'ens3', 'os' => 'ubuntu', 'reachability' => 'verified']);
    }
    $guest->shouldReceive('assertTcpReady')->once();
    app()->instance(FloatingIpv4Guest::class, $guest);
    $actor = $ready['actor']->id;
    $registry = app(NetworkIpRegistry::class);
    $registry->capturePrimary(NetworkIpRegistry::NODE_RESOURCE, NW05_NODE, NW05_OLD_IP);
    $registry->assign(NW05_NEW_IP, NetworkIpRegistry::INGRESS_RESOURCE, '81');
    $rotation = app(ManageSmartFloatingIpRotation::class);
    $ops = app(ManageAdminArianetFloatingIps::class);
    expect(array_column($ops->rotationAddresses($actor, NW05_NODE)['items'], 'id'))->toBe([0, 81, 82]);
    $intent = $rotation->prepare($actor, NW05_NODE, 81);
    expect($intent['snapshot']['currentIp'])->toBe(NW05_NEW_IP)
        ->and($intent['snapshot']['sourceId'])->toBe(81)
        ->and($intent['snapshot']['nodeUuids'])->toBe([])
        ->and(array_column($intent['snapshot']['plan']['dnsRecords'], 'hostname'))->toBe(['fr.coreflare.ir', 'xhttp.coreflare.ir'])
        ->and(nw05MutationCount())->toBe(0);
    $rotation->confirm($actor, $intent['id'], $intent['token']);
    for ($i = 0; $i < 25; $i++) {
        if ($rotation->advance($actor, $intent['id'])) {
            break;
        }
    }
    $result = $rotation->status($actor, $intent['id']);
    expect($remote->node['address'])->toBe(NW05_OLD_IP)
        ->and($remote->records[NW05_RECORD_PEER]['content'])->toBe('9.9.9.9')
        ->and($registry->hasActiveNode(NW05_OLD_IP, NW05_NODE))->toBeTrue()
        ->and($registry->hasActiveNode('208.67.220.220', NW05_NODE))->toBeFalse();
    Http::assertNotSent(static fn (Request $request): bool => $request->method() === 'PATCH' && str_starts_with($request->url(), 'https://rw.nw05.test/'));
    if ($failDnsWrite) {
        expect($result['status'])->toBe('review')
            ->and($registry->hasActiveIngress('208.67.220.220', 85))->toBeFalse()
            ->and(nw05MutationCount())->toBe(3);
        $rotation->inspect($actor, $intent['id']);
        expect(nw05MutationCount())->toBe(3);

        return;
    }
    expect($result['status'])->toBe('switched')
        ->and($remote->records[NW05_RECORD_NODE]['content'])->toBe('208.67.220.220')
        ->and($remote->records[NW05_RECORD_XHTTP]['content'])->toBe('208.67.220.220')
        ->and($registry->hasActiveIngress('208.67.220.220', 85))->toBeTrue()
        ->and($registry->nodeHistory('208.67.220.220'))->toBeNull()
        ->and(app(ReadNetworkIpRegistry::class)->search($actor, '208.67.220.220')['items'][0]['type'])->toBe(NetworkIpRegistry::INGRESS_RESOURCE)
        ->and(nw05MutationCount())->toBe(4);
    $registry->recordRegionalObservation('208.67.220.220', 'clear', now());
    expect(ManageSmartFloatingIpRotation::regionalClear($result['snapshot']))->toBeTrue();
})->with([false, true]);

it('selects primary management alone and rejects an unowned selection or an unused floating address before purchase', function (): void {
    $ready = fip04aReady();
    config()->set('services.arianet_cloud.smart_rotation_enabled', true);
    $remote = nw05ReplacementApi(emptyMembership: true, directIpNode: true, cloud: fip05bCloud(withOld: true, withSibling: true));
    $remote->records[NW05_RECORD_NODE]['content'] = NW05_NEW_IP;
    $remote->records[NW05_RECORD_XHTTP]['content'] = NW05_NEW_IP;
    $actor = $ready['actor']->id;
    $ops = app(ManageAdminArianetFloatingIps::class);
    $plan = $ops->rotationSource($actor, NW05_NODE, 0)['plan'];
    expect(array_column($plan['nodes'], 'uuid'))->toBe([NW05_NODE])
        ->and(array_column($plan['directHosts'], 'uuid'))->toBe([NW05_HOST_REALITY])
        ->and($plan['dnsRecords'])->toBe([])
        ->and(fn () => $ops->rotationSource($actor, NW05_NODE, 83))->toThrow(RuntimeException::class)
        ->and(fn () => $ops->rotationSource($actor, NW05_NODE, 82))->toThrow(RuntimeException::class)
        ->and(nw05MutationCount())->toBe(0);
});
