<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudActionFailed;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudReadClient;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteClient;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteRejected;
use App\Modules\Provisioning\Infrastructure\NodeSetup\FloatingIpv4Guest;
use App\Modules\Provisioning\Jobs\ContinueFloatingIpAssignmentJob;
use App\Modules\Provisioning\Jobs\ProviderQueueConnection;
use App\Support\CriticalOperationLog;
use App\Support\Health\NodeTcpProbe;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Floating resources may exist without a server. A small independent journal
 * reuses the established durable intent/one-shot dispatch/GET verification pattern.
 */
final readonly class ManageAdminArianetFloatingIps
{
    private const TABLE = 'arianet_cloud_floating_operations';

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private ArianetCloudReadClient $read,
        private ArianetCloudWriteClient $write,
        private ReadAdminArianetCloud $inventory,
        private FloatingIpv4Guest $guest,
        private ReplaceAdminNode $replacement,
        private ManageAdminArianetCloudLinks $links,
    ) {}

    public static function enabled(): bool
    {
        return config('services.arianet_cloud.floating_operations_enabled') === true
            && filled(config('services.arianet_cloud.read_token'));
    }

    public static function guestEnabled(): bool
    {
        return config('services.arianet_cloud.floating_guest_enabled') === true
            && filled(config('services.arianet_cloud.read_token'));
    }

    public static function activationEnabled(): bool
    {
        return self::guestEnabled() && config('services.remnawave.writes_enabled') === true;
    }

    /**
     * Match the current Node endpoint to an exact Cloud primary or assigned
     * floating address. Names alone and conflicting local links are insufficient.
     *
     * @param  list<string>  $sharedNodes
     * @return array{uuid:string,currentIp:string,serverId:int,primaryIp:string,sourceId:?int,items:list<array<string,mixed>>}
     */
    public function activationCandidates(int $actor, string $uuid, array $sharedNodes = []): array
    {
        $this->access->handle($actor);
        if (! self::activationEnabled()) {
            throw new RuntimeException('Floating IPv4 activation is disabled.');
        }
        $node = $this->replacement->currentIpv4($actor, $uuid);

        return $this->matchActivation($actor, $node['uuid'], $node['ip'], $sharedNodes);
    }

    /** @return array{plan:array<string,mixed>,match:array<string,mixed>} */
    public function rotationSource(int $actor, string $uuid, ?int $selection = null): array
    {
        $this->access->handle($actor);
        if (! self::activationEnabled()) {
            throw new RuntimeException('Floating IPv4 activation is disabled.');
        }
        if ($selection !== null) {
            $scope = $this->rotationAddresses($actor, $uuid);
            $selected = collect($scope['items'])->firstWhere('id', $selection);
            if (! is_array($selected)) {
                throw new RuntimeException('Selected rotation address is unverified.');
            }
            $match = $this->matchReadyAddresses($uuid, $selected['ip'], $scope['inventory'], shared: true);
            if ($match['serverId'] !== $scope['serverId']) {
                throw new RuntimeException('Selected rotation address is unverified.');
            }
            $plan = $this->replacement->previewScopedAddress($actor, $uuid, $selected['ip'], null, array_column($scope['items'], 'ip'));
            $this->links->assertSharedCompatible($actor, $match['serverId'], $plan['serverNodeUuids']);

            return ['plan' => $plan, 'match' => $match];
        }

        $plan = $this->replacement->previewSource($actor, $uuid, shared: true);

        return ['plan' => $plan, 'match' => $this->matchActivation($actor, $plan['node']['uuid'], $plan['oldIp'], array_column($plan['nodes'] ?? [], 'uuid'))];
    }

    /** Exact provider-owned addresses on the anchor Node's server.
     *
     * @return array{serverId:int,managementIp:string,items:list<array{id:int,ip:string}>,inventory:array<string,mixed>}
     */
    public function rotationAddresses(int $actor, string $uuid): array
    {
        $this->access->handle($actor);
        if (! self::activationEnabled()) {
            throw new RuntimeException('Floating IPv4 activation is disabled.');
        }
        $node = $this->replacement->currentIpv4($actor, $uuid);
        $inventory = $this->inventory->floatingSwitchInventory($actor);
        $match = $this->matchReadyAddresses($uuid, $node['ip'], $inventory, shared: true);
        $items = [['id' => 0, 'ip' => $match['primaryIp']]];
        $server = collect($inventory['servers'])->firstWhere('id', $match['serverId']);
        foreach ($inventory['floating'] as $entry) {
            if ($entry['serverId'] === $match['serverId'] && $entry['type'] === 'ipv4'
                && $entry['datacenter'] === ($server['datacenter'] ?? null)
                && self::publicIpv4($entry['ip']) && $entry['ip'] !== $match['primaryIp']) {
                $items[] = ['id' => $entry['id'], 'ip' => $entry['ip']];
            }
        }

        return ['serverId' => $match['serverId'], 'managementIp' => $node['ip'], 'items' => $items, 'inventory' => $inventory];
    }

    /**
     * Reuse the already audited management endpoint within this execution.
     *
     * @param  list<string>  $sharedNodes
     * @return array{uuid:string,currentIp:string,serverId:int,primaryIp:string,sourceId:?int,items:list<array<string,mixed>>}
     */
    private function matchActivation(int $actor, string $uuid, string $ip, array $sharedNodes): array
    {
        $result = $this->matchReadyAddresses($uuid, $ip, $this->inventory->floatingSwitchInventory($actor), shared: $sharedNodes !== []);
        if ($sharedNodes !== []) {
            $this->links->assertSharedCompatible($actor, $result['serverId'], $sharedNodes);
        }

        return $result;
    }

    /**
     * Internal inventory matcher shared by the root-only selection and scheduled
     * probes. No remote writes or inferred Node allocations.
     *
     * @param  array{servers:list<array<string,mixed>>,floating:list<array<string,mixed>>}  $inventory
     * @return array{uuid:string,currentIp:string,serverId:int,primaryIp:string,sourceId:?int,items:list<array<string,mixed>>}
     */
    private function matchReadyAddresses(string $uuid, string $currentIp, array $inventory, bool $shared = false): array
    {
        $servers = [];
        $sources = [];
        foreach ($inventory['servers'] as $server) {
            if ($server['ipv4'] === $currentIp) {
                $sources[] = ['serverId' => $server['id'], 'sourceId' => null];
            }
            $servers[$server['id']] = $server;
        }
        foreach ($inventory['floating'] as $ip) {
            if ($ip['type'] === 'ipv4' && $ip['ip'] === $currentIp && $ip['serverId'] !== null) {
                $sources[] = ['serverId' => $ip['serverId'], 'sourceId' => $ip['id']];
            }
        }
        if (count($sources) !== 1) {
            throw new RuntimeException('Current Node is not uniquely matched to a Cloud server.');
        }
        $source = $sources[0];
        $server = $servers[$source['serverId']] ?? null;
        if ($server === null || $server['status'] !== 'running' || ! self::publicIpv4($server['ipv4'])) {
            throw new RuntimeException('Matched Cloud server is unavailable.');
        }
        if (! $shared && ! $this->links->inventoryCompatible($server['id'], $uuid)) {
            throw new RuntimeException('Cloud Node link contradicts the selected address.');
        }
        $candidates = array_values(array_filter($inventory['floating'], static fn (array $ip): bool => $ip['type'] === 'ipv4' && $ip['serverId'] === $server['id'] && $ip['datacenter'] === $server['datacenter']
            && $ip['ip'] !== $currentIp && $ip['ip'] !== $server['ipv4'] && self::publicIpv4($ip['ip'])));
        // A successful configure receipt is required. Fresh OS/SSH verification
        // still happens at confirmation, so the list is not a health guarantee.
        $ids = array_column($candidates, 'id');
        if ($source['sourceId'] !== null) {
            $ids[] = $source['sourceId'];
        }
        $latest = $this->latestGuestReceipts($ids);
        $items = [];
        if ($source['sourceId'] !== null) {
            $receipt = $latest[$source['sourceId']] ?? null;
            if ($receipt !== null && in_array($receipt->operation, ['configure', 'assign'], true)) {
                $saved = self::decode($receipt->snapshot);
                if (($saved['serverId'] ?? null) === $server['id'] && ($saved['targetIp'] ?? null) === $server['ipv4']
                    && ($saved['ip'] ?? null) === $currentIp && ($saved['guestResult']['state'] ?? null) === 'managed') {
                    $items[] = ['id' => 0, 'ip' => $server['ipv4'], 'serverId' => $server['id'], 'datacenter' => $server['datacenter']];
                }
            }
        }
        foreach ($candidates as $ip) {
            $receipt = $latest[$ip['id']] ?? null;
            if ($receipt !== null && in_array($receipt->operation, ['configure', 'assign'], true)) {
                $saved = self::decode($receipt->snapshot);
                if (($saved['serverId'] ?? null) === $server['id'] && ($saved['targetIp'] ?? null) === $server['ipv4']
                    && ($saved['ip'] ?? null) === $ip['ip'] && ($saved['guestResult']['state'] ?? null) === 'managed') {
                    $items[] = $ip;
                }
            }
        }

        return ['uuid' => $uuid, 'currentIp' => $currentIp, 'serverId' => $server['id'],
            'primaryIp' => $server['ipv4'], 'sourceId' => $source['sourceId'], 'items' => $items];
    }

    /**
     * Scheduled read-only discovery. Only the regional monitor's verified
     * current service endpoints can seed candidate discovery. An inactive
     * address is never recorded as a Node allocation by this method.
     *
     * @param  array<string,array{ip:string,port:int}>  $active
     * @return list<array{uuid:string,serverId:int,ip:string,port:int}>
     */
    public function standbyProbeTargets(array $active): array
    {
        if (! self::guestEnabled() || $active === []
            || ! DB::table(self::TABLE)->where('operation', 'configure')->where('status', 'completed')->exists()) {
            return [];
        }
        $inventory = $this->inventory->floatingSwitchInventoryForMonitoring();
        $activeIps = array_fill_keys(array_column($active, 'ip'), true);
        $matches = [];
        $serverCounts = [];
        foreach ($active as $uuid => $endpoint) {
            try {
                $match = $this->matchReadyAddresses($uuid, $endpoint['ip'], $inventory);
            } catch (RuntimeException) {
                continue;
            }
            $server = $match['serverId'];
            $serverCounts[$server] = ($serverCounts[$server] ?? 0) + 1;
            $matches[] = ['match' => $match, 'port' => $endpoint['port']];
        }
        $targets = [];
        $ambiguous = [];
        foreach ($matches as $entry) {
            $match = $entry['match'];
            if ($serverCounts[$match['serverId']] !== 1) {
                continue;
            }
            foreach ($match['items'] as $candidate) {
                $address = $candidate['ip'];
                if (isset($activeIps[$address]) || ! NodeTcpProbe::approvedPublicIpv4($address)) {
                    continue;
                }
                if (isset($targets[$address])) {
                    $ambiguous[$address] = true;
                }
                $targets[$address] = [
                    'uuid' => $match['uuid'], 'serverId' => $match['serverId'],
                    'ip' => $address, 'port' => $entry['port'],
                ];
            }
        }

        return array_values(array_diff_key($targets, $ambiguous));
    }

    /** @param list<int> $ids
     * @return array<int,object>
     */
    private function latestGuestReceipts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $latest = DB::table(self::TABLE)->whereIn('floating_id', $ids)
            ->where(function ($query): void {
                $query->whereIn('operation', ['configure', 'remove'])
                    ->orWhere(function ($assignment): void {
                        $assignment->where('operation', 'assign')->where('snapshot->integratedAssignment', true);
                    });
            })->where('status', 'completed')
            ->groupBy('floating_id')->selectRaw('MAX(id)');
        $rows = DB::table(self::TABLE)->whereIn('id', $latest)->get();
        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row->floating_id] = $row;
        }

        return $result;
    }

    /** @return array{id:int,token:string,snapshot:array<string,mixed>} */
    public function prepareActivation(int $actor, string $uuid, int $id, ?int $rotationId = null, ?int $selection = null): array
    {
        $this->access->handle($actor);
        if (! self::activationEnabled()) {
            throw new RuntimeException('Floating IPv4 activation is disabled.');
        }
        $plan = null;
        $target = null;
        if ($rotationId !== null && $id > 0) {
            $target = $this->guestSnapshot($id);
            if ($selection !== null) {
                ['plan' => $sourcePlan, 'match' => $candidates] = $this->rotationSource($actor, $uuid, $selection);
                $scope = $this->rotationAddresses($actor, $uuid);
                $plan = $this->replacement->previewScopedAddress($actor, $uuid, $sourcePlan['oldIp'], $target['ip'], array_column($scope['items'], 'ip'));
                $this->links->assertSharedCompatible($actor, $candidates['serverId'], $plan['serverNodeUuids']);
            } else {
                $plan = $this->replacement->previewTarget($actor, ['uuid' => $uuid], $target['ip'], shared: true);
                $candidates = $this->matchActivation($actor, $plan['node']['uuid'], $plan['oldIp'], array_column($plan['nodes'] ?? [], 'uuid'));
            }
        } else {
            $candidates = $this->activationCandidates($actor, $uuid);
        }
        $selected = collect($candidates['items'])->firstWhere('id', $id);
        if (! is_array($selected)) {
            throw new RuntimeException('Selected Floating IPv4 is not ready on the same server.');
        }
        $primary = $id === 0;
        $resourceId = $primary ? $candidates['sourceId'] : $id;
        if ($resourceId === null) {
            throw new RuntimeException('Primary return requires an assigned Floating IPv4 source.');
        }
        $target ??= $this->guestSnapshot($resourceId);
        if ($target['serverId'] !== $candidates['serverId'] || $target['targetIp'] !== $candidates['primaryIp']
            || $target['ip'] !== ($primary ? $candidates['currentIp'] : $selected['ip'])) {
            throw new RuntimeException('Floating IPv4 assignment changed.');
        }
        $receipt = $this->latestGuestReceipts([$resourceId])[$resourceId] ?? null;
        if ($receipt === null || ! in_array($receipt->operation, ['configure', 'assign'], true)) {
            throw new RuntimeException('Floating IPv4 lacks a verified guest configuration.');
        }
        $saved = self::decode($receipt->snapshot);
        foreach (['id', 'ip', 'datacenter', 'serverId', 'targetIp'] as $key) {
            if (($saved[$key] ?? null) !== $target[$key]) {
                throw new RuntimeException('Guest configuration does not match the live Cloud assignment.');
            }
        }
        if (! is_string($saved['knownHost'] ?? null) || ! is_string($saved['fingerprint'] ?? null)
            || ($saved['guestResult']['state'] ?? null) !== 'managed') {
            throw new RuntimeException('Floating IPv4 SSH identity or guest configuration is unverified.');
        }
        $plan ??= $this->replacement->previewTarget($actor, ['uuid' => $uuid], $selected['ip'], shared: $rotationId !== null);
        if ($plan['oldIp'] !== $candidates['currentIp'] || $plan['node']['disabled'] === true) {
            throw new RuntimeException('Node changed during Floating IPv4 preview.');
        }
        if ($plan['dnsRecords'] !== [] && config('services.cloudflare.dns_writes_enabled') !== true) {
            throw new RuntimeException('Cloudflare writes are disabled.');
        }
        unset($plan['hostInventory']);
        if ($primary) {
            $target['ip'] = $target['targetIp'];
        }
        $snapshot = $target + ['destinationPrimary' => $primary, 'sourceId' => $candidates['sourceId'], 'knownHost' => $saved['knownHost'],
            'fingerprint' => $saved['fingerprint'], 'cutoverId' => bin2hex(random_bytes(16)), 'cutover' => $plan];

        if ($rotationId !== null) {
            $snapshot['rotationId'] = $rotationId;
        }
        SmartFloatingIpRotationGuard::assertFree(serverId: $snapshot['serverId'], floatingId: $resourceId, except: $rotationId);

        return $this->prepare($actor, 'activate', $resourceId, 'ip:'.$resourceId, bin2hex(random_bytes(12)), $snapshot);
    }

    /**
     * Only a previously configured, unprotected old Floating IPv4 may be
     * included in the original retirement approval.
     *
     * @return array<string,mixed>
     */
    public function retirementSource(int $actor, int $id): array
    {
        $this->access->handle($actor);
        $source = $this->guestSnapshot($id);
        $receipt = $this->latestGuestReceipts([$id])[$id] ?? null;
        if ($source['protected'] || $receipt === null || ! in_array($receipt->operation, ['configure', 'assign'], true)) {
            throw new RuntimeException('Old Floating IPv4 is protected or lacks an owned configuration.');
        }
        $saved = self::decode($receipt->snapshot);
        foreach (['id', 'ip', 'datacenter', 'serverId', 'targetIp'] as $key) {
            if (($saved[$key] ?? null) !== $source[$key]) {
                throw new RuntimeException('Old Floating IPv4 configuration identity changed.');
            }
        }
        if (($saved['guestResult']['state'] ?? null) !== 'managed' || ! is_string($saved['fingerprint'] ?? null)) {
            throw new RuntimeException('Old Floating IPv4 configuration is unverified.');
        }

        return $source + ['fingerprint' => $saved['fingerprint']];
    }

    private static function isGuest(string $operation): bool
    {
        return in_array($operation, ['configure', 'remove'], true);
    }

    /** @return array{id:int,token:string,snapshot:array<string,mixed>} */
    public function prepareGuest(int $actor, int $id, string $operation, ?string $expectedFingerprint = null, ?int $rotationId = null): array
    {
        $this->access->handle($actor);
        if (! self::guestEnabled() || ! self::isGuest($operation)) {
            throw new RuntimeException('Floating IPv4 guest operations are disabled or invalid.');
        }
        $snapshot = $this->guestSnapshot($id);
        SmartFloatingIpRotationGuard::assertFree(serverId: $snapshot['serverId'], floatingId: $id, except: $rotationId);
        if ($rotationId !== null) {
            $snapshot['rotationId'] = $rotationId;
        }
        $host = $this->guest->host($snapshot['targetIp']);
        if ($expectedFingerprint !== null && ! hash_equals($expectedFingerprint, $host['fingerprint'])) {
            throw new RuntimeException('Approved primary SSH identity changed.');
        }

        return $this->prepare($actor, $operation, $id, 'ip:'.$id, bin2hex(random_bytes(12)),
            $snapshot + ['knownHost' => $host['knownHost'], 'fingerprint' => $host['fingerprint']]);
    }

    /** @return array{id:int,token:string,snapshot:array<string,mixed>} */
    public function preparePurchase(int $actor, string $datacenter, ?int $rotationId = null): array
    {
        $this->guard($actor);
        $token = bin2hex(random_bytes(12));
        $quote = $this->inventory->floatingPurchaseQuote($actor, $datacenter);

        $snapshot = $quote + ['name' => 'denagate-fip-'.bin2hex(random_bytes(12))];
        if ($rotationId !== null) {
            $snapshot['rotationId'] = $rotationId;
        }

        return $this->prepare($actor, 'create', null, 'buy:'.$datacenter, $token, $snapshot);
    }

    /** @return array{id:int,token:string,snapshot:array<string,mixed>} */
    public function prepareOperation(int $actor, int $id, string $operation, ?int $target = null, bool $strictBank = false, ?int $rotationId = null): array
    {
        $this->guard($actor);
        $snapshot = $this->operationSnapshot($id, $operation, $target);
        $this->assertRotationAvailable($snapshot, $rotationId);
        if ($rotationId !== null) {
            $snapshot['rotationId'] = $rotationId;
        }
        if ($strictBank) {
            if ($operation !== 'assign' || $snapshot['serverId'] !== null) {
                throw new RuntimeException('Smart rotation requires an unassigned Floating IPv4.');
            }
            $this->assertNewBankAddress($actor, $snapshot['ip']);
            $snapshot['strictBank'] = true;
        }

        return $this->prepare($actor, $operation, $id, 'ip:'.$id, bin2hex(random_bytes(12)), $snapshot);
    }

    /** One operator approval binds both Cloud assignment and the guest SSH target.
     *
     * @return array{id:int,token:string,snapshot:array<string,mixed>}
     */
    public function prepareAssignment(int $actor, int $id, int $target): array
    {
        $this->guard($actor);
        $snapshot = $this->operationSnapshot($id, 'assign', $target, true);
        $this->assertRotationAvailable($snapshot, null);
        $snapshot += $this->assignmentApproval($snapshot);

        return $this->prepare($actor, 'assign', $id, 'ip:'.$id, bin2hex(random_bytes(12)), $snapshot);
    }

    /** @param array<string,mixed> $snapshot
     * @return array{integratedAssignment:bool,knownHost:string,fingerprint:string}
     */
    private function assignmentApproval(array $snapshot): array
    {
        if (! self::guestEnabled()) {
            throw new RuntimeException('Floating IPv4 guest operations are disabled.');
        }
        ProviderQueueConnection::name();
        $server = (int) $snapshot['target'];
        $primary = (string) $snapshot['targetIp'];
        ManageAdminArianetOperations::assertNoActive($server);
        ManageAdminArianetOperations::assertNoHostOperation($primary, verifiedServerId: $server);
        ManageAdminArianetOperations::assertHostAvailable($primary);

        return ['integratedAssignment' => true] + $this->guest->host($primary);
    }

    /** @return array{items:list<array<string,mixed>>,page:int,pages:int} */
    public function targets(int $actor, int $id, int $page): array
    {
        $this->guard($actor);
        $ip = $this->identity($id);
        $result = $this->read->servers($page, 8);
        $rows = $result['data'] ?? null;
        $meta = $result['meta']['pagination'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 8
            || ! is_int($meta['last_page'] ?? null) || ($meta['page'] ?? null) !== $page
            || $page > max(1, $meta['last_page']) || $meta['last_page'] > 100) {
            throw new RuntimeException('Cloud server list is unverified.');
        }
        $items = [];
        foreach ($rows as $row) {
            if (is_array($row) && is_int($row['id'] ?? null) && $row['id'] > 0
                && ($row['datacenter'] ?? null) === $ip['datacenter'] && $row['id'] !== $ip['serverId']
                && self::publicIpv4($row['ipv4'] ?? null)
                && in_array($row['status'] ?? null, ['running', 'off', 'stopped', 'powered_off', 'poweredoff'], true)
                && ($row['locked'] ?? false) === false) {
                $items[] = ['id' => $row['id'], 'name' => self::label($row['name'] ?? null), 'ipv4' => $row['ipv4']];
            }
        }

        return ['items' => $items, 'page' => $page, 'pages' => max(1, $meta['last_page'])];
    }

    /** @param array<string,mixed> $snapshot
     * @return array{id:int,token:string,snapshot:array<string,mixed>}
     */
    private function prepare(int $actor, string $operation, ?int $id, string $key, string $token, array $snapshot): array
    {
        // Expire only never-dispatched intents; the unique nullable key is the
        // existing database idempotency pattern, not a new cache lock.
        DB::table(self::TABLE)->where('active_key', $key)->where('status', 'prepared')
            ->where('expires_at', '<=', now())->update(['status' => 'expired', 'active_key' => null, 'updated_at' => now()]);
        if ($id !== null && DB::table(self::TABLE)->where('floating_id', $id)->whereNotNull('active_key')->exists()) {
            throw new RuntimeException('A previous Floating IP operation requires review.');
        }
        try {
            $rowId = DB::table(self::TABLE)->insertGetId([
                'actor_user_id' => $actor, 'floating_id' => $id, 'active_key' => $key,
                'operation' => $operation, 'token_hash' => hash('sha256', $token),
                'snapshot' => self::encode($snapshot), 'status' => 'prepared',
                'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if (DB::table(self::TABLE)->where('active_key', $key)->exists()) {
                throw new RuntimeException('A previous Floating IP operation requires review.', 0, $exception);
            }

            throw $exception;
        }

        return ['id' => (int) $rowId, 'token' => $token, 'snapshot' => $snapshot];
    }

    public function confirm(int $actor, int $id, string $token): void
    {
        $this->access->handle($actor);
        $row = $this->prepared($actor, $id, $token);
        $snapshot = self::decode($row->snapshot);
        $rotationId = $this->assertRotationChild($actor, $id, $row->operation, $snapshot);
        if ($row->operation === 'activate') {
            $this->confirmActivation($actor, $id, $row);

            return;
        }
        if (self::isGuest($row->operation)) {
            $this->confirmGuest($actor, $id, $row);

            return;
        }
        $this->guard($actor);
        $servers = array_values(array_unique(array_filter([$snapshot['serverId'] ?? null, $snapshot['target'] ?? null], 'is_int')));
        sort($servers, SORT_NUMERIC);
        $this->withServerLocks($servers, fn () => $this->confirmCloud($actor, $id, $row, $snapshot, $rotationId));
        if (($snapshot['integratedAssignment'] ?? false) === true && $this->journalRow($id)->status === 'accepted') {
            $this->dispatchAssignment($actor, $id);
        }
    }

    /** @param list<int> $servers */
    private function withServerLocks(array $servers, \Closure $action): void
    {
        if ($servers === []) {
            $action();

            return;
        }
        $server = array_shift($servers);
        Cache::lock('arianet:ipv4:'.$server, 300)->block(2, fn () => $this->withServerLocks($servers, $action));
    }

    /** @param array<string,mixed> $snapshot */
    private function confirmCloud(int $actor, int $id, object $row, array $snapshot, ?int $rotationId): void
    {
        try {
            $integrated = ($snapshot['integratedAssignment'] ?? false) === true;
            $fresh = $row->operation === 'create'
                ? $this->inventory->floatingPurchaseQuote($actor, $snapshot['datacenter']) + ['name' => $snapshot['name']]
                : $this->operationSnapshot((int) $row->floating_id, $row->operation, $snapshot['target'] ?? null, $integrated);
            if ($integrated) {
                $fresh += $this->assignmentApproval($fresh);
            }
            if ($row->operation !== 'create') {
                $this->assertRotationAvailable($fresh, $rotationId);
            }
            if ($rotationId !== null) {
                $fresh['rotationId'] = $rotationId;
            }
            if (($snapshot['strictBank'] ?? false) === true) {
                if ($row->operation !== 'assign' || $fresh['serverId'] !== null) {
                    throw new RuntimeException('Smart rotation assignment changed.');
                }
                $this->assertNewBankAddress($actor, $fresh['ip']);
                $fresh['strictBank'] = true;
            }
            // MySQL JSON normalizes object key order.
            if ($row->floating_id !== null && DB::table(self::TABLE)->where('floating_id', $row->floating_id)
                ->where('id', '<>', $id)->whereNotNull('active_key')->exists()) {
                throw new RuntimeException('A previous Floating IP operation requires review.');
            }
            ksort($snapshot);
            ksort($fresh);
            if ($snapshot !== $fresh) {
                throw new RuntimeException('Floating IP quote or assignment changed.');
            }
        } catch (Throwable $exception) {
            $this->transition($id, 'prepared', 'expired', true);

            throw $exception;
        }
        $this->guard($actor);
        if (DB::table(self::TABLE)->where('id', $id)->where('actor_user_id', $actor)
            ->where('status', 'prepared')->where('expires_at', '>', now())
            ->update(['status' => 'reserved', 'updated_at' => now()]) !== 1) {
            throw new RuntimeException('Floating IP confirmation expired or consumed.');
        }

        try {
            if ($row->operation === 'create') {
                $receipt = $this->write->createFloatingIpv4($snapshot['datacenter'], $snapshot['name']);
                $floatingId = $receipt['floating_id'];
            } else {
                $floatingId = (int) $row->floating_id;
                $receipt = $this->write->floatingAction($floatingId, $row->operation, $snapshot['target'] ?? null);
            }
            DB::table(self::TABLE)->where('id', $id)->where('status', 'reserved')->update([
                'status' => 'accepted', 'floating_id' => $floatingId,
                'action_id' => $receipt['action_id'], 'updated_at' => now(),
            ]);
        } catch (ArianetCloudWriteRejected $exception) {
            $snapshot['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception) + ['stage' => 'cloud_write'];
            DB::table(self::TABLE)->where('id', $id)->where('status', 'reserved')->update([
                'status' => 'failed', 'active_key' => null, 'failure_code' => $exception->providerCode ?? 'provider_rejected',
                'snapshot' => self::encode($snapshot), 'updated_at' => now(),
            ]);
            CriticalOperationLog::failure('cloud_operation', 'cloud_write', ['operation_id' => $id], $exception);
        } catch (Throwable $exception) {
            $snapshot['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception) + ['stage' => 'cloud_write'];
            DB::table(self::TABLE)->where('id', $id)->where('status', 'reserved')->update([
                'status' => 'uncertain', 'snapshot' => self::encode($snapshot), 'updated_at' => now(),
            ]);
            CriticalOperationLog::failure('cloud_operation', 'cloud_write', ['operation_id' => $id], $exception);
        }
    }

    private function confirmActivation(int $actor, int $id, object $row): void
    {
        if (! self::activationEnabled()) {
            throw new RuntimeException('Floating IPv4 activation is disabled.');
        }
        $snapshot = self::decode($row->snapshot);
        Cache::lock('arianet:ipv4:'.$snapshot['serverId'], 300)->block(2, function () use ($actor, $id, $snapshot): void {
            $this->access->handle($actor);
            $rotationId = $snapshot['rotationId'] ?? null;
            SmartFloatingIpRotationGuard::assertFree(serverId: $snapshot['serverId'], floatingId: $snapshot['id'], except: $rotationId);
            if (DB::table(self::TABLE)->where('operation', 'activate')->where('id', '!=', $id)
                ->whereIn('status', ['reserved', 'uncertain'])->where('snapshot->serverId', $snapshot['serverId'])->exists()) {
                throw new RuntimeException('A previous Floating IPv4 activation requires review.');
            }
            if ($rotationId !== null) {
                $snapshot['stepwiseActivation'] = true;
            }
            if (! self::activationEnabled() || DB::table(self::TABLE)->where('id', $id)->where('actor_user_id', $actor)
                ->where('status', 'prepared')->where('expires_at', '>', now())
                ->update(['status' => 'reserved', 'snapshot' => self::encode($snapshot), 'updated_at' => now()]) !== 1) {
                throw new RuntimeException('Floating IPv4 activation confirmation expired or consumed.');
            }

            // A smart parent continues from the durable child on later queue
            // executions; ordinary manual activation keeps its existing path.
            if ($rotationId !== null) {
                return;
            }

            try {
                $result = $this->replacement->applyReadyAddress($actor, $snapshot['cutoverId'], $snapshot['cutover'],
                    fn (): array => $this->activationPreflight($actor, $snapshot), rotationId: $rotationId);
                $this->recordActivation($id, 'reserved', $snapshot, $result);
            } catch (NodeReplacementPreflightFailed $exception) {
                $this->transition($id, 'reserved', 'expired', true);

                throw $exception;
            } catch (Throwable $exception) {
                $this->transition($id, 'reserved', 'uncertain', false);
                CriticalOperationLog::failure('cloud_operation', 'cloud_write', ['operation_id' => $id], $exception);
            }
        });
    }

    /** @param array<string,mixed> $snapshot */
    private function assertActivationIdentity(int $actor, array $snapshot): void
    {
        $this->access->handle($actor);
        if (! self::activationEnabled()) {
            throw new RuntimeException('Floating IPv4 activation is disabled.');
        }
        $this->assertActivationTarget($snapshot);
        $primary = ($snapshot['destinationPrimary'] ?? false) === true;
        $old = $snapshot['cutover']['oldIp'];
        if ($snapshot['sourceId'] === null) {
            if ($old !== $snapshot['targetIp']) {
                throw new RuntimeException('Old Node address is not the primary IPv4.');
            }
        } else {
            $source = $this->identity($snapshot['sourceId']);
            $this->assertIdleFloating($source['id']);
            if ($source['serverId'] !== $snapshot['serverId'] || $source['ip'] !== $old
                || $source['datacenter'] !== $snapshot['datacenter']) {
                throw new RuntimeException('Old Floating IPv4 assignment changed.');
            }
            if (! $primary && DB::table(self::TABLE)->where('floating_id', $source['id'])->whereNotNull('active_key')
                ->where(function ($query): void {
                    $query->where('status', '!=', 'prepared')->orWhere('expires_at', '>', now());
                })->exists()) {
                throw new RuntimeException('Old Floating IPv4 has a pending operation.');
            }
        }
        $sharedNodes = $snapshot['cutover']['serverNodeUuids'] ?? array_column($snapshot['cutover']['nodes'] ?? [], 'uuid');
        if (($snapshot['cutover']['addressScoped'] ?? false) === true
            && ! in_array($snapshot['cutover']['node']['uuid'], array_column($snapshot['cutover']['nodes'], 'uuid'), true)
            && $this->replacement->currentIpv4($actor, $snapshot['cutover']['node']['uuid'])['ip'] !== $snapshot['cutover']['managementIp']) {
            throw new RuntimeException('Node endpoint changed or is disabled.');
        }
        if (isset($snapshot['rotationId']) && $sharedNodes !== []) {
            $this->links->assertSharedCompatible($actor, $snapshot['serverId'], $sharedNodes);
        } else {
            $this->links->assertCompatible($actor, $snapshot['serverId'], $snapshot['cutover']['node']['uuid']);
        }
        ManageAdminArianetOperations::assertNoActive($snapshot['serverId'], $snapshot['rotationId'] ?? null);
        foreach (array_unique([$snapshot['targetIp'], $old, $snapshot['ip']]) as $ip) {
            ManageAdminArianetOperations::assertNoHostOperation($ip, $snapshot['rotationId'] ?? null, $snapshot['serverId']);
            ManageAdminArianetOperations::assertHostAvailable($ip);
        }
    }

    /** @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     */
    private function activationPlan(int $actor, array $snapshot): array
    {
        $this->assertActivationIdentity($actor, $snapshot);
        $old = $snapshot['cutover']['oldIp'];
        if (($snapshot['cutover']['addressScoped'] ?? false) === true) {
            $scope = $this->rotationAddresses($actor, $snapshot['cutover']['node']['uuid']);
            if ($scope['serverId'] !== $snapshot['serverId']) {
                throw new RuntimeException('Selected rotation address is unverified.');
            }
            $plan = $this->replacement->previewScopedAddress($actor, $snapshot['cutover']['node']['uuid'], $old, $snapshot['ip'], array_column($scope['items'], 'ip'));
        } else {
            $plan = $this->replacement->previewTarget($actor, $snapshot['cutover']['node'], $snapshot['ip'], shared: isset($snapshot['rotationId']));
        }
        if ($plan['node']['disabled'] === true || $plan['oldIp'] !== $old) {
            throw new RuntimeException('Node endpoint changed or is disabled.');
        }
        if (isset($snapshot['rotationId'])) {
            $parent = DB::table(self::TABLE)->where('id', $snapshot['rotationId'])->where('operation', 'rotation')->first();
            if ($parent === null || $parent->status !== 'activating') {
                throw new RuntimeException('Smart rotation approval is unavailable.');
            }
            $approved = self::decode($parent->snapshot);
            ManageSmartFloatingIpRotation::assertApprovedCutover($approved, $plan);
            $this->assertNewBankAddress($actor, $snapshot['ip']);
            app(ManageCloudflareDns::class)->assertOnlyIpReferences($actor, $old, array_map(static fn (array $entry): string => $entry['record']['id'], $plan['dnsRecords']));
        }

        return $plan;
    }

    /** @param array<string,mixed> $snapshot */
    private function assertActivationGuest(array $snapshot): void
    {
        $primary = ($snapshot['destinationPrimary'] ?? false) === true;
        if ($primary) {
            // The currently selected floating address may be unreachable. Return
            // to the original primary using the previously approved SSH identity,
            // without needing the old floating endpoint to respond.
            $observed = $this->guest->host($snapshot['targetIp']);
            if (! hash_equals($snapshot['fingerprint'], $observed['fingerprint'])) {
                throw new RuntimeException('Primary IPv4 SSH identity changed.');
            }
        } else {
            $guest = $this->guest->run($snapshot['targetIp'], $snapshot['ip'], $snapshot['id'],
                $snapshot['knownHost'], $snapshot['fingerprint'], 'inspect');
            if ($guest['state'] !== 'managed' || $guest['reachability'] !== 'verified') {
                throw new RuntimeException('Floating IPv4 guest address or SSH identity is unverified.');
            }
        }
    }

    /** @param array<string,mixed> $plan */
    private function assertActivationPorts(string $ip, array $plan): void
    {
        $ports = [$plan['node']['port']];
        foreach ($plan['hosts'] as $host) {
            if ($host['disabled'] !== true) {
                $ports[] = $host['port'];
            }
        }
        $this->guest->assertTcpReady($ip, array_values(array_unique($ports)));
    }

    /** @param array<string,mixed> $snapshot
     * @return array<string,mixed>
     */
    private function activationPreflight(int $actor, array $snapshot): array
    {
        $plan = $this->activationPlan($actor, $snapshot);
        $this->assertActivationGuest($snapshot);
        $this->assertActivationPorts($snapshot['ip'], $plan);

        return $plan;
    }

    /**
     * Continue only a confirmed smart child. Old reserved children remain on
     * the existing GET-only recovery path. No token or new operation is needed.
     */
    public function advanceSmartActivation(int $actor, int $id, int $rotationId): void
    {
        $this->access->handle($actor);
        $row = $this->journalRow($id);
        $snapshot = self::decode($row->snapshot);
        if ($row->operation !== 'activate' || $row->status !== 'reserved' || ($snapshot['stepwiseActivation'] ?? false) !== true
            || $this->assertRotationChild($actor, $id, $row->operation, $snapshot) !== $rotationId) {
            throw new RuntimeException('Smart rotation approval is unavailable.');
        }

        Cache::lock('arianet:ipv4:'.$snapshot['serverId'], 300)->block(2, function () use ($actor, $id, $rotationId): void {
            $row = $this->journalRow($id);
            $snapshot = self::decode($row->snapshot);
            if ($row->status !== 'reserved') {
                return;
            }
            if ($this->assertRotationChild($actor, $id, $row->operation, $snapshot) !== $rotationId) {
                throw new RuntimeException('Smart rotation approval is unavailable.');
            }

            // Preserve a durable before-write claim across process termination.
            // Never execute another target after a claimed/ambiguous outcome.
            $transfer = $snapshot['transferState'] ?? null;
            if (is_array($transfer) && self::hasUncertainTransfer($transfer)) {
                $this->transition($id, 'reserved', 'uncertain', false);

                return;
            }
            try {
                // A delayed worker must not use indefinitely old preflight
                // evidence for the first write. Once a transfer starts, keep
                // its durable receipts instead of rebuilding the old-IP plan.
                if ((! is_array($transfer) || ! self::transferStarted($transfer))
                    && isset($snapshot['guestVerifiedAt']) && $snapshot['guestVerifiedAt'] < now()->timestamp - 300) {
                    unset($snapshot['guestVerifiedAt'], $snapshot['portsVerified'], $snapshot['transferState']);
                    $transfer = null;
                }
                if (! isset($snapshot['guestVerifiedAt'])) {
                    $this->assertActivationIdentity($actor, $snapshot);
                    $this->assertActivationGuest($snapshot);
                    $snapshot['guestVerifiedAt'] = now()->timestamp;
                    $this->saveActivationCheckpoint($id, $snapshot);

                    return;
                }
                if (($snapshot['portsVerified'] ?? false) !== true) {
                    $this->assertActivationIdentity($actor, $snapshot);
                    $this->assertActivationPorts($snapshot['ip'], $snapshot['cutover']);
                    $snapshot['portsVerified'] = true;
                    $this->saveActivationCheckpoint($id, $snapshot);

                    return;
                }
                if ($transfer === null) {
                    $plan = $this->activationPlan($actor, $snapshot);
                    $snapshot['transferState'] = $this->replacement->beginReadyTransfer($actor, $snapshot['cutover'], $plan);
                    $this->saveActivationCheckpoint($id, $snapshot);

                    return;
                }
                $this->assertActivationIdentity($actor, $snapshot);
                if (! self::transferStarted($transfer)) {
                    $this->assertNewBankAddress($actor, $snapshot['ip']);
                }
                if ($transfer['stage'] === 'applying') {
                    $transfer = $this->replacement->advanceReadyTransfer($actor, $snapshot['cutoverId'], $transfer,
                        function (array $next) use ($id, &$snapshot): void {
                            $snapshot['transferState'] = $next;
                            $this->saveActivationCheckpoint($id, $snapshot);
                        }, $rotationId);
                }
                if ($transfer['stage'] !== 'applying') {
                    $result = $this->replacement->readyTransferResult($actor, $transfer);
                    $this->recordActivation($id, 'reserved', $snapshot, $result);
                }
            } catch (Throwable $exception) {
                $saved = self::decode($this->journalRow($id)->snapshot);
                $transfer = $saved['transferState'] ?? null;
                if ((! is_array($transfer) || ! self::hasUncertainTransfer($transfer))
                    && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                    // A read/lease failed before any new claim; retry only the
                    // same checkpoint, never a provider write with unknown outcome.
                    throw $exception;
                }
                $saved['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception);
                $started = is_array($transfer) && self::transferStarted($transfer);
                $values = ['snapshot' => self::encode($saved), 'status' => $started ? 'uncertain' : 'expired', 'updated_at' => now()];
                if (! $started) {
                    $values['active_key'] = null;
                }
                DB::table(self::TABLE)->where('id', $id)->where('operation', 'activate')->where('status', 'reserved')->update($values);
                CriticalOperationLog::failure('cloud_operation', 'continuation', ['operation_id' => $id, 'server_id' => $snapshot['serverId']], $exception);
            }
        });
    }

    /** @param array<string,mixed> $transfer */
    private static function hasUncertainTransfer(array $transfer): bool
    {
        foreach (['dnsRecords', 'directHosts', 'nodeTargets'] as $collection) {
            foreach ($transfer[$collection] as $entry) {
                if (! in_array($entry['stage'], ['ready', 'verified'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string,mixed> $transfer */
    private static function transferStarted(array $transfer): bool
    {
        foreach (['dnsRecords', 'directHosts', 'nodeTargets'] as $collection) {
            foreach ($transfer[$collection] as $entry) {
                if ($entry['stage'] !== 'ready') {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param array<string,mixed> $snapshot */
    private function saveActivationCheckpoint(int $id, array $snapshot): void
    {
        if (DB::table(self::TABLE)->where('id', $id)->where('operation', 'activate')->where('status', 'reserved')
            ->update(['snapshot' => self::encode($snapshot), 'updated_at' => now()]) !== 1) {
            throw new RuntimeException('Smart rotation checkpoint changed.');
        }
    }

    /**
     * @param  array<string,mixed>  $snapshot
     * @param  array<string,mixed>  $result
     */
    private function recordActivation(int $id, string $from, array $snapshot, array $result): void
    {
        $snapshot['cutoverResult'] = $result;
        $completed = $result['stage'] === 'completed' && $result['nodeAddressStage'] === 'verified';
        $values = ['snapshot' => self::encode($snapshot), 'updated_at' => now(),
            'status' => $completed ? 'completed' : 'uncertain'];
        if ($completed) {
            $values['active_key'] = null;
        }
        DB::table(self::TABLE)->where('id', $id)->where('status', $from)->update($values);
    }

    private function reconcileActivation(int $actor, int $id, object $row): void
    {
        if (! in_array($row->status, ['reserved', 'uncertain'], true)) {
            return;
        }
        if ($row->status === 'reserved' && now()->lessThan(Carbon::parse($row->updated_at)->addMinutes(5))) {
            return;
        }
        $snapshot = self::decode($row->snapshot);
        Cache::lock('arianet:ipv4:'.$snapshot['serverId'], 300)->block(2, function () use ($actor, $id): void {
            $row = $this->journalRow($id);
            if (! in_array($row->status, ['reserved', 'uncertain'], true)) {
                return;
            }
            $snapshot = self::decode($row->snapshot);
            // A running stepwise child is owned by the parent continuation.
            // A generic status inspection must not replace its ready steps.
            if ($row->status === 'reserved' && ($snapshot['stepwiseActivation'] ?? false) === true
                && DB::table(self::TABLE)->where('id', $snapshot['rotationId'])->where('operation', 'rotation')
                    ->where('status', 'activating')->exists()) {
                return;
            }
            // Recovery is GET-only; verify the destination is still assigned,
            // then inspect the exact approved records, without repeating writes.
            $this->assertActivationTarget($snapshot);
            $result = $this->replacement->reconcileReadyAddress($actor, $snapshot['cutoverId'], $snapshot['cutover']);
            $this->recordActivation($id, $row->status, $snapshot, $result);
        });
    }

    /** @param array<string,mixed> $snapshot */
    private function assertActivationTarget(array $snapshot): void
    {
        if (($snapshot['destinationPrimary'] ?? false) !== true) {
            $this->assertGuestTarget($snapshot);

            return;
        }
        // The journal reserves the source floating resource when returning to
        // the primary. Reuse its exact Cloud assignment proof, not a new journal.
        if ($snapshot['sourceId'] !== $snapshot['id'] || $snapshot['ip'] !== $snapshot['targetIp']) {
            throw new RuntimeException('Invalid primary IPv4 return intent.');
        }
        $this->assertGuestTarget([...$snapshot, 'ip' => $snapshot['cutover']['oldIp']]);
    }

    private function confirmGuest(int $actor, int $id, object $row): void
    {
        if (! self::guestEnabled()) {
            throw new RuntimeException('Floating IPv4 guest operations are disabled.');
        }
        $snapshot = self::decode($row->snapshot);
        // Reuse the server operation lease; no new lock namespace or queue.
        Cache::lock('arianet:ipv4:'.$snapshot['serverId'], 120)->block(2, function () use ($actor, $id, $row, $snapshot): void {
            try {
                $this->assertGuestTarget($snapshot);
                $rotationId = $snapshot['rotationId'] ?? null;
                if ($rotationId !== null && $row->operation === 'remove' && $this->identity($snapshot['id'])['protected']) {
                    throw new RuntimeException('Old Floating IPv4 is protected.');
                }
                SmartFloatingIpRotationGuard::assertFree(serverId: $snapshot['serverId'], floatingId: $snapshot['id'], except: $rotationId);
                ManageAdminArianetOperations::assertNoActive($snapshot['serverId'], $rotationId);
                ManageAdminArianetOperations::assertNoHostOperation($snapshot['targetIp'], $rotationId, $snapshot['serverId']);
                ManageAdminArianetOperations::assertHostAvailable($snapshot['targetIp']);
            } catch (Throwable $exception) {
                $this->transition($id, 'prepared', 'expired', true);

                throw $exception;
            }
            $this->access->handle($actor);
            if (! self::guestEnabled() || DB::table(self::TABLE)->where('id', $id)->where('actor_user_id', $actor)
                ->where('status', 'prepared')->where('expires_at', '>', now())
                ->update(['status' => 'reserved', 'updated_at' => now()]) !== 1) {
                throw new RuntimeException('Floating IPv4 guest confirmation expired or consumed.');
            }

            try {
                $result = $this->guest->run($snapshot['targetIp'], $snapshot['ip'], $snapshot['id'],
                    $snapshot['knownHost'], $snapshot['fingerprint'], $row->operation);
                $this->recordGuestResult($id, 'reserved', $row->operation, $snapshot, $result);
            } catch (Throwable $exception) {
                $snapshot['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception) + ['stage' => 'cloud_write'];
                DB::table(self::TABLE)->where('id', $id)->where('status', 'reserved')->update([
                    'status' => 'uncertain', 'snapshot' => self::encode($snapshot), 'updated_at' => now(),
                ]);
                CriticalOperationLog::failure('cloud_operation', 'cloud_write', ['operation_id' => $id], $exception);
            }
        });
    }

    /** @return array<string,mixed> */
    private function guestSnapshot(int $id): array
    {
        $ip = $this->identity($id);
        $serverId = $ip['serverId'];
        if ($serverId === null) {
            throw new RuntimeException('Floating IPv4 is not assigned.');
        }
        $this->assertIdleFloating($id);
        $server = $this->read->server($serverId)['data'] ?? null;
        if (! is_array($server) || ($server['id'] ?? null) !== $serverId
            || ($server['datacenter'] ?? null) !== $ip['datacenter']
            || ($server['status'] ?? null) !== 'running' || ($server['locked'] ?? false) !== false
            || ! self::publicIpv4($server['ipv4'] ?? null) || $server['ipv4'] === $ip['ip']) {
            throw new RuntimeException('Assigned server or primary IPv4 is unverified.');
        }

        return $ip + ['targetName' => self::label($server['name'] ?? null), 'targetIp' => $server['ipv4']];
    }

    /** @param array<string,mixed> $snapshot */
    private function assertGuestTarget(array $snapshot): void
    {
        $current = $this->guestSnapshot($snapshot['id']);
        // Only endpoint identity and assignment are relevant, not display name.
        foreach (['id', 'ip', 'datacenter', 'serverId', 'targetIp'] as $key) {
            if ($current[$key] !== $snapshot[$key]) {
                throw new RuntimeException('Floating IPv4 guest assignment changed.');
            }
        }
    }

    /** @param array<string,mixed> $snapshot
     * @param  array{state:string,interface:string,os:string,reachability:string}  $result
     */
    private function recordGuestResult(int $id, string $from, string $operation, array $snapshot, array $result): void
    {
        $snapshot['guestResult'] = $result;
        $matches = $result['state'] === ($operation === 'configure' ? 'managed' : 'absent');
        $values = ['snapshot' => self::encode($snapshot), 'updated_at' => now()];
        if ($matches || $from === 'completed') {
            $values += ['status' => 'completed', 'active_key' => null];
        } else {
            $values['status'] = 'uncertain';
        }
        DB::table(self::TABLE)->where('id', $id)->where('status', $from)->update($values);
    }

    private function reconcileGuest(int $id, object $row): void
    {
        if (! in_array($row->status, ['reserved', 'uncertain', 'completed'], true)) {
            return;
        }
        // Never race the active synchronous SSH dispatch. A reserved receipt
        // may be inspected after the bounded command has had time to exit.
        if ($row->status === 'reserved' && now()->lessThan(Carbon::parse($row->updated_at)->addMinutes(2))) {
            return;
        }
        $snapshot = self::decode($row->snapshot);
        Cache::lock('arianet:ipv4:'.$snapshot['serverId'], 120)->block(2, function () use ($id, $row, $snapshot): void {
            $this->assertGuestTarget($snapshot);
            $result = $this->guest->run($snapshot['targetIp'], $snapshot['ip'], $snapshot['id'],
                $snapshot['knownHost'], $snapshot['fingerprint'], 'inspect');
            $this->recordGuestResult($id, $row->status, $row->operation, $snapshot, $result);
        });
    }

    public function cancel(int $actor, int $id, string $token): void
    {
        $this->access->handle($actor);
        $this->prepared($actor, $id, $token);
        $this->transition($id, 'prepared', 'cancelled', true);
    }

    /** @return list<array<string,mixed>> */
    public function history(int $actor, int $before = 0): array
    {
        $this->access->handle($actor);
        $query = DB::table(self::TABLE)->where('operation', '!=', 'rotation');
        if ($before > 0) {
            $query->where('id', '<', $before);
        }

        return $query->orderByDesc('id')->limit(9)->get()->map(fn (object $row): array => $this->projection($row))->all();
    }

    /** @return array<string,mixed> */
    public function status(int $actor, int $id): array
    {
        $this->access->handle($actor);

        return $this->projection($this->journalRow($id));
    }

    public function reconcile(int $actor, int $id): void
    {
        $this->access->handle($actor);
        $row = $this->journalRow($id);
        if ($row->status === 'prepared' && now()->greaterThanOrEqualTo($row->expires_at)) {
            $this->transition($id, 'prepared', 'expired', true);

            return;
        }
        if ($row->operation === 'activate') {
            $this->reconcileActivation($actor, $id, $row);

            return;
        }
        if (self::isGuest($row->operation)) {
            $this->reconcileGuest($id, $row);

            return;
        }
        $snapshot = self::decode($row->snapshot);
        if ($row->operation === 'assign' && ($snapshot['integratedAssignment'] ?? false) === true) {
            if ($row->status === 'accepted') {
                $this->dispatchAssignment((int) $row->actor_user_id, $id);
            } elseif (($snapshot['cloudVerified'] ?? false) === true) {
                $this->inspectAssignment($id, $row);
            }

            return;
        }
        $this->reconcileCloud($id, $row);
    }

    private function reconcileCloud(int $id, object $row): void
    {
        if ($row->status !== 'accepted' || $row->action_id === null || $row->floating_id === null) {
            return;
        }
        $action = $this->verifiedAction($row);
        if (($action['status'] ?? null) === 'error') {
            $exception = new ArianetCloudActionFailed($action['error']['code'] ?? null);
            $snapshot = self::decode($row->snapshot);
            $snapshot['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception) + ['stage' => 'cloud_result'];
            if (DB::table(self::TABLE)->where('id', $id)->where('status', 'accepted')->update([
                'status' => 'failed', 'active_key' => null, 'failure_code' => $exception->providerCode,
                'snapshot' => self::encode($snapshot), 'updated_at' => now(),
            ]) === 1) {
                CriticalOperationLog::failure('cloud_operation', 'cloud_result', ['operation_id' => $id], $exception);
            }

            return;
        }
        if (($action['status'] ?? null) !== 'success') {
            return;
        }
        $snapshot = self::decode($row->snapshot);
        if ($row->operation === 'delete') {
            $verified = $this->read->floatingIpMissing((int) $row->floating_id);
        } else {
            $ip = $this->identity((int) $row->floating_id);
            $verified = $ip['datacenter'] === $snapshot['datacenter']
                && ($row->operation === 'create'
                    ? $ip['name'] === $snapshot['name'] && $ip['serverId'] === null
                    : $ip['ip'] === $snapshot['ip'] && $ip['serverId'] === ($snapshot['target'] ?? null));
        }
        if ($verified) {
            if (($snapshot['integratedAssignment'] ?? false) === true) {
                $this->configureAssignment($id, $row, $snapshot);
            } else {
                $this->transition($id, 'accepted', 'completed', true);
            }
        }
    }

    private function dispatchAssignment(int $actor, int $id): void
    {
        try {
            ContinueFloatingIpAssignmentJob::dispatch($actor, $id);
        } catch (Throwable $exception) {
            // The accepted receipt is durable. Checking the result may enqueue
            // continuation again; never repeat the Cloud assignment request.
            CriticalOperationLog::failure('cloud_operation', 'continuation', ['operation_id' => $id], $exception);
        }
    }

    /** Poll accepted provider receipts under the existing per-server lease. */
    public function advanceAssignment(int $actor, int $id): bool
    {
        $this->access->handle($actor);
        $row = $this->journalRow($id);
        $snapshot = self::decode($row->snapshot);
        if ($row->operation !== 'assign' || (int) $row->actor_user_id !== $actor
            || ($snapshot['integratedAssignment'] ?? false) !== true || $row->status !== 'accepted') {
            return true;
        }

        return Cache::lock('arianet:ipv4:'.$snapshot['target'], 120)->block(2, function () use ($id): bool {
            $fresh = $this->journalRow($id);
            $this->reconcileCloud($id, $fresh);

            return $this->journalRow($id)->status !== 'accepted';
        });
    }

    /** @param array<string,mixed> $snapshot */
    private function configureAssignment(int $id, object $row, array $snapshot): void
    {
        $snapshot['sourceServerId'] = $snapshot['serverId'];
        $snapshot['serverId'] = $snapshot['target'];
        $snapshot['cloudVerified'] = true;
        // Reserve before SSH dispatch; a crashed worker must never replay it.
        if (DB::table(self::TABLE)->where('id', $id)->where('status', 'accepted')->update([
            'status' => 'reserved', 'snapshot' => self::encode($snapshot), 'updated_at' => now(),
        ]) !== 1) {
            return;
        }

        try {
            $this->access->handle((int) $row->actor_user_id);
            if (! self::guestEnabled()) {
                throw new RuntimeException('Floating IPv4 guest operations are disabled.');
            }
            $this->assertGuestTarget($snapshot);
            SmartFloatingIpRotationGuard::assertFree(serverId: $snapshot['serverId'], floatingId: $snapshot['id']);
            ManageAdminArianetOperations::assertNoActive($snapshot['serverId']);
            ManageAdminArianetOperations::assertNoHostOperation($snapshot['targetIp'], verifiedServerId: $snapshot['serverId']);
            ManageAdminArianetOperations::assertHostAvailable($snapshot['targetIp']);
        } catch (Throwable $exception) {
            $this->assignmentGuestFailure($id, $snapshot, $exception, 'failed');

            return;
        }

        try {
            $result = $this->guest->run($snapshot['targetIp'], $snapshot['ip'], $snapshot['id'],
                $snapshot['knownHost'], $snapshot['fingerprint'], 'configure');
            $this->recordAssignmentGuest($id, 'reserved', $snapshot, $result);
        } catch (Throwable $exception) {
            $this->assignmentGuestFailure($id, $snapshot, $exception, 'uncertain');
        }
    }

    /** @param array<string,mixed> $snapshot */
    private function assignmentGuestFailure(int $id, array $snapshot, Throwable $exception, string $status): void
    {
        $snapshot['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception) + ['stage' => 'guest_configure'];
        $values = ['status' => $status, 'snapshot' => self::encode($snapshot), 'updated_at' => now()];
        if ($status === 'failed') {
            $values['active_key'] = null;
        }
        DB::table(self::TABLE)->where('id', $id)->where('status', 'reserved')->update($values);
        CriticalOperationLog::failure('cloud_operation', 'guest_configure', ['operation_id' => $id], $exception);
    }

    /** @param array<string,mixed> $snapshot
     * @param  array{state:string,interface:string,os:string,reachability:string}  $result
     */
    private function recordAssignmentGuest(int $id, string $from, array $snapshot, array $result): void
    {
        $snapshot['guestResult'] = $result;
        $ready = $result['state'] === 'managed' && $result['reachability'] === 'verified';
        $values = ['snapshot' => self::encode($snapshot), 'updated_at' => now()];
        if ($ready) {
            unset($snapshot['lastFailure']);
            $values += ['status' => 'completed', 'active_key' => null];
            $values['snapshot'] = self::encode($snapshot);
        } elseif ($from !== 'completed') {
            $values['status'] = 'uncertain';
        }
        DB::table(self::TABLE)->where('id', $id)->where('status', $from)->update($values);
    }

    private function inspectAssignment(int $id, object $row): void
    {
        if (! in_array($row->status, ['reserved', 'uncertain', 'completed'], true)
            || ($row->status === 'reserved' && now()->lessThan(Carbon::parse($row->updated_at)->addMinutes(2)))) {
            return;
        }
        $snapshot = self::decode($row->snapshot);
        Cache::lock('arianet:ipv4:'.$snapshot['serverId'], 120)->block(2, function () use ($id): void {
            $row = $this->journalRow($id);
            $snapshot = self::decode($row->snapshot);
            if (! in_array($row->status, ['reserved', 'uncertain', 'completed'], true)
                || ($row->status === 'reserved' && now()->lessThan(Carbon::parse($row->updated_at)->addMinutes(2)))) {
                return;
            }
            $this->assertGuestTarget($snapshot);
            $result = $this->guest->run($snapshot['targetIp'], $snapshot['ip'], $snapshot['id'],
                $snapshot['knownHost'], $snapshot['fingerprint'], 'inspect');
            $this->recordAssignmentGuest($id, $row->status, $snapshot, $result);
        });
    }

    /** Latest saved guest evidence, not a live check.
     *
     * @return array<string,mixed>|null
     */
    public function guestEvidence(int $actor, int $id, int $serverId, string $ip): ?array
    {
        $this->access->handle($actor);
        $row = DB::table(self::TABLE)->where('floating_id', $id)
            ->where(function ($query): void {
                $query->whereIn('operation', ['configure', 'remove'])
                    ->orWhere(function ($assignment): void {
                        $assignment->where('operation', 'assign')->where('snapshot->cloudVerified', true);
                    });
            })->whereNotIn('status', ['prepared', 'expired', 'cancelled'])
            ->orderByDesc('id')->first();
        if ($row === null) {
            return null;
        }
        $snapshot = self::decode($row->snapshot);
        if (($snapshot['serverId'] ?? null) !== $serverId || ($snapshot['ip'] ?? null) !== $ip) {
            return null;
        }

        return ['result' => $snapshot['guestResult'] ?? null, 'status' => $row->status, 'checkedAt' => $row->updated_at];
    }

    /**
     * Close unresolved outcomes only by explicit operator review, never as
     * success or an automatic retry. No provider write or guessed receipt.
     */
    public function reviewUnknown(int $actor, int $id): void
    {
        $this->access->handle($actor);
        $row = $this->journalRow($id);
        if (! in_array($row->status, ['reserved', 'uncertain', 'accepted'], true)
            || now()->lessThan(Carbon::parse($row->updated_at)->addMinutes(10))) {
            throw new RuntimeException('Floating IP operation is not ready for review.');
        }
        if ($row->action_id !== null && ! in_array($this->verifiedAction($row)['status'] ?? null, ['success', 'error'], true)) {
            throw new RuntimeException('Floating IP action is not terminal.');
        }
        $actions = $this->read->runningFloatingActions($row->floating_id === null ? null : (int) $row->floating_id)['data'] ?? null;
        if (! is_array($actions) || $actions !== []) {
            throw new RuntimeException('Floating IP actions are still active or unknown.');
        }
        $this->access->handle($actor);
        $this->transition($id, $row->status, 'reviewed', true);
    }

    /**
     * Re-read the exact failed purchase and resource, including older receipts.
     * A missing list entry or a failed read is never proof of absence.
     */
    public function failedPurchaseAbsent(int $actor, int $id, int $rotationId): bool
    {
        $this->access->handle($actor);
        $row = $this->journalRow($id);
        $snapshot = self::decode($row->snapshot);
        if ((int) $row->actor_user_id !== $actor || $row->operation !== 'create'
            || $row->status !== 'failed' || $row->active_key !== null
            || $row->action_id === null || $row->floating_id === null
            || ($snapshot['rotationId'] ?? null) !== $rotationId) {
            return false;
        }
        $action = $this->verifiedAction($row);
        if (($action['status'] ?? null) !== 'error') {
            return false;
        }
        $exception = new ArianetCloudActionFailed($action['error']['code'] ?? null);
        $snapshot['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception) + ['stage' => 'cloud_result'];
        DB::table(self::TABLE)->where('id', $id)->where('status', 'failed')->update([
            'failure_code' => $exception->providerCode, 'snapshot' => self::encode($snapshot),
        ]);

        return $this->read->floatingIpMissing((int) $row->floating_id)
            && ($this->read->runningFloatingActions((int) $row->floating_id)['data'] ?? null) === [];
    }

    /** @return array<string,mixed> */
    private function verifiedAction(object $row): array
    {
        $action = $this->read->action((int) $row->action_id)['data'] ?? null;
        if (! is_array($action) || ($action['id'] ?? null) !== (int) $row->action_id
            || ($action['resource']['type'] ?? null) !== 'floating_ip'
            || ($action['resource']['id'] ?? null) !== (int) $row->floating_id
            || ($action['command'] ?? null) !== $row->operation) {
            throw new RuntimeException('Floating IP action identity is unverified.');
        }

        return $action;
    }

    /** @return array<string,mixed> */
    private function operationSnapshot(int $id, string $operation, ?int $target, bool $requireRunning = false): array
    {
        if (! in_array($operation, ['assign', 'unassign', 'delete'], true)
            || ($operation === 'assign' ? ($target === null || $target < 1) : $target !== null)) {
            throw new RuntimeException('Invalid Floating IP operation.');
        }
        $ip = $this->identity($id);
        if (($operation === 'assign' && $ip['serverId'] === $target)
            || ($operation === 'unassign' && $ip['serverId'] === null)
            || ($operation === 'delete' && ($ip['serverId'] !== null || $ip['protected']))) {
            throw new RuntimeException('Floating IP assignment or delete protection prevents this operation.');
        }
        $this->assertIdleFloating($id);
        $serverName = null;
        $serverIp = null;
        if ($target !== null) {
            $server = $this->read->server($target)['data'] ?? null;
            if (! is_array($server) || ($server['id'] ?? null) !== $target
                || ($server['datacenter'] ?? null) !== $ip['datacenter']
                || ! self::publicIpv4($server['ipv4'] ?? null)
                || ! in_array($server['status'] ?? null, $requireRunning ? ['running'] : ['running', 'off', 'stopped', 'powered_off', 'poweredoff'], true)
                || ($requireRunning && $server['ipv4'] === $ip['ip'])
                || ($server['locked'] ?? false) !== false) {
                throw new RuntimeException('Floating IP target server is not eligible.');
            }
            $serverName = self::label($server['name'] ?? null);
            $serverIp = $server['ipv4'];
        }

        return $ip + ['target' => $target, 'targetName' => $serverName, 'targetIp' => $serverIp];
    }

    private function assertIdleFloating(int $id): void
    {
        $actions = $this->read->floatingIpActions($id)['data'] ?? null;
        if (! is_array($actions) || ! array_is_list($actions) || count($actions) > 500) {
            throw new RuntimeException('Floating IP action history is unverified.');
        }
        foreach ($actions as $action) {
            if (! is_array($action) || ! in_array($action['status'] ?? null, ['success', 'error'], true)) {
                throw new RuntimeException('Floating IP has an active or unverified action.');
            }
        }
    }

    /** @return array{id:int,name:string,datacenter:string,ip:string,serverId:?int,protected:bool} */
    private function identity(int $id): array
    {
        $ip = $this->read->floatingIp($id)['data'] ?? null;
        if (! is_array($ip) || ($ip['id'] ?? null) !== $id || ($ip['type'] ?? null) !== 'ipv4'
            || ! is_string($ip['datacenter'] ?? null) || preg_match('/\A[a-z][a-z0-9-]{0,31}\z/D', $ip['datacenter']) !== 1
            || ! self::publicIpv4($ip['ip'] ?? null) || ! array_key_exists('server_id', $ip)
            || ($ip['server_id'] !== null && (! is_int($ip['server_id']) || $ip['server_id'] < 1))
            || ! is_bool($ip['protection_delete'] ?? null)) {
            throw new RuntimeException('Floating IPv4 identity is unverified.');
        }

        return ['id' => $id, 'name' => self::label($ip['name'] ?? null), 'datacenter' => $ip['datacenter'],
            'ip' => $ip['ip'], 'serverId' => $ip['server_id'], 'protected' => $ip['protection_delete']];
    }

    private static function publicIpv4(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === $value
            && (int) explode('.', $value)[0] < 224;
    }

    private static function label(mixed $value): string
    {
        return is_string($value) ? mb_substr(trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value)), 0, 64) : '';
    }

    /** @param array<string,mixed> $snapshot */
    private function assertRotationAvailable(array $snapshot, ?int $rotationId): void
    {
        SmartFloatingIpRotationGuard::assertFree(serverId: $snapshot['serverId'], floatingId: $snapshot['id'], address: $snapshot['ip'], except: $rotationId);
        if ($snapshot['target'] !== null) {
            SmartFloatingIpRotationGuard::assertFree(serverId: $snapshot['target'], except: $rotationId);
        }
    }

    /** @param array<string,mixed> $snapshot */
    private function assertRotationChild(int $actor, int $id, string $operation, array $snapshot): ?int
    {
        $rotationId = $snapshot['rotationId'] ?? null;
        if ($rotationId === null) {
            return null;
        }
        $parent = DB::table(self::TABLE)->where('id', $rotationId)->where('operation', 'rotation')
            ->where('actor_user_id', $actor)->whereNotNull('active_key')->first();
        $stage = match ($operation) {
            'create' => 'purchasing',
            'assign' => 'assigning',
            'configure' => 'configuring',
            'activate' => 'activating',
            'remove' => 'retiring_guest',
            'unassign' => 'retiring_assignment',
            'delete' => 'retiring_resource',
            default => '',
        };
        if ($parent === null || $parent->status !== $stage || (self::decode($parent->snapshot)['childId'] ?? null) !== $id) {
            throw new RuntimeException('Smart rotation child approval is invalid.');
        }

        return $rotationId;
    }

    private function assertNewBankAddress(int $actor, string $ip): void
    {
        if (app(ReadNetworkIpRegistry::class)->search($actor, $ip) !== null) {
            throw new RuntimeException('Floating IPv4 already belongs to the IP bank.');
        }
    }

    private function guard(int $actor): void
    {
        $this->access->handle($actor);
        if (! self::enabled()) {
            throw new RuntimeException('Floating IP operations are disabled.');
        }
    }

    private function journalRow(int $id): object
    {
        $row = DB::table(self::TABLE)->where('id', $id)->where('operation', '!=', 'rotation')->first();
        if ($row === null) {
            throw new RuntimeException('Floating IP operation does not exist.');
        }

        return $row;
    }

    private function prepared(int $actor, int $id, string $token): object
    {
        $row = $this->journalRow($id);
        if ((int) $row->actor_user_id !== $actor || $row->status !== 'prepared' || preg_match('/\A[a-f0-9]{24}\z/D', $token) !== 1
            || ! hash_equals($row->token_hash, hash('sha256', $token))) {
            throw new RuntimeException('Floating IP confirmation is invalid or consumed.');
        }

        return $row;
    }

    private function transition(int $id, string $from, string $to, bool $terminal): void
    {
        $values = ['status' => $to, 'updated_at' => now()];
        if ($terminal) {
            $values['active_key'] = null;
        }
        DB::table(self::TABLE)->where('id', $id)->where('status', $from)->update($values);
    }

    /** @return array<string,mixed> */
    private function projection(object $row): array
    {
        return ['id' => (int) $row->id, 'operation' => $row->operation, 'status' => $row->status,
            'floatingId' => $row->floating_id === null ? null : (int) $row->floating_id,
            'actionId' => $row->action_id === null ? null : (int) $row->action_id,
            'snapshot' => self::decode($row->snapshot), 'createdAt' => $row->created_at,
            'failureCode' => $row->failure_code];
    }

    /** @param array<string,mixed> $snapshot */
    private static function encode(array $snapshot): string
    {
        return json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array<string,mixed> */
    private static function decode(string $snapshot): array
    {
        $data = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Floating IP journal snapshot is invalid.');
        }

        return $data;
    }
}
