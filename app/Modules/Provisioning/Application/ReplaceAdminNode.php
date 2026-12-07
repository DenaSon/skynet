<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Support\CriticalOperationLog;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * NW-05: replace the VPS behind an existing Remnawave Node.
 *
 * The Node UUID, profile, inbounds and Host objects are preserved. The Node
 * management address becomes the new public IPv4; Host domains stay unchanged.
 */
final readonly class ReplaceAdminNode
{
    public function __construct(
        private AssertCatalogManagementAccess $access,
        private ManageNodeInstallation $installations,
        private ManageAdminNodes $nodes,
        private ManageAdminHosts $hosts,
        private ManageCloudflareDns $dns,
        private PurchaseAdminArianetCloud $purchases,
    ) {}

    /** @return array<string,mixed> */
    public function preview(int $actorId, string $identifier): array
    {
        $setup = $this->installations->context($actorId, $identifier);
        $target = $setup['replacement'] ?? null;
        if (! is_array($target) || ! is_string($target['uuid'] ?? null)) {
            throw new RuntimeException('This installation is not a Node replacement.');
        }

        $newIp = $setup['ip'] ?? null;
        if (! is_string($newIp)) {
            throw new RuntimeException('The new server IP is invalid.');
        }
        if (isset($setup['cloudPurchaseId'])) {
            $this->purchases->assertReadyTarget($actorId, $setup['cloudPurchaseId'], $newIp);
        }

        return $this->previewTarget($actorId, $target, $newIp);
    }

    /** @return array{uuid:string,address:string,ip:string} */
    public function currentIpv4(int $actorId, string $uuid): array
    {
        $node = $this->nodes->replacementSnapshot($actorId, $uuid);
        $ip = $node['address'];
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            $dns = $this->dns->replacementRecord($actorId, $ip);
            if ($dns['record']['proxied'] !== false) {
                throw new RuntimeException('Node management DNS is not DNS Only.');
            }
            $ip = $dns['record']['content'];
        }

        return ['uuid' => $node['uuid'], 'address' => $node['address'], 'ip' => $ip];
    }

    /**
     * Reuse the same read-only full inventory audit before a Cloud handoff
     * and after the existing installer reports running.
     *
     * @param  array<string,mixed>  $target
     * @return array<string,mixed>
     */
    public function previewTarget(int $actorId, array $target, string $newIp): array
    {
        return $this->previewAddressTargets($actorId, $target, $newIp);
    }

    /** @param array<string,mixed> $target
     * @return array<string,mixed>
     */
    private function previewAddressTargets(int $actorId, array $target, string $newIp): array
    {
        $current = $this->nodes->replacementSnapshot($actorId, $target['uuid']);
        if ($current['port'] !== 2222) {
            throw new RuntimeException('This replacement flow supports Nodes using the current fixed management port 2222 only.');
        }
        $this->nodes->validateRegistrationIdentity($actorId, $current['name'], $newIp);

        $nodeAddressIsIp = filter_var($current['address'], FILTER_VALIDATE_IP) !== false;
        $nodeDns = null;
        if ($nodeAddressIsIp) {
            $oldIp = $current['address'];
        } else {
            $nodeDns = $this->dns->replacementRecord($actorId, $current['address']);
            $oldIp = $nodeDns['record']['content'];
            if ($nodeDns['record']['proxied'] !== false) {
                throw new RuntimeException('The Node management hostname must remain DNS Only on port 2222.');
            }
        }
        if ($newIp === $oldIp) {
            throw new RuntimeException('The new server IP is the same as the current server IP.');
        }

        $nodeAddresses = $this->nodes->replacementAddresses($actorId);
        $peerManagementAddresses = [];
        $peerManagementIps = [];
        $peerManagementDnsAddresses = [];
        $groupDns = $nodeDns === null ? [] : [strtolower($current['address']) => $nodeDns];
        foreach ($nodeAddresses as $peerNode) {
            if ($peerNode['uuid'] === $current['uuid']) {
                continue;
            }

            $peerAddress = strtolower($peerNode['address']);
            $peerManagementAddresses[$peerAddress] = true;

            if (filter_var($peerNode['address'], FILTER_VALIDATE_IP) !== false) {
                $peerManagementIps[$peerNode['address']] = true;

                continue;
            }

            $peerManagementDnsAddresses[$peerAddress] = $peerNode['address'];
        }

        foreach ($peerManagementDnsAddresses as $peerAddress) {
            try {
                $peerDns = $this->dns->replacementRecord($actorId, $peerAddress);
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    'A peer Node management hostname cannot be verified; manual review required.',
                    0,
                    $exception,
                );
            }

            $peerManagementIps[$peerDns['record']['content']] = true;
        }

        if (isset($peerManagementIps[$oldIp])) {
            throw new RuntimeException('The current Node IP is also assigned to another Node; manual review required.');
        }
        if (isset($peerManagementIps[$newIp])) {
            throw new RuntimeException('The replacement IP is already assigned to another Node; choose an unused public IP.');
        }

        $groupIds = [$current['uuid']];
        $hostInventory = $this->hosts->replacementInventory($actorId);
        /** @var list<array<string,mixed>> $assignedHosts */
        $assignedHosts = [];
        /** @var array<string,array{zoneId:string,zone:string,record:array<string,mixed>}> $inferredDns */
        $inferredDns = [];

        foreach ($hostInventory as $host) {
            $related = array_intersect($groupIds, $host['nodes']) !== [];
            if ($related) {
                $assignedHosts[] = [...$host, 'association' => 'node_membership'];

                continue;
            }

            // Legacy Hosts may have an empty nodes[] relation. A Host whose exact
            // address is another Node's management endpoint belongs to that peer,
            // even when shared Profile/Inbound values make it look like a candidate.
            if ($host['nodes'] !== []) {
                continue;
            }
            if (isset($peerManagementAddresses[strtolower($host['address'])])) {
                continue;
            }

            $profileMatches = $host['profileUuid'] === $current['profileUuid'];
            $inboundMatches = in_array($host['inboundUuid'], $current['inboundUuids'], true);
            $profileConflicts = is_string($host['profileUuid']) && ! $profileMatches;
            $inboundConflicts = is_string($host['inboundUuid']) && ! $inboundMatches;

            if ($profileConflicts || $inboundConflicts) {
                continue;
            }

            if (! $profileMatches || ! $inboundMatches) {
                throw new RuntimeException('A Host with empty Node membership has incomplete association evidence; manual review required.');
            }

            if (filter_var($host['address'], FILTER_VALIDATE_IP) !== false) {
                if (isset($peerManagementIps[$host['address']])) {
                    continue;
                }
                if ($host['address'] !== $oldIp) {
                    throw new RuntimeException('A Host with empty Node membership does not match the current server IP; manual review required.');
                }

                $assignedHosts[] = [...$host, 'association' => 'inbound_address'];

                continue;
            }

            try {
                $resolved = strtolower($host['address']) === strtolower($current['address']) && $nodeDns !== null
                    ? $nodeDns
                    : $this->dns->replacementRecord($actorId, $host['address']);
            } catch (Throwable $exception) {
                throw new RuntimeException(
                    'A Host with empty Node membership has an ambiguous address; manual review required.',
                    0,
                    $exception,
                );
            }

            if (isset($peerManagementIps[$resolved['record']['content']])) {
                continue;
            }

            if ($resolved['record']['content'] !== $oldIp) {
                throw new RuntimeException('A Host with empty Node membership does not resolve to the current server IP; manual review required.');
            }

            $inferredDns[strtolower($host['address'])] = $resolved;
            $assignedHosts[] = [...$host, 'association' => 'inbound_address'];
        }

        usort($assignedHosts, static fn (array $a, array $b): int => strcmp($a['uuid'], $b['uuid']));

        $hostnames = [];
        $directHosts = [];
        foreach ($assignedHosts as $host) {
            if (array_diff($host['nodes'], $groupIds) !== []) {
                throw new RuntimeException('A Host is shared with another Node. Resolve shared Host membership before replacement.');
            }
            if (filter_var($host['address'], FILTER_VALIDATE_IP) !== false) {
                if ($host['address'] !== $oldIp) {
                    throw new RuntimeException('A direct-IP Host does not match the current Node IP; manual review required.');
                }
                $directHosts[] = $host;

                continue;
            }
            $hostnames[strtolower($host['address'])] = true;
        }

        foreach (array_keys($groupDns) as $hostname) {
            $hostnames[$hostname] = true;
        }

        if (count($hostnames) > 10 || count($directHosts) > 10) {
            throw new RuntimeException('The Node has too many Host addresses for a bounded replacement.');
        }

        // A hostname used by a Host outside this Node is shared even when the
        // provider's nodes[] membership is incomplete. Never redirect it silently.
        $targetHostIds = array_fill_keys(array_column($assignedHosts, 'uuid'), true);
        $targetHostnames = array_fill_keys(array_map('strtolower', array_keys($hostnames)), true);
        foreach ($nodeAddresses as $peerNode) {
            if (in_array($peerNode['uuid'], $groupIds, true)) {
                continue;
            }

            if (isset($targetHostnames[strtolower($peerNode['address'])])) {
                throw new RuntimeException('A hostname being transferred is also used as another Node management address; manual review required.');
            }
        }
        foreach ($hostInventory as $host) {
            if (isset($targetHostnames[strtolower($host['address'])]) && ! isset($targetHostIds[$host['uuid']])) {
                throw new RuntimeException('A Node/Host hostname is also used by another or unassigned Host; manual review required.');
            }
            if ($host['address'] === $oldIp && ! isset($targetHostIds[$host['uuid']])) {
                throw new RuntimeException('Another Host uses the current server IP outside this Node; manual review required.');
            }
        }

        $dnsRecords = [];
        $names = array_keys($hostnames);
        sort($names, SORT_STRING);
        foreach ($names as $hostname) {
            $resolved = $groupDns[$hostname] ?? $inferredDns[$hostname] ?? $this->dns->replacementRecord($actorId, $hostname);
            $record = $resolved['record'];
            if ($record['content'] !== $oldIp) {
                throw new RuntimeException('A Node/Host DNS record does not point to the current server IP.');
            }
            $dnsRecords[] = [
                'hostname' => $hostname,
                'zoneId' => $resolved['zoneId'],
                'zone' => $resolved['zone'],
                'record' => $record,
            ];
        }

        $hostRows = array_map(static fn (array $host): array => [
            'uuid' => $host['uuid'],
            'remark' => $host['remark'],
            'address' => $host['address'],
            'port' => $host['port'],
            'disabled' => $host['disabled'],
            'profileUuid' => $host['profileUuid'],
            'inboundUuid' => $host['inboundUuid'],
            'nodes' => $host['nodes'],
            'association' => $host['association'],
        ], $assignedHosts);

        $directHostRows = array_map(static fn (array $host): array => [
            'uuid' => $host['uuid'],
            'remark' => $host['remark'],
            'address' => $host['address'],
            'port' => $host['port'],
            'disabled' => $host['disabled'],
            'profileUuid' => $host['profileUuid'],
            'inboundUuid' => $host['inboundUuid'],
            'nodes' => $host['nodes'],
            'association' => $host['association'],
        ], $directHosts);

        return [
            'node' => $current,
            'oldIp' => $oldIp,
            'newIp' => $newIp,
            'nodeAddressMode' => $nodeAddressIsIp ? 'ip' : 'domain',
            // Bind the new policy to confirmation; pre-release previews cannot authorize this PATCH.
            'nodeAddressTarget' => $newIp,
            'dnsRecords' => $dnsRecords,
            'hosts' => $hostRows,
            'hostInventory' => $hostInventory,
            'directHosts' => $directHostRows,
        ];
    }

    /**
     * Execute the confirmed address changes once. Only active execution holds
     * the short per-address mutexes; historical Cloud journals never block NW-05.
     *
     * @param  array<string,mixed>  $expected
     */
    public function apply(int $actorId, string $identifier, array $expected): void
    {
        $this->applyTransfer($actorId, $identifier, $expected);
    }

    /**
     * Internal ready-address entry: the caller provides a fresh, authorized
     * destination proof under the existing execution mutexes, not an installer.
     *
     * @param  array<string,mixed>  $expected
     * @param  Closure():array<string,mixed>  $readyPreview
     * @return array<string,mixed>
     */
    public function applyReadyAddress(int $actorId, string $identifier, array $expected, Closure $readyPreview): array
    {
        $this->applyTransfer($actorId, $identifier, $expected, $readyPreview);

        return $this->progress($actorId, $identifier);
    }

    /**
     * @param  array<string,mixed>  $expected
     * @param  (Closure():array<string,mixed>)|null  $readyPreview
     */
    private function applyTransfer(int $actorId, string $identifier, array $expected, ?Closure $readyPreview = null): void
    {
        $this->access->handle($actorId);
        $this->key($identifier);
        Cache::lock('nw05:replace:'.$identifier, 300)->block(2, function () use ($actorId, $identifier, $expected, $readyPreview): void {
            if (Cache::has($this->key($identifier))) {
                throw new RuntimeException('Replacement already started; reconcile its status instead of applying again.');
            }
            $oldIp = $expected['oldIp'] ?? null;
            $newIp = $expected['newIp'] ?? null;
            if (! is_string($oldIp) || ! is_string($newIp)
                || filter_var($oldIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                || filter_var($newIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false || $oldIp === $newIp) {
                throw new NodeReplacementPreflightFailed('Replacement inventory changed after confirmation; review it again.');
            }

            $ips = [$oldIp, $newIp];
            sort($ips, SORT_STRING);
            Cache::lock(ManageAdminArianetOperations::hostLock($ips[0]), 300)->block(2, function () use ($ips, $actorId, $identifier, $expected, $readyPreview): void {
                Cache::lock(ManageAdminArianetOperations::hostLock($ips[1]), 300)->block(2, function () use ($actorId, $identifier, $expected, $readyPreview): void {
                    $this->transfer($actorId, $identifier, $expected, $readyPreview);
                });
            });
        });
    }

    /**
     * @param  array<string,mixed>  $expected
     * @param  (Closure():array<string,mixed>)|null  $readyPreview
     */
    private function transfer(int $actorId, string $identifier, array $expected, ?Closure $readyPreview): void
    {
        try {
            $current = $readyPreview === null ? $this->preview($actorId, $identifier) : $readyPreview();
            if (config('services.remnawave.writes_enabled') !== true
                || ($current['dnsRecords'] !== [] && config('services.cloudflare.dns_writes_enabled') !== true)) {
                throw new RuntimeException('Required provider write gates are disabled.');
            }
            // Only the approved targets are compared. Fresh preview already
            // checks existence, association and conflicts with other endpoints.
            if ($this->transferTargets($current) !== $this->transferTargets($expected)) {
                throw new RuntimeException('Replacement inventory changed after confirmation; review it again.');
            }
        } catch (Throwable $exception) {
            throw new NodeReplacementPreflightFailed($exception->getMessage(), 0, $exception);
        }

        $state = $this->transferState($actorId, $current);
        $this->save($identifier, $state);

        do {
            $state = $this->transferStep($actorId, $state, fn (array $next) => $this->save($identifier, $next));
        } while ($state['stage'] === 'applying');
        $this->closeCompleted($actorId, $identifier, $state);
    }

    /**
     * Shared transfer executor: claim the exact target before its PATCH, then
     * persist verification. A claimed target is never replayed after interruption.
     *
     * @param  array<string,mixed>  $state
     * @param  Closure(array<string,mixed>):void  $persist
     * @return array<string,mixed>
     */
    private function transferStep(int $actorId, array $state, Closure $persist): array
    {
        foreach (['dnsRecords', 'directHosts', 'nodeTargets'] as $collection) {
            foreach ($state[$collection] as $entry) {
                if (! in_array($entry['stage'], ['ready', 'verified'], true)) {
                    $state['stage'] = 'partial';
                    $persist($state);

                    return $state;
                }
            }
        }

        foreach (['dnsRecords' => 'dns_update', 'directHosts' => 'host_address', 'nodeTargets' => 'node_address'] as $collection => $stage) {
            foreach ($state[$collection] as $index => $entry) {
                if ($entry['stage'] === 'verified') {
                    continue;
                }
                $target = $collection === 'dnsRecords' ? $entry['record']['id'] : $entry['uuid'];
                $claim = function () use (&$state, $collection, $index, $persist): void {
                    $state[$collection][$index]['stage'] = 'uncertain';
                    if ($collection === 'nodeTargets') {
                        $state['nodeAddressStage'] = 'uncertain';
                    }
                    $persist($state);
                };
                try {
                    if ($collection === 'dnsRecords') {
                        $this->dns->changeA($actorId, $entry['zoneId'], $entry['zone'], $entry['record'],
                            $state['newIp'], $entry['record']['proxied'], beforeChange: $claim,
                            requireUniqueHostname: true, compareTargetOnly: true, reportFailure: false);
                    } elseif ($collection === 'directHosts') {
                        $this->hosts->updateReplacementAddress($actorId, $entry, $state['newIp'],
                            addressOnly: true, beforeChange: $claim);
                    } else {
                        if ($entry['targetAddress'] !== $entry['address']) {
                            $this->nodes->updateReplacementAddress($actorId, $entry, $entry['targetAddress'],
                                addressOnly: true, beforeChange: $claim);
                        }
                        if (count($state['nodeTargets']) > 1 && ! $this->verifiedNodeTarget($actorId, $entry, $state['newIp'])) {
                            throw new RuntimeException('Shared Node endpoint is not verified.');
                        }
                        app(NetworkIpRegistry::class)->capturePrimary('node_management', $entry['uuid'], $state['newIp'], $state['oldIp']);
                    }
                } catch (Throwable $exception) {
                    $state['stage'] = 'partial';
                    $persist($state);
                    CriticalOperationLog::failure('node_replacement', $stage, [], $exception, $target);

                    return $state;
                }

                $state[$collection][$index]['stage'] = 'verified';
                $persist($state);

                return $state;
            }
        }

        $state['nodeAddressStage'] = 'verified';
        $state['stage'] = 'completed';
        $persist($state);

        return $state;
    }

    /**
     * @param  array<string,mixed>  $current
     * @return array<string,mixed>
     */
    private function transferState(int $actorId, array $current): array
    {
        return [
            'simple' => true,
            'owner' => $actorId,
            'node' => $current['node'],
            'oldIp' => $current['oldIp'],
            'newIp' => $current['newIp'],
            'nodeAddressMode' => $current['nodeAddressMode'],
            'nodeAddressTarget' => $current['nodeAddressTarget'],
            'nodeAddressStage' => 'ready',
            'nodeTargets' => array_map(static fn (array $member): array => [
                ...$member,
                'targetAddress' => isset($current['nodes']) && filter_var($member['address'], FILTER_VALIDATE_IP) === false
                    ? $member['address'] : $current['newIp'],
                'stage' => 'ready',
            ], $current['nodes'] ?? [$current['node']]),
            'dnsRecords' => array_map(static fn (array $record): array => [...$record, 'stage' => 'ready'], $current['dnsRecords']),
            'directHosts' => array_map(static fn (array $host): array => [...$host, 'stage' => 'ready'], $current['directHosts']),
            'stage' => 'applying',
        ];
    }

    /**
     * Read-only recovery from the durable approved target snapshot, even after
     * the short replacement receipt expires. Never dispatch another PATCH.
     *
     * @param  array<string,mixed>  $expected
     * @return array<string,mixed>
     */
    public function reconcileReadyAddress(int $actorId, string $identifier, array $expected): array
    {
        $this->access->handle($actorId);
        $this->key($identifier);
        Cache::lock('nw05:replace:'.$identifier, 300)->block(2, function () use ($actorId, $identifier, $expected): void {
            $this->verifyTransfer($actorId, $identifier, $this->transferState($actorId, $expected));
        });

        return $this->progress($actorId, $identifier);
    }

    /**
     * @param  array<string,mixed>  $preview
     * @return array<string,mixed>
     */
    private function transferTargets(array $preview): array
    {
        return [
            'node' => self::targetFields($preview['node'] ?? [], ['uuid', 'address']),
            'nodes' => array_map(static fn (array $member): array => self::targetFields($member, ['uuid', 'address']), $preview['nodes'] ?? []),
            'oldIp' => $preview['oldIp'] ?? null,
            'newIp' => $preview['newIp'] ?? null,
            'nodeAddressTarget' => $preview['nodeAddressTarget'] ?? null,
            'addressScoped' => $preview['addressScoped'] ?? false,
            'managementIp' => $preview['managementIp'] ?? null,
            'dns' => array_map(static fn (array $entry): array => [
                'zoneId' => $entry['zoneId'],
                'hostname' => $entry['hostname'],
                'record' => self::targetFields($entry['record'], ['id', 'name', 'type', 'content', 'proxied']),
            ], $preview['dnsRecords'] ?? []),
            'directHosts' => array_map(static fn (array $host): array => self::targetFields($host, ['uuid', 'address']), $preview['directHosts'] ?? []),
        ];
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  list<string>  $keys
     * @return array<string,mixed>
     */
    private static function targetFields(array $row, array $keys): array
    {
        $fields = array_intersect_key($row, array_flip($keys));
        // Durable MySQL JSON checkpoints may reorder object keys.
        ksort($fields);

        return $fields;
    }

    /** @param array<string,mixed> $state */
    private function closeCompleted(int $actorId, string $identifier, array $state): void
    {
        if ($state['stage'] === 'completed' && Cache::get('nw02:last:'.$actorId) === $identifier) {
            try {
                $this->installations->closeRecent($actorId, $identifier);
            } catch (Throwable $exception) {
                Log::warning('NW-05 completed result bookmark cleanup failed', ['exception_type' => $exception::class]);
            }
        }
    }

    /** @return array<string,mixed> */
    public function progress(int $actorId, string $identifier): array
    {
        $this->access->handle($actorId);
        $stored = Cache::get($this->key($identifier));
        if ($stored === null) {
            return ['stage' => 'ready'];
        }
        $state = $this->state($actorId, $identifier);
        // A receipt must remain readable even when live panel telemetry is unavailable.
        try {
            $node = $this->nodes->replacementSnapshot($actorId, $state['node']['uuid']);
        } catch (Throwable) {
            $node = ['connected' => false, 'disabled' => false, 'name' => $state['node']['name'], 'address' => '—'];
        }

        return $this->progressResult($state, $node);
    }

    /**
     * @param  array<string,mixed>  $state
     * @param  array<string,mixed>  $node
     * @return array<string,mixed>
     */
    private function progressResult(array $state, array $node): array
    {
        return [
            'simple' => ($state['simple'] ?? false) === true,
            'stage' => $state['stage'],
            'connected' => $node['connected'],
            'disabled' => $node['disabled'],
            'oldIp' => $state['oldIp'],
            'newIp' => $state['newIp'],
            'nodeName' => $node['name'],
            'nodeAddress' => $node['address'],
            'nodeAddressStage' => $state['nodeAddressStage'],
            ...(count($state['nodeTargets'] ?? []) > 1 ? ['nodes' => array_map(static fn (array $member): array => [
                'uuid' => $member['uuid'], 'name' => $member['name'], 'stage' => $member['stage'],
            ], $state['nodeTargets'])] : []),
            'dnsRecords' => array_map(static fn (array $item): array => [
                'hostname' => $item['hostname'],
                'stage' => $item['stage'],
            ], $state['dnsRecords']),
            'directHosts' => array_map(static fn (array $item): array => [
                'remark' => $item['remark'],
                'stage' => $item['stage'],
            ], $state['directHosts']),
        ];
    }

    /** GET-only recovery; uncertain writes are never repeated automatically. */
    public function reconcile(int $actorId, string $identifier): void
    {
        $this->access->handle($actorId);
        $this->key($identifier);
        Cache::lock('nw05:replace:'.$identifier, 300)->block(2, function () use ($actorId, $identifier): void {
            $this->verifyTransfer($actorId, $identifier, $this->state($actorId, $identifier));
        });
    }

    /**
     * Read actual addresses only. Never retry a failed or uncertain write.
     *
     * @param  array<string,mixed>  $state
     */
    private function verifyTransfer(int $actorId, string $identifier, array $state): void
    {
        if (! in_array($state['stage'], ['partial', 'applying'], true)) {
            return;
        }

        foreach ($state['dnsRecords'] as $index => $entry) {
            try {
                $record = $this->dns->oneUniqueA($actorId, $entry['zoneId'], $entry['zone'], $entry['record']['id']);
                $verified = $record['name'] === $entry['hostname']
                    && $record['content'] === $state['newIp']
                    && $record['proxied'] === $entry['record']['proxied'];
            } catch (Throwable) {
                $verified = false;
            }
            $state['dnsRecords'][$index]['stage'] = $verified ? 'verified' : 'unverified';
        }
        foreach ($state['directHosts'] as $index => $host) {
            try {
                $verified = $this->hosts->one($actorId, $host['uuid'])['address'] === $state['newIp'];
            } catch (Throwable) {
                $verified = false;
            }
            $state['directHosts'][$index]['stage'] = $verified ? 'verified' : 'unverified';
        }
        $state['nodeTargets'] ??= [[...$state['node'], 'targetAddress' => $state['newIp'], 'stage' => 'ready']];
        foreach ($state['nodeTargets'] as $index => $member) {
            try {
                $verified = $this->verifiedNodeTarget($actorId, $member, $state['newIp']);
                if ($verified) {
                    app(NetworkIpRegistry::class)->capturePrimary('node_management', $member['uuid'], $state['newIp'], $state['oldIp']);
                }
            } catch (Throwable) {
                $verified = false;
            }
            $state['nodeTargets'][$index]['stage'] = $verified ? 'verified' : 'unverified';
        }
        $state['nodeAddressStage'] = collect($state['nodeTargets'])->contains(static fn (array $member): bool => $member['stage'] !== 'verified')
            ? 'unverified' : 'verified';
        $state['stage'] = $state['nodeAddressStage'] === 'verified'
            && ! collect($state['dnsRecords'])->contains(static fn (array $item): bool => $item['stage'] !== 'verified')
            && ! collect($state['directHosts'])->contains(static fn (array $item): bool => $item['stage'] !== 'verified')
            ? 'completed' : 'partial';
        $this->save($identifier, $state);
        $this->closeCompleted($actorId, $identifier, $state);
    }

    /** @param array<string,mixed> $member */
    private function verifiedNodeTarget(int $actorId, array $member, string $newIp): bool
    {
        $node = $this->currentIpv4($actorId, $member['uuid']);

        return $node['address'] === $member['targetAddress'] && $node['ip'] === $newIp;
    }

    /** @return array<string,mixed> */
    private function state(int $actorId, string $identifier): array
    {
        $state = Cache::get($this->key($identifier));
        if (! is_array($state) || ($state['owner'] ?? null) !== $actorId) {
            throw new RuntimeException('Replacement state expired or belongs to another operator.');
        }

        // The format marker distinguishes a retired checkpoint from a current
        // transfer receipt. Never reinterpret or replay an old operation.
        if (($state['simple'] ?? false) !== true) {
            throw new RuntimeException('Retired replacement checkpoint; inspect actual Node and DNS status manually.');
        }

        return $state;
    }

    /** @param array<string,mixed> $state */
    private function save(string $identifier, array $state): void
    {
        // Keep a receipt for status/recovery, not an address reservation.
        Cache::put($this->key($identifier), $state, now()->addHours(3));
    }

    private function key(string $identifier): string
    {
        if (preg_match('/\A[a-f0-9]{32}\z/D', $identifier) !== 1) {
            throw new RuntimeException('Invalid replacement identifier.');
        }

        return 'nw05:state:'.$identifier;
    }
}
