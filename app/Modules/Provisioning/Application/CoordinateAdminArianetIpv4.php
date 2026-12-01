<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * ARI-03: verified DNS and Node-IP continuation after a confirmed Cloud IPv4 change.
 * Each PATCH is journaled first; ambiguous outcomes use GET-only recovery.
 */
final readonly class CoordinateAdminArianetIpv4
{
    private const TABLE = 'arianet_cloud_ipv4_changes';

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private InspectAdminArianetIpv4Dependencies $impact,
        private ChangeAdminArianetIpv4 $changes,
        private ReadAdminArianetCloud $cloud,
        private PreviewAdminArianetIpv4Change $preview,
        private ManageAdminNodes $nodes,
        private ManageAdminHosts $hosts,
        private ManageCloudflareDns $dns,
    ) {}

    public function enabled(bool $legacy = false): bool
    {
        return $this->dns->wizardEnabled()
            && ($legacy || config('services.remnawave.writes_enabled') === true);
    }

    public function readEnabled(): bool
    {
        return $this->dns->readEnabled();
    }

    /**
     * Read-only status. Does not disclose raw provider snapshots or credentials.
     *
     * @return array<string,mixed>|null
     */
    public function status(int $actorId, int $serverId): ?array
    {
        $this->access->handle($actorId);
        $operation = DB::table(self::TABLE)->where('active_server_id', $serverId)->first()
            ?? $this->operation($serverId);
        $state = $operation === null ? null : $this->decode($operation->coordination_state);
        if ($state === null) {
            return null;
        }

        return [
            'operationId' => (int) $operation->id,
            'version' => $state['version'],
            'stage' => $state['stage'],
            'oldIp' => $state['oldIp'],
            'newIp' => $state['newIp'],
            'node' => $state['node']['name'],
            'owner' => $state['owner'] === $actorId,
            'steps' => array_map(static fn (array $step): array => [
                'kind' => $step['kind'],
                'name' => $step['name'],
                'state' => $step['state'],
            ], $state['steps']),
            'next' => $this->next($state),
        ];
    }

    /** @return array<string,mixed> */
    public function prepare(int $actorId, int $serverId, ?int $expectedOperationId = null, int $version = 2): array
    {
        $this->access->handle($actorId);
        if (! $this->enabled()) {
            throw new RuntimeException('Cloud DNS/Node coordination writes are disabled.');
        }

        return $this->lock($serverId, function () use ($actorId, $serverId, $expectedOperationId, $version): array {
            $this->access->handle($actorId);
            $isV3 = self::isAutomaticVersion($version);
            $row = $this->active($serverId);
            $automatic = ChangeAdminArianetIpv4::pendingAutomatic($row->coordination_state);
            // The exact Cloud action and resulting IPv4 are already journaled.
            // Arianet's write gate applies only to the initial Cloud mutation.
            if (($expectedOperationId !== null && (int) $row->id !== $expectedOperationId)
                || (int) $row->actor_user_id !== $actorId
                || $row->status !== 'awaiting_coordination'
                || ($version === 3
                    ? ($automatic === null
                        || $automatic['verifiedActionId'] === null
                        || $automatic['verifiedActionId'] < 1
                        || $automatic['verifiedActionId'] !== (int) $row->action_id
                        || $automatic['verifiedIp'] !== $row->new_ipv4)
                    : ($version !== 2 || $row->coordination_state !== null))) {
                throw new RuntimeException('IPv4 coordination is unavailable or already registered.');
            }

            // The existing complete impact audit is the ownership gate. Never
            // infer that a Host belonging to a different VPS is safe to move.
            $report = $this->impact->handle($actorId, $serverId, minimalNodeIdentity: $isV3);
            if ($report['ready'] !== true || $report['issues'] !== []
                || ! is_string($report['newIp']) || $report['newIp'] !== $row->new_ipv4
                || $report['oldIp'] !== $row->old_ipv4 || count($report['hosts']) > 10
                || count($report['dns']) > 10) {
                throw new RuntimeException('Host/Node/DNS ownership is not fully verified; review the impact report.');
            }
            if ($automatic !== null && ! hash_equals($automatic['scopeHash'], ChangeAdminArianetIpv4::scopeHash(
                $report['nodeSnapshot'], $report['dns'], $report['hosts'],
            ))) {
                throw new RuntimeException('Confirmed Node or DNS targets changed; manual review required.');
            }
            $old = $row->old_ipv4;
            $new = $row->new_ipv4;
            if (! self::publicIp($old) || ! self::publicIp($new) || $old === $new) {
                throw new RuntimeException('Cloud old or new public IPv4 is unverified.');
            }

            $cloud = $this->cloud->detail($actorId, $serverId);
            $identity = $this->preview->handle($actorId, $serverId, $row->old_ipv4);
            if ($cloud['ipv4'] !== $new || $identity['nodeUuid'] === null) {
                throw new RuntimeException('Cloud IPv4 or linked Node changed.');
            }

            if ($isV3) {
                $node = $this->nodes->managementEndpointSnapshot($actorId, $identity['nodeUuid']);
                $changedEndpointFields = [];
                if ($node['uuid'] !== strtolower($identity['nodeUuid'])) {
                    $changedEndpointFields[] = 'uuid';
                }
                if ($node['address'] !== $report['nodeAddress']) {
                    $changedEndpointFields[] = 'address';
                }
                if ($node['port'] !== 2222) {
                    $changedEndpointFields[] = 'port';
                }
                if ($changedEndpointFields !== []) {
                    throw new RuntimeException('Node identity changed during coordination: '.implode(',', $changedEndpointFields));
                }
                $this->nodes->validateManagementIpv4($actorId, $new);
            } else {
                $node = $this->nodes->replacementSnapshot($actorId, $identity['nodeUuid']);
                if ($node['address'] !== $report['nodeAddress'] || $node['disabled'] || $node['port'] !== 2222) {
                    throw new RuntimeException('Node changed after dependency review.');
                }
                $this->nodes->validateRegistrationIdentity($actorId, $node['name'], $new);
            }
            $inventory = $this->hosts->replacementInventory($actorId);
            $peers = $isV3
                ? $this->nodes->managementEndpoints($actorId)
                : $this->nodes->replacementAddresses($actorId);
            $nodeChanged = $isV3
                ? self::nodeIdentity($node) !== self::nodeIdentity($report['nodeSnapshot'])
                : self::legacyNodeIdentity($node) !== self::legacyNodeIdentity($report['nodeSnapshot']);
            if ($nodeChanged || $inventory !== $report['hostInventory'] || $peers !== $report['peerInventory']) {
                throw new RuntimeException('Node or dependency inventory changed after ownership audit.');
            }
            $hostIndex = array_column($inventory, null, 'uuid');
            $steps = [];

            foreach ($report['dns'] as $entry) {
                $snapshot = $this->dns->replacementRecord($actorId, $entry['hostname']);
                $record = $snapshot['record'];
                if ($record['id'] !== $entry['recordId']
                    || $record['content'] !== $old || $record['name'] !== $entry['hostname']
                    || $record['proxied'] !== $entry['proxied'] || $record['editable'] !== true
                    || ! $entry['matched']) {
                    throw new RuntimeException('DNS record changed after dependency review.');
                }
                $steps[] = [
                    'kind' => 'dns', 'name' => $record['name'], 'state' => 'ready',
                    'zoneId' => $snapshot['zoneId'], 'zone' => $snapshot['zone'],
                    'record' => $record,
                ];
            }

            foreach ($report['hosts'] as $host) {
                $current = $hostIndex[$host['uuid']] ?? null;
                $explicit = $current !== null && $current['nodes'] === [$node['uuid']];
                $legacyConfigMatches = ! self::hasLegacyNodeSnapshot($node);
                if (self::hasLegacyNodeSnapshot($node)) {
                    $legacyConfigMatches = $current !== null
                        && $current['profileUuid'] === $node['profileUuid']
                        && in_array($current['inboundUuid'], $node['inboundUuids'], true);
                }
                $sameNodeDomain = $current !== null && $current['nodes'] === []
                    && ($host['domainMatched'] ?? false) === true
                    && (strtolower($current['address']) === strtolower($node['address'])
                        || ($node['address'] === $old
                            && $legacyConfigMatches
                            && in_array(strtolower($current['address']), array_column($report['dns'], 'hostname'), true)));
                if ((! $explicit && ! $sameNodeDomain)
                    || $host['shared'] || $host['unverified'] || $host['type'] !== 'hostname'
                    || $current['address'] !== $host['address']) {
                    throw new RuntimeException('Host ownership changed after dependency review.');
                }
            }
            if ($steps === [] || count($steps) > 10) {
                throw new RuntimeException('No bounded DNS coordination steps are available.');
            }
            $targetRecordIds = array_column(array_column($steps, 'record'), 'id');
            $this->dns->assertOnlyIpReferences($actorId, $old, $targetRecordIds);
            $this->dns->assertNoIpReferences($actorId, $new);
            $nodeName = self::hasLegacyNodeSnapshot($node) ? $node['name'] : $report['nodeName'];
            // Version 2 remains supported for already-approved legacy callbacks.
            // PHPStan narrows the nullable journal branch to v3 after the guard above.
            // @phpstan-ignore if.alwaysTrue
            if ($isV3) {
                $node['name'] = $nodeName;
            }
            $nodeStep = ['kind' => 'node', 'name' => $nodeName, 'state' => 'ready'];
            // @phpstan-ignore if.alwaysTrue
            if ($isV3) {
                array_unshift($steps, $nodeStep);
            } else {
                $steps[] = $nodeStep;
            }

            $state = [
                'version' => $version, 'stage' => 'ready', 'owner' => $actorId,
                'oldIp' => $old, 'newIp' => $new, 'serverId' => $serverId,
                'node' => $node, 'inventory' => $inventory, 'peers' => $peers,
                'steps' => $steps,
            ];
            // @phpstan-ignore if.alwaysTrue
            if ($isV3) {
                $state['cloudActionId'] = (int) $row->action_id;
            }
            $updated = DB::table(self::TABLE)->where('id', $row->id)
                ->where('status', 'awaiting_coordination')
                ->where('active_server_id', $serverId)
                ->update(['coordination_state' => self::encode($state), 'updated_at' => now()]);
            if ($updated !== 1) {
                throw new RuntimeException('Coordination plan changed while saving.');
            }

            return $this->status($actorId, $serverId)
                ?? throw new RuntimeException('Coordination plan was not saved.');
        });
    }

    /** One explicit operator-confirmed, non-repeatable provider mutation. */
    public function executeNext(
        int $actorId,
        int $serverId,
        int $index,
        ?int $expectedOperationId = null,
        ?int $expectedVersion = null,
    ): void {
        $this->access->handle($actorId);
        $this->assertEnabled();

        $this->lock($serverId, function () use ($actorId, $serverId, $index, $expectedOperationId, $expectedVersion): void {
            $this->access->handle($actorId);
            [$row, $state] = $this->load($serverId, $actorId);
            $this->assertExpectedOperation($row, $state, $expectedOperationId, $expectedVersion);
            if (! in_array($state['stage'], ['ready', 'applying'], true)
                || $this->next($state) !== $index || ($state['steps'][$index]['state'] ?? null) !== 'ready') {
                throw new RuntimeException('This coordination confirmation was already used or is not next.');
            }
            $kind = $state['steps'][$index]['kind'];
            if ($kind !== 'dns' && ! ($kind === 'node'
                && (($state['version'] === 2 && $index === count($state['steps']) - 1)
                    || ($state['version'] === 3 && $index === 0)))) {
                throw new RuntimeException('This operation requires manual review; unsupported step.');
            }
            // The Cloud action is already complete for v3. Only the providers
            // receiving writes now (Remnawave and Cloudflare) gate continuation.
            if ($state['version'] >= 2 && ! $this->enabled()) {
                throw new RuntimeException('Cloud DNS/Node coordination writes are disabled.');
            }
            $this->assertCloudAndInventory($actorId, $serverId, $state);
            $this->assertCurrentStep($actorId, $state, $index);
            // Checkpoint BEFORE sending any external write. Even if PHP exits
            // or an upstream timeout occurs, the step cannot be sent again.
            $state['stage'] = 'applying';
            $state['steps'][$index]['state'] = 'uncertain';
            $this->save((int) $row->id, $state);

            try {
                $step = $state['steps'][$index];
                if ($kind === 'node') {
                    $this->nodes->updateReplacementAddress(
                        $actorId,
                        $state['node'],
                        $state['newIp'],
                        addressOnly: $state['version'] === 3,
                        managementEndpointOnly: $state['version'] === 3,
                    );
                } else {
                    $this->dns->changeA($actorId, $step['zoneId'], $step['zone'],
                        $step['record'], $state['newIp'], $step['record']['proxied'],
                        requireUniqueHostname: true);
                }
                $this->assertStepAtNewIp($actorId, $state, $index);
                $this->completeStep($row->id, $state, $index);
            } catch (Throwable) {
                // No replay, even on a seemingly definite provider error:
                // the durable state remains uncertain until GET reconciliation.
                throw new RuntimeException('Provider outcome requires manual GET reconciliation; do not repeat.');
            }
        });
    }

    /** Continue the explicitly confirmed plan, without replaying uncertain steps. */
    public function continueDns(
        int $actorId,
        int $serverId,
        ?int $expectedOperationId = null,
        ?int $expectedVersion = null,
    ): void {
        $this->access->handle($actorId);
        $this->assertEnabled();
        $row = $this->active($serverId);
        if ((int) $row->actor_user_id !== $actorId
            || ($expectedOperationId !== null && (int) $row->id !== $expectedOperationId)) {
            throw new RuntimeException('Operation belongs to another actor or has changed.');
        }
        if ($row->coordination_state === null) {
            throw new RuntimeException('Prepare and review the coordination plan before execution.');
        }
        [$row, $state] = $this->load($serverId, $actorId);
        $this->assertExpectedOperation($row, $state, $expectedOperationId, $expectedVersion);
        if ($state['stage'] === 'awaiting_client_test' && $this->next($state) === null) {
            return;
        }
        if (! in_array($state['stage'], ['ready', 'applying'], true)) {
            throw new RuntimeException('Prepare and review the coordination plan before execution.');
        }
        while (($index = $this->next($state)) !== null && $state['steps'][$index]['state'] === 'ready') {
            $this->executeNext($actorId, $serverId, $index, $expectedOperationId, $expectedVersion);
            [$row, $state] = $this->load($serverId, $actorId);
            $this->assertExpectedOperation($row, $state, $expectedOperationId, $expectedVersion);
        }
    }

    /** Read-only provider reconciliation; may update only the local journal. */
    public function reconcile(
        int $actorId,
        int $serverId,
        ?int $expectedOperationId = null,
        ?int $expectedVersion = null,
    ): void {
        $this->access->handle($actorId);
        $this->assertReadEnabled();

        $this->lock($serverId, function () use ($actorId, $serverId, $expectedOperationId, $expectedVersion): void {
            $this->access->handle($actorId);
            [$row, $state] = $this->load($serverId, $actorId);
            $this->assertExpectedOperation($row, $state, $expectedOperationId, $expectedVersion);
            $index = $this->next($state);
            if ($state['stage'] !== 'applying' || $index === null
                || ($state['steps'][$index]['state'] ?? null) !== 'uncertain') {
                throw new RuntimeException('No ambiguous step is awaiting GET reconciliation.');
            }

            if ($state['version'] >= 2) {
                $this->assertCloudAndInventory($actorId, $serverId, $state, reconciling: true);
                foreach (array_keys($state['steps']) as $previous) {
                    if ($previous >= $index) {
                        break;
                    }
                    $this->assertStepAtNewIp($actorId, $state, $previous);
                }
            } else {
                $this->assertCloud($actorId, $serverId, $state);
            }
            $this->assertStepAtNewIp($actorId, $state, $index);
            $this->completeStep($row->id, $state, $index);
        });
    }

    /**
     * Verify a v3 coordination that the operator already applied manually.
     * This path is GET-only: it never sends a Node or DNS mutation.
     */
    public function verifyManuallyApplied(
        int $actorId,
        int $serverId,
        ?int $expectedOperationId = null,
        ?int $expectedVersion = null,
    ): void {
        $this->access->handle($actorId);
        $this->assertReadEnabled();

        $this->lock($serverId, function () use ($actorId, $serverId, $expectedOperationId, $expectedVersion): void {
            $this->access->handle($actorId);
            [$row, $state] = $this->load($serverId, $actorId);
            $this->assertExpectedOperation($row, $state, $expectedOperationId, $expectedVersion);

            if ($state['version'] !== 3 || $state['stage'] !== 'ready'
                || array_filter($state['steps'], static fn (array $step): bool => $step['state'] !== 'ready') !== []) {
                throw new RuntimeException('Only a fresh, untouched v3 plan can be manually verified.');
            }

            // Verify Cloud, the pinned Node UUID, every exact DNS record,
            // related Host inventory and peer collisions before changing only
            // the local journal checkpoint.
            $this->assertCloudAndInventory($actorId, $serverId, $state, manuallyApplied: true);

            foreach ($state['steps'] as &$step) {
                $step['state'] = 'verified';
            }
            unset($step);

            $state['stage'] = 'awaiting_client_test';
            $state['manualVerification'] = [
                'actorId' => $actorId,
                'verifiedAt' => now()->toIso8601String(),
            ];
            $this->save((int) $row->id, $state);
        });
    }

    /**
     * An independent human must test real client connectivity. A green Node
     * flag alone is not considered proof; all endpoints are re-read first.
     */
    public function acceptClientTest(
        int $actorId,
        int $serverId,
        ?int $expectedOperationId = null,
        ?int $expectedVersion = null,
    ): void {
        $this->access->handle($actorId);
        $this->assertReadEnabled();

        $this->lock($serverId, function () use ($actorId, $serverId, $expectedOperationId, $expectedVersion): void {
            $this->access->handle($actorId);
            [$row, $state] = $this->load($serverId, $actorId);
            $this->assertExpectedOperation($row, $state, $expectedOperationId, $expectedVersion);
            if ($state['stage'] !== 'awaiting_client_test' || $this->next($state) !== null) {
                throw new RuntimeException('Coordination still has unverified steps.');
            }
            $this->assertCloudAndInventory($actorId, $serverId, $state);
            if ($state['version'] === 3) {
                $node = $this->nodes->managementEndpointSnapshot($actorId, $state['node']['uuid']);
                if (self::nodeIdentity($node) !== self::nodeIdentity($this->expectedNode($state))) {
                    throw new RuntimeException('Node management IP or port changed; client test cannot be accepted.');
                }
            } else {
                $node = $this->nodes->replacementSnapshot($actorId, $state['node']['uuid']);
                if ($node['disabled'] || ! $node['connected']
                    || self::legacyNodeIdentity($node) !== self::legacyNodeIdentity($this->expectedNode($state))) {
                    throw new RuntimeException('Node is disconnected or changed; client test cannot be accepted.');
                }
            }
            foreach (array_keys($state['steps']) as $index) {
                $this->assertStepAtNewIp($actorId, $state, $index);
            }
            $state['stage'] = 'completed';
            $state['clientTestAcceptedBy'] = $actorId;
            $state['clientTestAcceptedAt'] = now()->toIso8601String();
            $this->save((int) $row->id, $state);

            // Release only after a human confirms actual client use and
            // every provider endpoint passes its independent GET.
            DB::table(self::TABLE)->where('id', $row->id)
                ->where('status', 'awaiting_coordination')
                ->where('active_server_id', $serverId)
                ->update([
                    'status' => 'completed', 'active_server_id' => null, 'updated_at' => now(),
                ]);
        });
    }

    /** @param array<string,mixed> $state */
    private function assertCloudAndInventory(
        int $actorId,
        int $serverId,
        array $state,
        bool $reconciling = false,
        bool $manuallyApplied = false,
    ): void {
        $this->assertCloud($actorId, $serverId, $state);
        if ($state['version'] === 3) {
            $node = $this->nodes->managementEndpointSnapshot($actorId, $state['node']['uuid']);
            $currentIdentity = self::nodeIdentity($node);
            $expectedIdentity = self::nodeIdentity($this->expectedNode($state, $reconciling, $manuallyApplied));
            $changedFields = [];
            foreach ($expectedIdentity as $field => $expectedValue) {
                if (! array_key_exists($field, $currentIdentity) || $currentIdentity[$field] !== $expectedValue) {
                    $changedFields[] = $field;
                }
            }
            foreach (array_keys($currentIdentity) as $field) {
                if (! array_key_exists($field, $expectedIdentity)) {
                    $changedFields[] = $field;
                }
            }
            if ($changedFields !== []) {
                sort($changedFields, SORT_STRING);
                throw new RuntimeException('Node identity changed during coordination: '.implode(',', $changedFields));
            }
        } else {
            $node = $this->nodes->replacementSnapshot($actorId, $state['node']['uuid']);
            if (self::legacyNodeIdentity($node)
                !== self::legacyNodeIdentity($this->expectedNode($state, $reconciling, $manuallyApplied))) {
                throw new RuntimeException('Node identity changed during coordination.');
            }
        }
        if ($state['version'] >= 2) {
            $dnsSteps = [];
            $verifiedDnsIds = [];
            $next = $this->next($state);
            foreach ($state['steps'] as $index => $step) {
                if ($step['kind'] !== 'dns') {
                    continue;
                }
                $dnsSteps[] = $step['record']['id'];
                if ($step['state'] === 'verified'
                    || ($reconciling && $index === $next && $step['state'] === 'uncertain')
                    || $manuallyApplied) {
                    $verifiedDnsIds[] = $step['record']['id'];
                }
                if ($step['state'] === 'verified' || $manuallyApplied) {
                    $this->assertStepAtNewIp($actorId, $state, $index);
                } elseif ($state['version'] === 3 && $step['state'] === 'ready') {
                    // In the Node-first path validate the approved DNS targets
                    // before moving the Node, not only before their own PATCH.
                    $this->assertCurrentStep($actorId, $state, $index);
                }
            }
            $this->dns->assertOnlyIpReferences($actorId, $state['oldIp'], $dnsSteps);
            $this->dns->assertOnlyIpReferences($actorId, $state['newIp'], $verifiedDnsIds);

            $inventory = $this->hosts->replacementInventory($actorId);
            if ($state['version'] === 3) {
                $endpoints = array_map('strtolower', [
                    $state['node']['address'], $state['oldIp'], $state['newIp'],
                    ...array_column(array_filter($state['steps'], static fn (array $step): bool => $step['kind'] === 'dns'), 'name'),
                ]);
                $related = static fn (array $items): array => array_values(array_filter(
                    $items,
                    static fn (array $host): bool => in_array($state['node']['uuid'], $host['nodes'], true)
                        || in_array(strtolower($host['address']), $endpoints, true),
                ));
                $inventoryChanged = $related($inventory) !== $related($state['inventory']);
            } else {
                $inventoryChanged = $inventory !== $state['inventory'];
            }
            if ($inventoryChanged) {
                throw new RuntimeException('Related Host inventory changed during coordination.');
            }
            // The managed DNS checks above already reject every unowned
            // old/new IP record. Compare peers with those exact target names
            // and literal IPs; unrelated hostnames need no individual lookup.
            $targetNames = array_map('strtolower', array_column(array_filter(
                $state['steps'],
                static fn (array $step): bool => $step['kind'] === 'dns',
            ), 'name'));
            foreach ($this->nodes->managementEndpoints($actorId) as $peer) {
                if ($peer['uuid'] === $state['node']['uuid']) {
                    continue;
                }
                if (in_array($peer['address'], [$state['oldIp'], $state['newIp']], true)
                    || in_array(strtolower($peer['address']), $targetNames, true)
                    || strcasecmp($peer['address'], $state['node']['address']) === 0) {
                    throw new RuntimeException('A peer Node shares this Cloud endpoint.');
                }
            }

            return;
        }
        // Unrelated Hosts can change without interrupting the selected Node.
        $relevant = static fn (array $items): array => array_values(array_filter(
            $items,
            static fn (array $host): bool => in_array($state['node']['uuid'], $host['nodes'], true)
                || strtolower($host['address']) === strtolower($state['node']['address']),
        ));
        if ($relevant($this->hosts->replacementInventory($actorId)) !== $relevant($state['inventory'])) {
            throw new RuntimeException('Related Host assignments changed.');
        }
        foreach ($this->nodes->replacementAddresses($actorId) as $peer) {
            if ($peer['uuid'] !== $state['node']['uuid']
                && in_array($peer['address'], [$state['node']['address'], $state['oldIp'], $state['newIp']], true)) {
                throw new RuntimeException('A peer Node shares this Cloud endpoint.');
            }
        }
    }

    /** @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    private function expectedNode(array $state, bool $reconciling = false, bool $manuallyApplied = false): array
    {
        $node = $state['node'];
        if ($state['version'] >= 2) {
            foreach ($state['steps'] as $step) {
                if ($step['kind'] === 'node' && ($step['state'] === 'verified'
                    || ($reconciling && $step['state'] === 'uncertain') || $manuallyApplied)) {
                    $node['address'] = $state['newIp'];
                }
            }
        }

        return $node;
    }

    /** @param array<string,mixed> $state */
    private function assertCloud(int $actorId, int $serverId, array $state): void
    {
        $detail = $this->cloud->detail($actorId, $serverId);
        if ($detail['ipv4'] !== $state['newIp']
            || ! self::publicIp($detail['ipv4'])
            || $this->changes->status($actorId, $serverId)['status'] !== 'awaiting_coordination') {
            throw new RuntimeException('Cloud IPv4 or operation status changed.');
        }
        // The confirmed journal freezes the exact Node UUID and management
        // endpoint. During staged coordination its address may temporarily be
        // neither the old nor the new Cloud IPv4, so rediscovery would be wrong.
    }

    /** @param array<string,mixed> $state */
    private function assertCurrentStep(int $actorId, array $state, int $index): void
    {
        $step = $state['steps'][$index];
        if ($state['version'] >= 2 && $step['kind'] === 'node') {
            // assertCloudAndInventory already verified the selected Node endpoint.
            return;
        }
        if ($step['kind'] !== 'dns') {
            throw new RuntimeException('Only managed DNS A records may be coordinated.');
        }
        $current = $this->dns->oneUniqueA($actorId, $step['zoneId'], $step['zone'], $step['record']['id']);
        if ($current !== $step['record']) {
            throw new RuntimeException('DNS record changed since the confirmed preview.');
        }
    }

    /** @param array<string,mixed> $state */
    private function assertStepAtNewIp(int $actorId, array $state, int $index): void
    {
        $step = $state['steps'][$index];
        if ($state['version'] >= 2 && $step['kind'] === 'node') {
            $expected = $state['node'];
            $expected['address'] = $state['newIp'];
            if ($state['version'] === 3) {
                $node = $this->nodes->managementEndpointSnapshot($actorId, $state['node']['uuid']);
                $verified = self::nodeIdentity($node) === self::nodeIdentity($expected);
            } else {
                $node = $this->nodes->replacementSnapshot($actorId, $state['node']['uuid']);
                $verified = self::legacyNodeIdentity($node) === self::legacyNodeIdentity($expected);
            }
            if (! $verified) {
                throw new RuntimeException('Node address update has not been verified.');
            }

            return;
        }
        if ($step['kind'] !== 'dns') {
            throw new RuntimeException('Only managed DNS A records may be coordinated.');
        }
        $current = $this->dns->oneUniqueA($actorId, $step['zoneId'], $step['zone'], $step['record']['id']);
        if ($current['name'] !== $step['record']['name']
            || $current['content'] !== $state['newIp']
            || $current['proxied'] !== $step['record']['proxied']) {
            throw new RuntimeException('DNS update has not been verified.');
        }
    }

    /** @param array<string,mixed> $state */
    private function completeStep(int $rowId, array $state, int $index): void
    {
        $state['steps'][$index]['state'] = 'verified';
        $state['stage'] = $this->next($state) === null ? 'awaiting_client_test' : 'applying';
        $this->save($rowId, $state);
    }

    /** @param array<string,mixed> $state */
    private function next(array $state): ?int
    {
        foreach ($state['steps'] as $index => $step) {
            if ($step['state'] !== 'verified') {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $state
     * @return array{uuid:string,address:string,port:int}
     */
    private static function nodeIdentity(array $state): array
    {
        // ARI-03 coordinates only the selected management endpoint.
        // Name, status and Node configuration are intentionally not identity.
        $uuid = $state['uuid'] ?? null;
        $address = $state['address'] ?? null;
        $port = $state['port'] ?? null;
        if (! is_string($uuid) || ! is_string($address) || ! is_int($port)) {
            throw new RuntimeException('Node management endpoint identity is incomplete.');
        }

        return ['uuid' => strtolower($uuid), 'address' => $address, 'port' => $port];
    }

    /**
     * @phpstan-assert-if-true array{name:string,disabled:bool,profileUuid:string,inboundUuids:array<array-key,mixed>,...} $node
     */
    private static function hasLegacyNodeSnapshot(array $node): bool
    {
        return is_string($node['name'] ?? null)
            && is_bool($node['disabled'] ?? null)
            && is_string($node['profileUuid'] ?? null)
            && is_array($node['inboundUuids'] ?? null);
    }

    /**
     * @param  array<string,mixed>  $state
     * @return array<string,mixed>
     */
    private static function legacyNodeIdentity(array $state): array
    {
        return array_intersect_key($state, array_flip([
            'uuid', 'name', 'address', 'port', 'disabled', 'profileUuid', 'inboundUuids',
        ]));
    }

    private static function isAutomaticVersion(int $version): bool
    {
        return $version === 3;
    }

    private function assertEnabled(): void
    {
        if (! $this->enabled(legacy: true)) {
            throw new RuntimeException('Cloud coordination writes are disabled in this environment.');
        }
    }

    private function assertReadEnabled(): void
    {
        if (! $this->readEnabled()) {
            throw new RuntimeException('Cloud coordination reads are unavailable in this environment.');
        }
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

    /** @param array<string,mixed> $state */
    private function assertExpectedOperation(
        object $row,
        array $state,
        ?int $expectedOperationId,
        ?int $expectedVersion,
    ): void {
        if (($expectedOperationId !== null && (int) $row->id !== $expectedOperationId)
            || ($expectedVersion !== null && $state['version'] !== $expectedVersion)) {
            throw new RuntimeException('This confirmation belongs to another operation or version.');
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
            || ($state['version'] === 3 && (! is_int($state['cloudActionId'] ?? null)
                || $state['cloudActionId'] < 1 || $state['cloudActionId'] !== (int) $row->action_id))) {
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
        if (! is_array($state) || ! in_array($state['version'] ?? null, [1, 2, 3], true)
            || ! is_array($state['steps'] ?? null) || ! is_array($state['node'] ?? null)
            || ! is_array($state['inventory'] ?? null) || ! is_array($state['peers'] ?? null)
            || ! is_string($state['stage'] ?? null)) {
            throw new RuntimeException('Coordination checkpoint is invalid.');
        }

        if ($state['version'] >= 2) {
            $kinds = array_column($state['steps'], 'kind');
            if (count($kinds) < 2 || count($kinds) > 11
                || $kinds !== ($state['version'] === 3
                    ? ['node', ...array_fill(0, count($kinds) - 1, 'dns')]
                    : [...array_fill(0, count($kinds) - 1, 'dns'), 'node'])) {
                throw new RuntimeException('Coordination checkpoint has invalid Node/DNS steps.');
            }
        }

        return $state;
    }

    /** @param array<string,mixed> $state */
    private function save(int $rowId, array $state): void
    {
        DB::table(self::TABLE)->where('id', $rowId)->update([
            'coordination_state' => self::encode($state), 'updated_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $state */
    private static function encode(array $state): string
    {
        return json_encode($state, JSON_THROW_ON_ERROR);
    }

    private static function publicIp(mixed $ip): bool
    {
        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === $ip
            && (int) explode('.', $ip)[0] < 224;
    }

    /** @template T
     * @param  callable():T  $callback
     * @return T
     */
    private function lock(int $serverId, callable $callback): mixed
    {
        return Cache::lock('arianet:ipv4:'.$serverId, 300)->block(2, $callback);
    }
}
