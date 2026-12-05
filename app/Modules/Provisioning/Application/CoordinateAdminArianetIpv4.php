<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudReadClient;
use App\Support\CriticalOperationLog;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * One ARI-03 flow: verify the selected Node endpoint, update its IP, then
 * update the exact managed Cloudflare A records. Each remote write is claimed
 * atomically in the journal; no cache lock is held during provider HTTP calls.
 */
final readonly class CoordinateAdminArianetIpv4
{
    private const TABLE = 'arianet_cloud_ipv4_changes';

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private InspectAdminArianetIpv4Dependencies $impact,
        private ChangeAdminArianetIpv4 $changes,
        private ReadAdminArianetCloud $cloud,
        private ManageAdminNodes $nodes,
        private ManageAdminHosts $hosts,
        private ManageCloudflareDns $dns,
    ) {}

    public function enabled(): bool
    {
        return $this->dns->wizardEnabled()
            && config('services.remnawave.writes_enabled') === true;
    }

    public function readEnabled(): bool
    {
        return $this->dns->readEnabled();
    }

    /** Read-only operation status. */
    public function status(int $actorId, int $serverId): ?array
    {
        $this->access->handle($actorId);
        $row = DB::table(self::TABLE)->where('active_server_id', $serverId)->first()
            ?? $this->operation($serverId);
        if ($row === null) {
            return null;
        }

        $state = $this->decode($row->coordination_state);
        if ($state === null) {
            return null;
        }

        // Older current-flow checkpoints waited for a separate client-test
        // acceptance after every provider write was already verified.
        // Verification is now the terminal state; release that stale slot.
        if ($state['stage'] === 'completed' && $row->status === 'awaiting_coordination') {
            DB::table(self::TABLE)->where('id', $row->id)
                ->where('status', 'awaiting_coordination')
                ->where('active_server_id', $serverId)
                ->update([
                    'status' => 'completed',
                    'active_server_id' => null,
                    'coordination_state' => self::encode($state),
                    'updated_at' => now(),
                ]);
        }

        return [
            'operationId' => (int) $row->id,
            'stage' => $row->status === 'superseded' ? 'superseded' : $state['stage'],
            'oldIp' => $state['oldIp'],
            'newIp' => $state['newIp'],
            'node' => is_string($state['node']['name'] ?? null) ? $state['node']['name'] : 'Node',
            'owner' => $state['owner'] === $actorId,
            'steps' => array_map(static fn (array $step): array => [
                'kind' => $step['kind'],
                'name' => $step['name'],
                'state' => $step['state'],
                'targetId' => $step['kind'] === 'node' ? $state['node']['uuid'] : $step['record']['id'],
            ], $state['steps']),
            'next' => $this->next($state),
            'priorIpHistory' => $state['priorIpHistory'] ?? null,
            'lastFailure' => $state['lastFailure'] ?? null,
            'historicalReviewedStep' => $state['historicalReviewedStep'] ?? null,
        ];
    }

    /**
     * Build the execution plan from the already verified Cloud action.
     * The journal compare-and-set prevents two concurrent preparations without
     * holding a cache lock while provider inventories are read.
     *
     * @return array<string,mixed>
     */
    public function prepare(int $actorId, int $serverId, ?int $expectedOperationId = null): array
    {
        [$row, $state] = $this->buildPlan($actorId, $serverId, $expectedOperationId);
        $this->savePlan($row, $serverId, $state);

        return $this->status($actorId, $serverId)
            ?? throw new RuntimeException('Coordination plan was not saved.');
    }

    /**
     * Exceptional recovery only: re-preview the exact targets for an already
     * verified Cloud IP change. No provider writes or durable reservation.
     *
     * @return array{token:string,oldIp:string,newIp:string,node:string,address:string,dns:list<string>}
     */
    public function previewRecovery(int $actorId, int $serverId, int $operationId): array
    {
        [$row, $state] = $this->buildPlan($actorId, $serverId, $operationId, recovery: true);
        $token = bin2hex(random_bytes(12));
        Cache::put('ari7:recovery:'.$actorId.':'.$token, [
            'operationId' => (int) $row->id,
            'serverId' => $serverId,
            'previousState' => $row->coordination_state,
            'state' => $state,
        ], now()->addMinutes(5));

        return [
            'token' => $token,
            'oldIp' => $state['oldIp'],
            'newIp' => $state['newIp'],
            'node' => $state['node']['name'],
            'address' => $state['node']['address'],
            'dns' => array_column(array_slice($state['steps'], 1), 'name'),
        ];
    }

    /** Consume the exceptional recovery preview; the same queue runs the plan. */
    public function confirmRecovery(int $actorId, int $serverId, string $token): int
    {
        $this->access->handle($actorId);
        if (! $this->enabled() || preg_match('/\A[a-f0-9]{24}\z/D', $token) !== 1) {
            throw new RuntimeException('IPv4 recovery confirmation is unavailable.');
        }

        $draft = Cache::pull('ari7:recovery:'.$actorId.':'.$token);
        $row = $this->active($serverId);
        if (! is_array($draft) || ($draft['serverId'] ?? null) !== $serverId
            || ($draft['operationId'] ?? null) !== (int) $row->id
            || (int) $row->actor_user_id !== $actorId || $row->status !== 'awaiting_coordination'
            || ! array_key_exists('previousState', $draft)
            || $draft['previousState'] !== $row->coordination_state
            || ! is_array($draft['state'] ?? null)) {
            throw new RuntimeException('IPv4 recovery preview expired or changed.');
        }

        $state = $draft['state'];
        if ($state['oldIp'] !== $row->old_ipv4 || $state['newIp'] !== $row->new_ipv4
            || $state['cloudActionId'] !== ($row->action_id === null ? null : (int) $row->action_id)) {
            throw new RuntimeException('IPv4 recovery preview expired or changed.');
        }

        // No lock spans provider calls. If the original queue has already
        // prepared a plan, this conditional update cannot replace it.
        $this->savePlan($row, $serverId, $state);

        return (int) $row->id;
    }

    /** @return array{0:object,1:array<string,mixed>} */
    private function buildPlan(int $actorId, int $serverId, ?int $expectedOperationId, bool $recovery = false): array
    {
        $this->access->handle($actorId);
        if (! $this->enabled()) {
            throw new RuntimeException('Cloud DNS/Node coordination writes are disabled.');
        }

        $row = $this->active($serverId);
        $automatic = ChangeAdminArianetIpv4::pendingAutomatic($row->coordination_state);
        if (($expectedOperationId !== null && (int) $row->id !== $expectedOperationId)
            || (int) $row->actor_user_id !== $actorId
            || $row->status !== 'awaiting_coordination') {
            throw new RuntimeException('IPv4 coordination is unavailable or already registered.');
        }
        if ($recovery) {
            // Only an unplanned, already reviewed/verified Cloud change is
            // eligible. Never replay a legacy plan or overwrite any checkpoint.
            if ($row->coordination_state !== null && $automatic === null) {
                throw new RuntimeException('IPv4 coordination is already registered.');
            }
        } elseif ($automatic === null || $automatic['verifiedActionId'] === null
            || $automatic['verifiedActionId'] < 1
            || $automatic['verifiedActionId'] !== (int) $row->action_id
            || $automatic['verifiedIp'] !== $row->new_ipv4) {
            throw new RuntimeException('IPv4 coordination is unavailable or already registered.');
        }

        $report = $this->impact->handle($actorId, $serverId, minimalNodeIdentity: true, retryableReads: true);
        if ($report['ready'] !== true || $report['issues'] !== []
            || ! is_string($report['newIp']) || $report['newIp'] !== $row->new_ipv4
            || $report['oldIp'] !== $row->old_ipv4
            || $report['standalone'] === true) {
            throw new RuntimeException('Selected Node or DNS ownership requires review.');
        }

        if (! $recovery && ! ChangeAdminArianetIpv4::matchesScope(
            $automatic['scopeHash'], $report['nodeSnapshot'], $report['dns'], $report['hosts'],
        )) {
            throw new RuntimeException('Selected Node or DNS targets changed; refresh the preview.');
        }

        $oldIp = $row->old_ipv4;
        $newIp = $row->new_ipv4;
        if (! self::publicIp($oldIp) || ! self::publicIp($newIp) || $oldIp === $newIp) {
            throw new RuntimeException('Cloud old or new public IPv4 is unverified.');
        }

        $nodeSnapshot = $report['nodeSnapshot'] ?? null;
        if (! is_array($nodeSnapshot) || ! is_string($nodeSnapshot['uuid'] ?? null)) {
            throw new RuntimeException('Selected Node management endpoint is unavailable.');
        }
        $node = $nodeSnapshot;
        $this->nodes->validateManagementIpv4($actorId, $newIp);

        // InspectAdminArianetIpv4Dependencies already fetched the complete
        // Node/Host inventories and proved ownership/collision safety. Reuse
        // that exact snapshot instead of fetching both inventories again.
        $targetHosts = [];
        foreach ($report['hosts'] as $host) {
            if ($host['shared'] || $host['unverified'] || $host['type'] !== 'hostname') {
                throw new RuntimeException('A selected Host is no longer owned by this Node.');
            }
            $targetHosts[] = self::hostIdentity($host);
        }

        $steps = [];
        foreach ($report['dns'] as $entry) {
            // Reuse the exact safe record already verified by this fresh audit.
            $snapshot = $report['dnsSnapshots'][$entry['recordId']];
            $record = $snapshot['record'];
            if ($record['id'] !== $entry['recordId']
                || $record['content'] !== $oldIp
                || $record['name'] !== $entry['hostname']
                || $record['proxied'] !== $entry['proxied']
                || $record['editable'] !== true
                || ! $entry['matched']) {
                throw new RuntimeException('A selected DNS record changed after preview.');
            }

            $steps[] = [
                'kind' => 'dns',
                'name' => $record['name'],
                'state' => 'ready',
                'zoneId' => $snapshot['zoneId'],
                'zone' => $snapshot['zone'],
                'record' => $record,
            ];
        }

        if ($steps === [] || count($steps) > 10) {
            throw new RuntimeException('No supported managed DNS records were selected.');
        }

        // The dependency audit already checked every managed reference to
        // both IPs and every peer endpoint. The exact selected records from
        // that audit bind their IDs, zones and proxy settings.

        $node['name'] = is_string($report['nodeName']) ? $report['nodeName'] : 'Node';
        array_unshift($steps, ['kind' => 'node', 'name' => $node['name'], 'state' => 'ready']);

        $state = [
            'mode' => 'automatic-ipv4',
            'stage' => 'ready',
            'owner' => $actorId,
            'oldIp' => $oldIp,
            'newIp' => $newIp,
            'serverId' => $serverId,
            'node' => $node,
            'hosts' => $targetHosts,
            'steps' => $steps,
            'cloudActionId' => $row->action_id === null ? null : (int) $row->action_id,
        ];
        // Snapshot the advisory before the new Node allocation, so the
        // completed operation cannot warn about its own newly created history.
        try {
            $state['priorIpHistory'] = app(NetworkIpRegistry::class)->nodeHistory($newIp);
        } catch (Throwable $exception) {
            Log::warning('network_ip_registry.lookup_failed', ['exception_type' => $exception::class]);
        }
        if ($recovery) {
            $state['recovery'] = true;
        }

        return [$row, $state];
    }

    /** @param array<string,mixed> $state */
    private function savePlan(object $row, int $serverId, array $state): void
    {
        $updated = $this->checkpoint(DB::table(self::TABLE)->where('id', $row->id)
            ->where('status', 'awaiting_coordination')
            ->where('active_server_id', $serverId), $row->coordination_state)
            ->update(['coordination_state' => self::encode($state), 'updated_at' => now()]);
        if ($updated !== 1) {
            throw new RuntimeException('IPv4 coordination was prepared by another request.');
        }
    }

    /**
     * Process ready steps with one scoped audit. A worker may yield between
     * verified steps to avoid spending the remaining timeout on another write.
     * Return false only when a safe continuation is still required.
     */
    public function continueDns(
        int $actorId,
        int $serverId,
        ?int $expectedOperationId = null,
        bool $preflightAlreadyVerified = false,
        ?float $stopBefore = null,
    ): bool {
        $this->access->handle($actorId);
        if (! $this->enabled()) {
            throw new RuntimeException('Cloud DNS/Node coordination writes are disabled.');
        }

        [$row, $state] = $this->load($serverId, $actorId);
        $this->assertExpectedOperation($row, $expectedOperationId);
        if ($state['stage'] === 'completed') {
            return true;
        }
        if (! in_array($state['stage'], ['ready', 'applying'], true)) {
            throw new RuntimeException('IPv4 coordination is not ready to continue.');
        }

        $index = $this->next($state);
        if ($index === null || $state['steps'][$index]['state'] === 'uncertain') {
            return true;
        }

        if ($preflightAlreadyVerified) {
            $this->assertCloud($actorId, $serverId, $state);
        } else {
            $this->assertCloudAndInventory($actorId, $serverId, $state);
        }

        $executed = false;
        while (($index = $this->next($state)) !== null) {
            if ($executed && $stopBefore !== null && microtime(true) >= $stopBefore) {
                return false;
            }
            if ($state['steps'][$index]['state'] === 'uncertain') {
                return true;
            }
            if ($state['steps'][$index]['state'] !== 'ready') {
                throw new RuntimeException('The next IPv4 step is not executable.');
            }

            $this->executeClaimedStep($actorId, $serverId, $row, $state, $index);
            $executed = true;
            if (DB::table(self::TABLE)->where('id', $row->id)->value('status') === 'completed') {
                return true;
            }
            [$row, $state] = $this->load($serverId, $actorId);
            $this->assertExpectedOperation($row, $expectedOperationId);
        }

        return true;
    }

    /**
     * GET-only recovery. False means a missing former server was reviewed:
     * do not dispatch the historical plan again.
     */
    public function reconcile(
        int $actorId,
        int $serverId,
        ?int $expectedOperationId = null,
    ): bool {
        $this->access->handle($actorId);
        if (! $this->readEnabled()) {
            throw new RuntimeException('Cloud coordination reads are unavailable.');
        }

        [$row, $state] = $this->load($serverId, $actorId);
        $this->assertExpectedOperation($row, $expectedOperationId);
        $index = $this->next($state);
        if ($state['stage'] !== 'applying' || $index === null
            || ($state['steps'][$index]['state'] ?? null) !== 'uncertain') {
            throw new RuntimeException('No ambiguous step is awaiting GET reconciliation.');
        }

        try {
            $this->assertCloud($actorId, $serverId, $state);
        } catch (Throwable $exception) {
            // An old missing server cannot satisfy normal reconciliation.
            // Review the exact ambiguous target without claiming historical
            // success or releasing the address before a verified new owner.
            if (now()->lessThan(CarbonImmutable::parse($row->updated_at)->addMinutes(10))
                || ! app(ArianetCloudReadClient::class)->serverMissing($serverId)) {
                throw $exception;
            }
            $this->assertStepAtNewIp($actorId, $state, $index);
            $state['stage'] = 'historical_reviewed';
            $state['historicalReviewedStep'] = $index;
            if ($this->checkpoint(DB::table(self::TABLE)->where('id', $row->id)
                ->where('status', 'awaiting_coordination')->where('active_server_id', $serverId)
                ->where('updated_at', $row->updated_at), $row->coordination_state)
                ->update(['coordination_state' => self::encode($state), 'updated_at' => now()]) !== 1) {
                throw new RuntimeException('Verified IPv4 step could not be committed to its journal.');
            }

            return false;
        }
        $this->assertStepAtNewIp($actorId, $state, $index);
        $this->completeStep((int) $row->id, $serverId, $state, $index, $row->coordination_state);

        return true;
    }

    /**
     * Atomically claim the step before the remote request. The claim is a
     * database compare-and-set, not a lock held during provider I/O.
     *
     * @param  array<string,mixed>  $state
     */
    private function executeClaimedStep(
        int $actorId,
        int $serverId,
        object $row,
        array $state,
        int $index,
    ): void {
        if (! in_array($state['stage'], ['ready', 'applying'], true)
            || $this->next($state) !== $index
            || ($state['steps'][$index]['state'] ?? null) !== 'ready') {
            throw new RuntimeException('This IPv4 step was already claimed or is not next.');
        }

        $step = $state['steps'][$index];
        $node = $step['kind'] === 'node';
        $claimedJson = null;
        // The shared action invokes this inside its existing resource lock,
        // after all target reads and immediately before the provider write.
        $claim = function () use ($row, $serverId, $state, $index, &$claimedJson): void {
            $state['stage'] = 'applying';
            $state['steps'][$index]['state'] = 'uncertain';
            $json = self::encode($state);
            $claimed = $this->checkpoint(DB::table(self::TABLE)->where('id', $row->id)
                ->where('status', 'awaiting_coordination')
                ->where('active_server_id', $serverId), $row->coordination_state)
                ->update(['coordination_state' => $json, 'updated_at' => now()]);
            if ($claimed !== 1) {
                throw new RuntimeException('This IPv4 step was claimed by another request.');
            }
            $claimedJson = $json;
        };

        try {
            if ($node) {
                $this->nodes->updateReplacementAddress(
                    $actorId,
                    $state['node'],
                    $state['newIp'],
                    addressOnly: true,
                    managementEndpointOnly: true,
                    beforeChange: $claim,
                );
            } else {
                $this->dns->changeA(
                    $actorId,
                    $step['zoneId'],
                    $step['zone'],
                    $step['record'],
                    $state['newIp'],
                    $step['record']['proxied'],
                    beforeChange: $claim,
                    requireUniqueHostname: true,
                    compareTargetOnly: true,
                    reportFailure: false,
                );
            }

            // Both shared actions already verify their exact target after PATCH.
            // A second outer GET adds latency without new evidence.
            if ($claimedJson === null) {
                throw new RuntimeException('IPv4 step returned without a write claim.');
            }
            $this->completeStep((int) $row->id, $serverId, $state, $index, $claimedJson);
        } catch (Throwable $exception) {
            if ($claimedJson === null && self::retryableReadFailure($exception)) {
                throw $exception;
            }
            $saved = $claimedJson === null ? $state : $this->decode($claimedJson);
            if ($saved !== null) {
                $saved['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception)
                    + ['stage' => $node ? 'node_address' : 'dns_update'];
                $this->checkpoint(DB::table(self::TABLE)->where('id', $row->id)
                    ->where('status', 'awaiting_coordination')->where('active_server_id', $serverId), $claimedJson ?? $row->coordination_state)
                    ->update(['coordination_state' => self::encode($saved), 'updated_at' => now()]);
            }
            CriticalOperationLog::failure('ipv4_change', $node ? 'node_address' : 'dns_update', [
                'operation_id' => (int) $row->id, 'server_id' => $serverId,
            ], $exception, $node ? $state['node']['uuid'] : $step['record']['id']);

            if ($claimedJson === null) {
                throw new RuntimeException('IPv4 target verification failed before write.', 0, $exception);
            }

            // The durable checkpoint forbids replay, including after a failed verification GET.
            throw new RuntimeException('Provider outcome requires GET reconciliation; do not repeat.', 0, $exception);
        }
    }

    /** Only unclaimed reads/lock contention can be retried by the worker. */
    public static function retryableReadFailure(Throwable $exception): bool
    {
        $status = CriticalOperationLog::providerHttpStatus($exception);

        return $exception instanceof ConnectionException
            || $exception instanceof LockTimeoutException
            || $status === 429
            || ($status !== null && $status >= 500)
            || in_array($exception->getMessage(), [
                'Arianet Cloud connection failed.',
                'New IPv4 is not independently verified.',
            ], true);
    }

    /** Full but narrowly scoped audit, executed once before the write sequence. */
    private function assertCloudAndInventory(int $actorId, int $serverId, array $state): void
    {
        $this->assertCloud($actorId, $serverId, $state);

        $nodeStep = $state['steps'][0];
        if ($nodeStep['state'] === 'verified') {
            $expectedNode = $this->expectedNode($state);
            $currentNode = $this->nodes->managementEndpointSnapshot($actorId, $state['node']['uuid']);
            if (self::nodeIdentity($currentNode) !== self::nodeIdentity($expectedNode)) {
                throw new RuntimeException('Selected Node management IP, UUID or port changed.');
            }
        }

        $dnsIds = [];
        $verifiedDnsIds = [];
        $targetNames = [];
        foreach ($state['steps'] as $step) {
            if ($step['kind'] !== 'dns') {
                continue;
            }

            $dnsIds[] = $step['record']['id'];
            $targetNames[] = strtolower($step['name']);
            if ($step['state'] === 'verified') {
                $record = $this->dns->oneUniqueA(
                    $actorId,
                    $step['zoneId'],
                    $step['zone'],
                    $step['record']['id'],
                );
                if ($record['name'] !== $step['record']['name']
                    || $record['type'] !== 'A'
                    || $record['content'] !== $state['newIp']
                    || $record['proxied'] !== $step['record']['proxied']) {
                    throw new RuntimeException('A verified DNS record no longer matches its checkpoint.');
                }
                $verifiedDnsIds[] = $step['record']['id'];
            }
        }

        $this->dns->assertOnlyIpReferences($actorId, $state['oldIp'], $dnsIds);
        $this->dns->assertOnlyIpReferences($actorId, $state['newIp'], $verifiedDnsIds);

        $endpoints = array_fill_keys(array_map('strtolower', [
            $state['node']['address'], $state['oldIp'], $state['newIp'], ...$targetNames,
        ]), true);
        $expectedHosts = $state['hosts'] ?? $this->legacyTargetHosts($state);
        $expectedHostIds = array_fill_keys(array_column($expectedHosts, 'uuid'), true);
        $inventory = $this->hosts->replacementInventory($actorId);
        $currentTargets = [];

        foreach ($inventory as $host) {
            $related = isset($expectedHostIds[$host['uuid']])
                || in_array($state['node']['uuid'], $host['nodes'], true)
                || isset($endpoints[strtolower($host['address'])]);
            if (! $related) {
                continue;
            }
            $currentTargets[$host['uuid']] = self::hostIdentity($host);
        }

        foreach ($expectedHosts as $expectedHost) {
            $current = $currentTargets[$expectedHost['uuid']] ?? null;
            if ($current === null || $current !== self::hostIdentity($expectedHost)) {
                throw new RuntimeException('A selected Host assignment or endpoint changed.');
            }
        }
        foreach (array_keys($currentTargets) as $uuid) {
            if (! isset($expectedHostIds[$uuid])) {
                throw new RuntimeException('Another Host now shares a selected endpoint.');
            }
        }

        foreach ($this->nodes->managementEndpoints($actorId) as $peer) {
            if ($peer['uuid'] !== $state['node']['uuid']
                && isset($endpoints[strtolower($peer['address'])])) {
                throw new RuntimeException('Another Node now shares a selected endpoint.');
            }
        }
    }

    private function assertCloud(int $actorId, int $serverId, array $state): void
    {
        $detail = $this->cloud->detail($actorId, $serverId);
        $operation = $this->changes->status($actorId, $serverId);
        if ($detail['ipv4'] !== $state['newIp']
            || ! self::publicIp($detail['ipv4'])
            || ($operation['status'] ?? null) !== 'awaiting_coordination') {
            throw new RuntimeException('Cloud IPv4 or operation status changed.');
        }
    }

    private function assertStepAtNewIp(int $actorId, array $state, int $index): void
    {
        $step = $state['steps'][$index];
        if ($step['kind'] === 'node') {
            $expected = $state['node'];
            $expected['address'] = $state['newIp'];
            $current = $this->nodes->managementEndpointSnapshot($actorId, $state['node']['uuid']);
            if (self::nodeIdentity($current) !== self::nodeIdentity($expected)) {
                throw new RuntimeException('Node address update has not been verified.');
            }

            return;
        }

        if ($step['kind'] !== 'dns') {
            throw new RuntimeException('Unsupported IPv4 coordination step.');
        }

        $current = $this->dns->oneUniqueA($actorId, $step['zoneId'], $step['zone'], $step['record']['id']);
        if ($current['name'] !== $step['record']['name']
            || $current['type'] !== 'A'
            || $current['content'] !== $state['newIp']
            || $current['proxied'] !== $step['record']['proxied']) {
            throw new RuntimeException('DNS update has not been verified.');
        }
    }

    private function completeStep(
        int $rowId,
        int $serverId,
        array $state,
        int $index,
        ?string $claimedJson = null,
    ): void {
        $claimedJson ??= self::encode($state);
        $state['steps'][$index]['state'] = 'verified';
        $terminal = $this->next($state) === null;
        $state['stage'] = $terminal ? 'completed' : 'applying';

        $updated = $this->checkpoint(DB::table(self::TABLE)->where('id', $rowId)
            ->where('status', 'awaiting_coordination')
            ->where('active_server_id', $serverId), $claimedJson)
            ->update([
                'status' => $terminal ? 'completed' : 'awaiting_coordination',
                'active_server_id' => $terminal ? null : $serverId,
                'coordination_state' => self::encode($state),
                'updated_at' => now(),
            ]);
        if ($updated !== 1) {
            throw new RuntimeException('Verified IPv4 step could not be committed to its journal.');
        }
        if ($state['steps'][$index]['kind'] === 'node') {
            app(NetworkIpRegistry::class)->capturePrimary('node_management', $state['node']['uuid'], $state['newIp'], $state['oldIp']);
        }
    }

    /** MySQL stores normalized JSON; compare JSON values rather than serialized text. */
    private function checkpoint(Builder $query, ?string $expected): Builder
    {
        if ($expected === null) {
            return $query->whereNull('coordination_state');
        }

        return DB::connection()->getDriverName() === 'mysql'
            ? $query->whereRaw('coordination_state = CAST(? AS JSON)', [$expected])
            : $query->where('coordination_state', $expected);
    }

    private function expectedNode(array $state): array
    {
        $node = $state['node'];
        foreach ($state['steps'] as $step) {
            if ($step['kind'] === 'node' && $step['state'] === 'verified') {
                $node['address'] = $state['newIp'];
            }
        }

        return $node;
    }

    /** @return array{uuid:string,address:string,port:int} */
    private static function nodeIdentity(array $node): array
    {
        $uuid = $node['uuid'] ?? null;
        $address = $node['address'] ?? null;
        $port = $node['port'] ?? null;
        if (! is_string($uuid) || ! is_string($address) || ! is_int($port)) {
            throw new RuntimeException('Node management endpoint identity is incomplete.');
        }

        return ['uuid' => strtolower($uuid), 'address' => $address, 'port' => $port];
    }

    /** @return array{uuid:string,address:string,nodes:list<string>} */
    private static function hostIdentity(array $host): array
    {
        $uuid = $host['uuid'] ?? null;
        $address = $host['address'] ?? null;
        $nodes = $host['nodes'] ?? null;
        if (! is_string($uuid) || ! is_string($address) || ! is_array($nodes)) {
            throw new RuntimeException('Selected Host ownership data is incomplete.');
        }
        $members = array_values(array_map(
            static fn (mixed $member): string => strtolower((string) $member),
            $nodes,
        ));
        sort($members, SORT_STRING);

        return ['uuid' => strtolower($uuid), 'address' => strtolower($address), 'nodes' => $members];
    }

    /** @return list<array<string,mixed>> */
    private function legacyTargetHosts(array $state): array
    {
        $nodeUuid = $state['node']['uuid'];
        $names = array_map('strtolower', array_column(array_filter(
            $state['steps'],
            static fn (array $step): bool => $step['kind'] === 'dns',
        ), 'name'));
        $endpoints = array_map('strtolower', [
            $state['node']['address'], $state['oldIp'], $state['newIp'], ...$names,
        ]);

        return array_values(array_map(
            static fn (array $host): array => self::hostIdentity($host),
            array_filter(
                $state['inventory'] ?? [],
                static fn (array $host): bool => in_array($nodeUuid, $host['nodes'], true)
                    || in_array(strtolower($host['address']), $endpoints, true),
            ),
        ));
    }

    private function next(array $state): ?int
    {
        foreach ($state['steps'] as $index => $step) {
            if ($step['state'] !== 'verified') {
                return $index;
            }
        }

        return null;
    }

    private function assertExpectedOperation(object $row, ?int $expectedOperationId): void
    {
        if ($expectedOperationId !== null && (int) $row->id !== $expectedOperationId) {
            throw new RuntimeException('This confirmation belongs to another operation.');
        }
    }

    /** @return array{0:object,1:array<string,mixed>} */
    private function load(int $serverId, int $actorId): array
    {
        $row = $this->active($serverId);
        $state = $this->decode($row->coordination_state);
        if ($row->status !== 'awaiting_coordination' || $state === null
            || $state['owner'] !== $actorId || $state['serverId'] !== $serverId
            || $state['oldIp'] !== $row->old_ipv4 || $state['newIp'] !== $row->new_ipv4
            || ! array_key_exists('cloudActionId', $state)
            || $state['cloudActionId'] !== ($row->action_id === null ? null : (int) $row->action_id)
            || ($state['cloudActionId'] === null
                ? ($state['recovery'] ?? false) !== true
                : $state['cloudActionId'] < 1)) {
            throw new RuntimeException('Operation belongs to another actor or has changed.');
        }

        return [$row, $state];
    }

    /** @return array<string,mixed>|null */
    private function decode(?string $json): ?array
    {
        if ($json === null || ChangeAdminArianetIpv4::isStandalone($json)
            || ChangeAdminArianetIpv4::pendingAutomatic($json) !== null) {
            return null;
        }

        $state = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($state)) {
            throw new RuntimeException('Coordination checkpoint is invalid.');
        }

        // Accept the already deployed automatic checkpoint once, then use the
        // single canonical mode. DNS-only v1 and staged v2 are not executable.
        if (($state['mode'] ?? null) !== 'automatic-ipv4' && ($state['version'] ?? null) !== 3) {
            return null;
        }
        $state['mode'] = 'automatic-ipv4';
        unset($state['version']);

        if (! is_array($state['steps'] ?? null) || ! is_array($state['node'] ?? null)
            || ! is_string($state['stage'] ?? null)
            || ! is_int($state['owner'] ?? null) || ! is_int($state['serverId'] ?? null)
            || ! is_string($state['oldIp'] ?? null) || ! is_string($state['newIp'] ?? null)) {
            throw new RuntimeException('Coordination checkpoint is invalid.');
        }

        $kinds = array_column($state['steps'], 'kind');
        if (count($kinds) < 2 || count($kinds) > 11
            || $kinds !== ['node', ...array_fill(0, count($kinds) - 1, 'dns')]) {
            throw new RuntimeException('Coordination checkpoint has invalid Node/DNS steps.');
        }
        foreach ($state['steps'] as $step) {
            if (! in_array($step['state'] ?? null, ['ready', 'uncertain', 'verified'], true)) {
                throw new RuntimeException('Coordination checkpoint contains an invalid step.');
            }
        }

        if (! isset($state['hosts']) && is_array($state['inventory'] ?? null)) {
            $state['hosts'] = $this->legacyTargetHosts($state);
        }
        if (! is_array($state['hosts'] ?? null)) {
            throw new RuntimeException('Coordination Host ownership snapshot is invalid.');
        }

        if ($state['stage'] === 'awaiting_client_test' && $this->next($state) === null) {
            $state['stage'] = 'completed';
        }

        return $state;
    }

    private function operation(int $serverId): ?object
    {
        if ($serverId < 1) {
            throw new RuntimeException('Invalid Cloud server ID.');
        }

        return DB::table(self::TABLE)->where('cloud_server_id', $serverId)->latest('id')->first();
    }

    private function active(int $serverId): object
    {
        $row = DB::table(self::TABLE)->where('active_server_id', $serverId)->first();
        if ($row === null) {
            throw new RuntimeException('No active Cloud IP change exists.');
        }

        return $row;
    }

    private static function publicIp(mixed $ip): bool
    {
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === $ip
            && (int) explode('.', $ip)[0] < 224;
    }

    /** @param array<string,mixed> $state */
    private static function encode(array $state): string
    {
        return json_encode($state, JSON_THROW_ON_ERROR);
    }
}
