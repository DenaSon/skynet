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
    public function previewTarget(int $actorId, array $target, string $newIp, bool $shared = false): array
    {
        return $this->previewAddressTargets($actorId, $target, $newIp, $shared);
    }

    /** Audit the exact source before a new paid address exists.
     *
     * @return array<string,mixed>
     */
    public function previewSource(int $actorId, string $uuid, bool $shared = false): array
    {
        $plan = $this->previewAddressTargets($actorId, ['uuid' => $uuid], null, $shared);
        unset($plan['hostInventory']);

        return $plan;
    }

    /**
     * Smart rotation only: scope the existing transfer executor to an exact
     * Cloud-owned address, not the anchor Node's profile or inbound.
     *
     * @param  list<string>  $serverIps
     * @return array<string,mixed>
     */
    public function previewScopedAddress(int $actorId, string $uuid, string $oldIp, ?string $newIp, array $serverIps): array
    {
        $current = $this->nodes->replacementSnapshot($actorId, $uuid);
        if (! in_array($oldIp, $serverIps, true) || $oldIp === $newIp || $current['disabled'] || $current['port'] !== 2222) {
            throw new RuntimeException('Selected rotation address is unverified.');
        }

        $resolved = [];
        $resolve = function (string $address) use ($actorId, &$resolved): string {
            if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
                return $address;
            }
            $name = strtolower($address);
            $resolved[$name] ??= $this->dns->replacementRecord($actorId, $name);

            return $resolved[$name]['record']['content'];
        };

        $managementIp = $resolve($current['address']);
        if (! in_array($managementIp, $serverIps, true)
            || (filter_var($current['address'], FILTER_VALIDATE_IP) === false
                && $resolved[strtolower($current['address'])]['record']['proxied'] !== false)) {
            throw new RuntimeException('Selected rotation address is unverified.');
        }
        $nodes = [];
        $serverNodeUuids = [];
        $names = [];
        foreach ($this->nodes->replacementAddresses($actorId) as $entry) {
            $address = $entry['address'];
            if ($entry['uuid'] === $current['uuid'] && $address !== $current['address']) {
                throw new RuntimeException('Node endpoint changed or is disabled.');
            }
            $ip = $resolve($address);
            if ($newIp !== null && $ip === $newIp) {
                throw new RuntimeException('The replacement IP is already assigned to another Node; choose an unused public IP.');
            }
            if (in_array($ip, $serverIps, true)) {
                $serverNodeUuids[] = $entry['uuid'];
            }
            if ($ip !== $oldIp) {
                continue;
            }
            $node = $this->nodes->replacementSnapshot($actorId, $entry['uuid']);
            if ($node['address'] !== $address || $node['port'] !== 2222 || $node['disabled']) {
                throw new RuntimeException('Shared Node management endpoint is unverified or disabled.');
            }
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                $name = strtolower($address);
                if ($resolved[$name]['record']['proxied'] !== false) {
                    throw new RuntimeException('The Node management hostname must remain DNS Only on port 2222.');
                }
                $names[$name] = true;
            }
            if ($newIp !== null && filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $this->nodes->validateRegistrationIdentity($actorId, $node['name'], $newIp);
            }
            $nodes[] = $node;
        }
        if (! in_array($current['uuid'], $serverNodeUuids, true)
            || count($nodes) > 10 || count(array_filter($nodes, static fn (array $node): bool => filter_var($node['address'], FILTER_VALIDATE_IP) !== false)) > 1) {
            throw new RuntimeException('Shared Node management addresses are ambiguous.');
        }
        sort($serverNodeUuids, SORT_STRING);
        usort($nodes, static fn (array $a, array $b): int => strcmp($a['uuid'], $b['uuid']));

        $hosts = [];
        $direct = [];
        foreach ($this->hosts->replacementInventory($actorId) as $host) {
            // Profile/inbound and Node membership are not address ownership.
            // A verified different destination is never a rotation target.
            $ip = $resolve($host['address']);
            if ($newIp !== null && $ip === $newIp) {
                throw new RuntimeException('A Host already references the replacement address.');
            }
            if ($ip !== $oldIp) {
                continue;
            }
            $host['association'] = 'selected_address';
            $hosts[] = $host;
            if (filter_var($host['address'], FILTER_VALIDATE_IP) !== false) {
                $direct[] = $host;
            } else {
                $names[strtolower($host['address'])] = true;
            }
        }
        if ($nodes === [] && $hosts === []) {
            throw new RuntimeException('Selected rotation address has no verified Node or Host targets.');
        }
        if (count($names) > 10 || count($direct) > 10) {
            throw new RuntimeException('The Node has too many Host addresses for a bounded replacement.');
        }
        usort($hosts, static fn (array $a, array $b): int => strcmp($a['uuid'], $b['uuid']));
        usort($direct, static fn (array $a, array $b): int => strcmp($a['uuid'], $b['uuid']));
        ksort($names, SORT_STRING);
        $records = [];
        foreach (array_keys($names) as $name) {
            $entry = $resolved[$name];
            $records[] = ['hostname' => $name, 'zoneId' => $entry['zoneId'], 'zone' => $entry['zone'], 'record' => $entry['record']];
        }
        $anchorMoves = $managementIp === $oldIp;

        return [
            'node' => $current,
            'nodes' => $nodes,
            'serverNodeUuids' => $serverNodeUuids,
            'addressScoped' => true,
            'managementIp' => $managementIp,
            'oldIp' => $oldIp,
            'newIp' => $newIp,
            'nodeAddressMode' => filter_var($current['address'], FILTER_VALIDATE_IP) !== false ? 'ip' : 'domain',
            'nodeAddressTarget' => $anchorMoves && filter_var($current['address'], FILTER_VALIDATE_IP) !== false ? $newIp : $current['address'],
            'dnsRecords' => $records,
            'hosts' => $hosts,
            'directHosts' => $direct,
        ];
    }

    /** @param array<string,mixed> $target
     * @return array<string,mixed>
     */
    private function previewAddressTargets(int $actorId, array $target, ?string $newIp, bool $shared = false): array
    {
        $current = $this->nodes->replacementSnapshot($actorId, $target['uuid']);
        if ($current['port'] !== 2222) {
            throw new RuntimeException('This replacement flow supports Nodes using the current fixed management port 2222 only.');
        }
        if ($newIp !== null) {
            $this->nodes->validateRegistrationIdentity($actorId, $current['name'], $newIp);
        }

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
        $peerDnsCache = [];
        $group = [$current['uuid'] => $current];
        $groupDns = $nodeDns === null ? [] : [strtolower($current['address']) => $nodeDns];
        foreach ($nodeAddresses as $peerNode) {
            if ($peerNode['uuid'] === $current['uuid']) {
                continue;
            }

            $peerAddress = strtolower($peerNode['address']);
            if ($shared) {
                $resolved = filter_var($peerAddress, FILTER_VALIDATE_IP) === false
                    ? $this->dns->replacementRecord($actorId, $peerAddress) : null;
                if ($resolved !== null) {
                    $peerDnsCache[$peerAddress] = $resolved;
                }
                if (($resolved['record']['content'] ?? $peerAddress) === $oldIp) {
                    $member = $this->nodes->replacementSnapshot($actorId, $peerNode['uuid']);
                    if ($member['address'] !== $peerNode['address'] || $member['port'] !== 2222
                        || $member['disabled'] || ($resolved !== null && $resolved['record']['proxied'] !== false)) {
                        throw new RuntimeException('Shared Node management endpoint is unverified or disabled.');
                    }
                    $group[$member['uuid']] = $member;
                    if ($resolved !== null) {
                        $groupDns[$peerAddress] = $resolved;
                    }

                    continue;
                }
            }
            $peerManagementAddresses[$peerAddress] = true;

            if (filter_var($peerNode['address'], FILTER_VALIDATE_IP) !== false) {
                $peerManagementIps[$peerNode['address']] = true;

                continue;
            }

            $peerManagementDnsAddresses[$peerAddress] = $peerNode['address'];
        }

        foreach ($peerManagementDnsAddresses as $peerAddress) {
            try {
                $peerDns = $peerDnsCache[strtolower($peerAddress)] ?? $this->dns->replacementRecord($actorId, $peerAddress);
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
        if ($newIp !== null && isset($peerManagementIps[$newIp])) {
            throw new RuntimeException('The replacement IP is already assigned to another Node; choose an unused public IP.');
        }

        ksort($group, SORT_STRING);
        $groupIds = array_keys($group);
        $inventoryIds = array_column($nodeAddresses, 'uuid');
        $ingressNodes = [];
        // Keep distinct management hostnames for grouped cutover. At most one
        // literal management address can be transferred without creating a
        // duplicate literal endpoint in Remnawave.
        if (count($group) > 10 || count(array_filter($group, static fn (array $member): bool => filter_var($member['address'], FILTER_VALIDATE_IP) !== false)) > 1) {
            throw new RuntimeException('Shared Node management addresses are ambiguous.');
        }
        $hostInventory = $this->hosts->replacementInventory($actorId);
        /** @var list<array<string,mixed>> $assignedHosts */
        $assignedHosts = [];
        /** @var array<string,array{zoneId:string,zone:string,record:array<string,mixed>}> $inferredDns */
        $inferredDns = [];

        foreach ($hostInventory as $host) {
            $related = array_intersect($groupIds, $host['nodes']) !== [];
            $outside = array_values(array_diff($host['nodes'], $groupIds));
            if ($shared && $outside !== []) {
                // A Host of another Node can already route client traffic to
                // this server. Move only that verified ingress, never its
                // unrelated management endpoint or other service addresses.
                $address = strtolower($host['address']);
                $resolved = null;
                if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                    try {
                        $resolved = $groupDns[$address] ?? $peerDnsCache[$address] ?? $this->dns->replacementRecord($actorId, $address);
                    } catch (Throwable) {
                        // An unidentified managed reference is rejected by the
                        // existing complete old-IP DNS audit.
                    }
                }
                if (($resolved['record']['content'] ?? $address) === $oldIp) {
                    if (array_diff($outside, $inventoryIds) !== []) {
                        throw new RuntimeException('Shared ingress Host membership is unverified.');
                    }
                    foreach ($outside as $uuid) {
                        $ingressNodes[$uuid] = true;
                    }
                    if ($resolved !== null) {
                        $inferredDns[$address] = $resolved;
                    }
                    $assignedHosts[] = [...$host, 'association' => 'shared_ingress'];

                    continue;
                }
            }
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

            $profileMatches = false;
            $inboundMatches = false;
            foreach ($group as $member) {
                if ($host['profileUuid'] === $member['profileUuid']) {
                    $profileMatches = true;
                    if (in_array($host['inboundUuid'], $member['inboundUuids'], true)) {
                        $inboundMatches = true;
                        break;
                    }
                }
            }
            // Preserve the single-Node legacy rule for incomplete membership.
            if (count($group) === 1) {
                $inboundMatches = in_array($host['inboundUuid'], $current['inboundUuids'], true);
            }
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
            if ($host['association'] !== 'shared_ingress' && array_diff($host['nodes'], $groupIds) !== []) {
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

        $ingressOnly = [];
        ksort($ingressNodes, SORT_STRING);
        foreach (array_keys($ingressNodes) as $uuid) {
            $member = $this->nodes->replacementSnapshot($actorId, $uuid);
            $ingressOnly[] = array_intersect_key($member, array_flip(['uuid', 'name', 'address', 'port', 'profileUuid', 'inboundUuids', 'disabled']));
        }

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
            ...(count($group) > 1 ? ['nodes' => array_values($group)] : []),
            ...($ingressOnly !== [] ? ['ingressNodes' => $ingressOnly] : []),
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
    public function applyReadyAddress(int $actorId, string $identifier, array $expected, Closure $readyPreview, ?int $rotationId = null): array
    {
        $this->applyTransfer($actorId, $identifier, $expected, $readyPreview, $rotationId);

        return $this->progress($actorId, $identifier);
    }

    /**
     * @param  array<string,mixed>  $expected
     * @param  (Closure():array<string,mixed>)|null  $readyPreview
     */
    private function applyTransfer(int $actorId, string $identifier, array $expected, ?Closure $readyPreview = null, ?int $rotationId = null): void
    {
        $this->access->handle($actorId);
        $this->key($identifier);
        Cache::lock('nw05:replace:'.$identifier, 300)->block(2, function () use ($actorId, $identifier, $expected, $readyPreview, $rotationId): void {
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
            Cache::lock(ManageAdminArianetOperations::hostLock($ips[0]), 300)->block(2, function () use ($ips, $actorId, $identifier, $expected, $readyPreview, $rotationId): void {
                Cache::lock(ManageAdminArianetOperations::hostLock($ips[1]), 300)->block(2, function () use ($actorId, $identifier, $expected, $readyPreview, $rotationId): void {
                    $this->transfer($actorId, $identifier, $expected, $readyPreview, $rotationId);
                });
            });
        });
    }

    /**
     * @param  array<string,mixed>  $expected
     * @param  (Closure():array<string,mixed>)|null  $readyPreview
     */
    private function transfer(int $actorId, string $identifier, array $expected, ?Closure $readyPreview, ?int $rotationId): void
    {
        try {
            $current = $readyPreview === null ? $this->preview($actorId, $identifier) : $readyPreview();
            SmartFloatingIpRotationGuard::assertFree(address: $current['oldIp'], nodeUuid: $current['node']['uuid'], except: $rotationId);
            SmartFloatingIpRotationGuard::assertFree(address: $current['newIp'], except: $rotationId);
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
            $state = $this->transferStep($actorId, $state, fn (array $next) => $this->save($identifier, $next), $rotationId);
        } while ($state['stage'] === 'applying');
        $this->closeCompleted($actorId, $identifier, $state);
    }

    /**
     * Initialize a durable ready-address receipt from the fresh, verified plan.
     *
     * @param  array<string,mixed>  $expected
     * @param  array<string,mixed>  $current
     * @return array<string,mixed>
     */
    public function beginReadyTransfer(int $actorId, array $expected, array $current): array
    {
        $this->access->handle($actorId);
        if ($this->transferTargets($current) !== $this->transferTargets($expected)) {
            throw new NodeReplacementPreflightFailed('Replacement inventory changed after confirmation; review it again.');
        }

        return $this->transferState($actorId, $current);
    }

    /**
     * Execute one target using the existing address leases and shared writers.
     * The caller persists the receipt in its existing durable child journal.
     *
     * @param  array<string,mixed>  $state
     * @param  Closure(array<string,mixed>):void  $persist
     * @return array<string,mixed>
     */
    public function advanceReadyTransfer(int $actorId, string $identifier, array $state, Closure $persist, int $rotationId): array
    {
        $this->access->handle($actorId);
        $this->key($identifier);
        if (($state['owner'] ?? null) !== $actorId || $state['stage'] !== 'applying') {
            throw new RuntimeException('Replacement checkpoint is not executable.');
        }
        $ips = [$state['oldIp'], $state['newIp']];
        sort($ips, SORT_STRING);

        return Cache::lock('nw05:replace:'.$identifier, 300)->block(2, fn (): array => Cache::lock(ManageAdminArianetOperations::hostLock($ips[0]), 300)->block(2, fn (): array => Cache::lock(ManageAdminArianetOperations::hostLock($ips[1]), 300)->block(2, function () use ($actorId, $state, $persist, $rotationId): array {
            SmartFloatingIpRotationGuard::assertFree(address: $state['oldIp'], except: $rotationId);
            SmartFloatingIpRotationGuard::assertFree(address: $state['newIp'], except: $rotationId);

            return $this->transferStep($actorId, $state, $persist, $rotationId);
        })));
    }

    /**
     * Shared transfer executor: claim the exact target before its PATCH, then
     * persist verification. A claimed target is never replayed after interruption.
     *
     * @param  array<string,mixed>  $state
     * @param  Closure(array<string,mixed>):void  $persist
     * @return array<string,mixed>
     */
    private function transferStep(int $actorId, array $state, Closure $persist, ?int $rotationId): array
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
                            requireUniqueHostname: true, compareTargetOnly: true, reportFailure: false, rotationId: $rotationId);
                    } elseif ($collection === 'directHosts') {
                        $this->hosts->updateReplacementAddress($actorId, $entry, $state['newIp'],
                            addressOnly: true, rotationId: $rotationId, beforeChange: $claim);
                    } else {
                        if ($entry['targetAddress'] !== $entry['address']) {
                            $this->nodes->updateReplacementAddress($actorId, $entry, $entry['targetAddress'],
                                addressOnly: true, beforeChange: $claim, rotationId: $rotationId);
                        }
                        if (count($state['nodeTargets']) > 1 && ! $this->verifiedNodeTarget($actorId, $entry, $state['newIp'])) {
                            throw new RuntimeException('Shared Node endpoint is not verified.');
                        }
                        app(NetworkIpRegistry::class)->capturePrimary('node_management', $entry['uuid'], $state['newIp'], $state['oldIp']);
                    }
                } catch (Throwable $exception) {
                    if ($rotationId !== null && $state[$collection][$index]['stage'] === 'ready'
                        && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                        throw $exception;
                    }
                    $state['stage'] = 'partial';
                    if ($rotationId !== null) {
                        $state['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception) + ['stage' => $stage];
                    }
                    $persist($state);
                    CriticalOperationLog::failure('node_replacement', $stage, $rotationId === null ? [] : ['operation_id' => $rotationId], $exception, $target);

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

    /** @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    public function readyTransferResult(int $actorId, array $state): array
    {
        $this->access->handle($actorId);
        if (($state['owner'] ?? null) !== $actorId) {
            throw new RuntimeException('Replacement checkpoint belongs to another operator.');
        }
        try {
            $node = $this->nodes->replacementSnapshot($actorId, $state['node']['uuid']);
        } catch (Throwable) {
            $node = ['connected' => false, 'disabled' => false, 'name' => $state['node']['name'], 'address' => '—'];
        }

        return $this->progressResult($state, $node);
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
        if (($state['simple'] ?? false) === true) {
            // The result is a receipt, not another preflight. An unavailable
            // live panel must not hide already recorded per-target outcomes.
            try {
                $node = $this->nodes->replacementSnapshot($actorId, $state['node']['uuid']);
            } catch (Throwable) {
                $node = ['connected' => false, 'disabled' => false, 'name' => $state['node']['name'], 'address' => '—'];
            }

            return $this->progressResult($state, $node);
        }
        $node = $this->nodes->replacementSnapshot($actorId, $state['node']['uuid']);
        $expectedAddresses = [$this->expectedNodeAddress($state)];
        if ($state['stage'] === 'applying' && $state['nodeAddressStage'] === 'ready') {
            $expectedAddresses = [$state['node']['address']];
        } elseif ($state['stage'] === 'applying' && $state['nodeAddressStage'] === 'uncertain') {
            $expectedAddresses[] = $state['node']['address'];
        }
        if (! in_array($node['address'], $expectedAddresses, true)
            || $this->nodeIdentity($node, includeAddress: false) !== $this->nodeIdentity($state['node'], includeAddress: false)) {
            throw new RuntimeException('Node identity or address changed during replacement.');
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

    public function acceptClientTest(int $actorId, string $identifier): void
    {
        $this->access->handle($actorId);
        $this->key($identifier);
        Cache::lock('nw05:replace:'.$identifier, 300)->block(2, function () use ($actorId, $identifier): void {
            $state = $this->state($actorId, $identifier);
            if ($state['stage'] !== 'awaiting_client_test') {
                throw new RuntimeException('The replacement is not awaiting a client test.');
            }
            if (isset($state['cloudPurchaseId'])) {
                $this->purchases->assertReadyTarget($actorId, $state['cloudPurchaseId'], $state['newIp']);
            }
            $node = $this->nodes->replacementSnapshot($actorId, $state['node']['uuid']);
            $expectedAddress = $this->expectedNodeAddress($state);
            if (! $this->nodeAddressVerified($state)
                || ! $node['connected'] || $node['disabled'] || $node['address'] !== $expectedAddress
                || $this->nodeIdentity($node, includeAddress: false) !== $this->nodeIdentity($state['node'], includeAddress: false)) {
                throw new RuntimeException('Node connection or identity changed before client-test acceptance.');
            }

            // The panel's connected flag can still reflect the old VPS. Before
            // accepting the operator's real-client test, re-check every new
            // endpoint and the complete Host inventory against the new IP.
            $this->assertHostInventory($actorId, $state['hostInventory'] ?? null);
            $this->assertDnsRecordsAtNewIp($actorId, $state['dnsRecords'] ?? null, $state['newIp'] ?? null);
            foreach ($state['directHosts'] as $host) {
                if (($host['stage'] ?? null) !== 'verified') {
                    throw new RuntimeException('A direct Host transfer is not verified.');
                }
                $currentHost = $this->hosts->one($actorId, $host['uuid']);
                $expectedHost = array_intersect_key($host, array_flip([
                    'uuid', 'remark', 'address', 'port', 'disabled', 'profileUuid', 'inboundUuid',
                ]));
                $expectedHost['address'] = $state['newIp'];
                if ($currentHost !== $expectedHost) {
                    throw new RuntimeException('A direct Host no longer points to the replacement server.');
                }
            }

            $state['stage'] = 'completed';
            $state['clientTestAcceptedAt'] = now()->toIso8601String();
            $state['clientTestAcceptedBy'] = $actorId;
            $this->save($identifier, $state);

            // The recent-setup button is no longer needed after operator acceptance.
            // Preserve the installation and replacement checkpoints for recovery.
            // A long-running replacement may complete after the bookmark expires.
            if (Cache::get('nw02:last:'.$actorId) === $identifier) {
                $this->installations->closeRecent($actorId, $identifier);
            }
        });
    }

    /** GET-only recovery; uncertain writes are never repeated automatically. */
    public function reconcile(int $actorId, string $identifier): void
    {
        $this->access->handle($actorId);
        $this->key($identifier);
        Cache::lock('nw05:replace:'.$identifier, 300)->block(2, function () use ($actorId, $identifier): void {
            $state = $this->state($actorId, $identifier);
            if (($state['simple'] ?? false) === true) {
                $this->verifyTransfer($actorId, $identifier, $state);

                return;
            }
            if ($state['stage'] !== 'applying') {
                throw new RuntimeException('There is no uncertain replacement write to reconcile.');
            }

            if ($state['nodeAddressStage'] === 'uncertain') {
                $node = $this->nodes->replacementSnapshot($actorId, $state['node']['uuid']);
                if ($this->nodeIdentity($node, includeAddress: false) !== $this->nodeIdentity($state['node'], includeAddress: false)) {
                    throw new RuntimeException('Node identity changed during uncertain replacement; manual review required.');
                }
                if ($node['address'] === $state['newIp']) {
                    $state['nodeAddressStage'] = 'verified';
                    app(NetworkIpRegistry::class)->capturePrimary('node_management', $state['node']['uuid'], $state['newIp'], $state['oldIp']);
                } elseif ($node['address'] !== $state['node']['address']) {
                    throw new RuntimeException('Node address has an unexpected value; manual review required.');
                }
                $this->save($identifier, $state);
            }

            foreach ($state['dnsRecords'] as $index => $entry) {
                if ($entry['stage'] !== 'uncertain') {
                    continue;
                }
                $record = $this->dns->oneUniqueA($actorId, $entry['zoneId'], $entry['zone'], $entry['record']['id']);
                if ($record['name'] === $entry['hostname']
                    && $record['content'] === $state['newIp']
                    && $record['proxied'] === $entry['record']['proxied']) {
                    $state['dnsRecords'][$index]['stage'] = 'verified';
                    $this->save($identifier, $state);

                    continue;
                }
                throw new RuntimeException('An uncertain DNS write is not verified. Do not retry it; inspect Cloudflare manually.');
            }

            foreach ($state['directHosts'] as $index => $host) {
                if ($host['stage'] !== 'uncertain') {
                    continue;
                }
                $current = $this->hosts->one($actorId, $host['uuid']);
                $expectedHost = array_intersect_key($host, array_flip(['uuid', 'remark', 'address', 'port', 'disabled', 'profileUuid', 'inboundUuid']));
                $expectedHost['address'] = $state['newIp'];
                if ($current === $expectedHost) {
                    $this->markHostAddress($state, $host['uuid'], $state['newIp']);
                    $state['directHosts'][$index]['stage'] = 'verified';
                    $this->save($identifier, $state);

                    continue;
                }
                throw new RuntimeException('An uncertain Host update is not verified. Inspect Remnawave manually.');
            }

            $this->assertHostInventory($actorId, $state['hostInventory'] ?? null);

            if (! $this->nodeAddressVerified($state)
                || collect($state['dnsRecords'])->contains(static fn (array $item): bool => $item['stage'] !== 'verified')
                || collect($state['directHosts'])->contains(static fn (array $item): bool => $item['stage'] !== 'verified')) {
                throw new RuntimeException('Some replacement operations remain unresolved.');
            }

            $node = $this->nodes->replacementSnapshot($actorId, $state['node']['uuid']);
            if ($node['address'] !== $this->expectedNodeAddress($state)
                || $this->nodeIdentity($node, includeAddress: false) !== $this->nodeIdentity($state['node'], includeAddress: false)) {
                throw new RuntimeException('Node address or identity is not verified.');
            }
            $this->assertDnsRecordsAtNewIp($actorId, $state['dnsRecords'] ?? null, $state['newIp'] ?? null);

            $state['stage'] = 'awaiting_client_test';
            $this->save($identifier, $state);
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

    /** @param array<string,mixed> $state */
    private function expectedNodeAddress(array $state): string
    {
        // Old confirmed domain-only operations must remain readable and must not
        // gain a new Node write during rollout or GET-only reconciliation.
        if (! array_key_exists('nodeAddressTarget', $state) && $state['nodeAddressMode'] === 'domain'
            && $state['nodeAddressStage'] === 'skipped') {
            return $state['node']['address'];
        }

        return $state['newIp'];
    }

    /** @param array<string,mixed> $state */
    private function nodeAddressVerified(array $state): bool
    {
        return $state['nodeAddressStage'] === 'verified'
            || (! array_key_exists('nodeAddressTarget', $state) && $state['nodeAddressMode'] === 'domain'
                && $state['nodeAddressStage'] === 'skipped');
    }

    /**
     * Re-read every transferred DNS record before changing the Node management address.
     * This keeps a stale/changed DNS target from being followed by a Node PATCH.
     */
    private function assertDnsRecordsAtNewIp(int $actorId, mixed $entries, mixed $newIp): void
    {
        if (! is_array($entries) || ! is_string($newIp)) {
            throw new RuntimeException('Replacement DNS checkpoint is unavailable.');
        }

        foreach ($entries as $entry) {
            if (! is_array($entry)
                || ($entry['stage'] ?? null) !== 'verified'
                || ! is_string($entry['hostname'] ?? null)
                || ! is_string($entry['zoneId'] ?? null)
                || ! is_string($entry['zone'] ?? null)
                || ! is_array($entry['record'] ?? null)
                || ! is_string($entry['record']['id'] ?? null)
                || ! is_bool($entry['record']['proxied'] ?? null)) {
                throw new RuntimeException('A DNS replacement checkpoint is incomplete.');
            }

            $record = $this->dns->oneUniqueA(
                $actorId,
                $entry['zoneId'],
                $entry['zone'],
                $entry['record']['id'],
            );
            if ($record['name'] !== $entry['hostname']
                || $record['content'] !== $newIp
                || $record['proxied'] !== $entry['record']['proxied']) {
                throw new RuntimeException('A transferred DNS record changed before the Node address update.');
            }
        }
    }

    /**
     * Re-read the complete Host inventory immediately before each replacement write.
     */
    private function assertHostInventory(int $actorId, mixed $expected): void
    {
        if (! is_array($expected) || $this->hosts->replacementInventory($actorId) !== $expected) {
            throw new RuntimeException('Host inventory changed during replacement; stop and review before continuing.');
        }
    }

    /** @param array<string,mixed> $state */
    private function markHostAddress(array &$state, string $uuid, string $address): void
    {
        foreach (['hostInventory', 'hosts', 'directHosts'] as $collection) {
            $rows = $state[$collection] ?? null;
            if (! is_array($rows)) {
                continue;
            }
            foreach ($rows as $index => $host) {
                if (is_array($host) && ($host['uuid'] ?? null) === $uuid) {
                    $state[$collection][$index]['address'] = $address;
                }
            }
        }
    }

    /** @return array<string,mixed> */
    private function state(int $actorId, string $identifier): array
    {
        $state = Cache::get($this->key($identifier));
        if (! is_array($state) || ($state['owner'] ?? null) !== $actorId) {
            throw new RuntimeException('Replacement state expired or belongs to another operator.');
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

    /** @param array<string,mixed> $node */
    private function nodeIdentity(array $node, bool $includeAddress = true): array
    {
        $identity = [
            'uuid' => $node['uuid'] ?? null,
            'name' => $node['name'] ?? null,
            'port' => $node['port'] ?? null,
            'disabled' => $node['disabled'] ?? null,
            'profileUuid' => $node['profileUuid'] ?? null,
            'inboundUuids' => $node['inboundUuids'] ?? null,
        ];
        if ($includeAddress) {
            $identity['address'] = $node['address'] ?? null;
        }

        return $identity;
    }
}
