<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use InvalidArgumentException;
use Throwable;

/**
 * ARI-03A: live, read-only IPv4-change preview. This projection never creates
 * a write intent, invokes a provider mutation or declares execution safe.
 */
final readonly class PreviewAdminArianetIpv4Change
{
    public function __construct(
        private AssertCatalogManagementAccess $access,
        private ReadAdminArianetCloud $cloud,
        private ManageAdminArianetCloudLinks $links,
        private ManageAdminNodes $nodes,
        private ManageCloudflareDns $dns,
    ) {}

    /** @return array<string, mixed> */
    public function handle(int $actorId, int $serverId, ?string $matchIp = null, bool $retryableReads = false): array
    {
        $this->access->handle($actorId);
        if ($serverId < 1) {
            throw new InvalidArgumentException('Invalid Cloud server ID.');
        }

        // Always fetch a fresh Cloud snapshot; no cached fee, allowance or IP.
        $server = $this->cloud->detail($actorId, $serverId);
        $resolved = $this->resolveNode($actorId, $serverId, $matchIp ?? $server['ipv4'], $retryableReads);

        return [
            'serverId' => $serverId,
            'name' => $server['name'],
            'status' => $server['status'],
            'ipv4' => $server['ipv4'],
            'changeAllowed' => $server['changeAllowed'],
            'freeLeft' => $server['freeLeft'],
            'changeUsed' => $server['changeUsed'],
            'pending' => $server['pending'],
            'feeRials' => $server['changeFeeRials'],
            'nodeUuid' => $resolved['nodeUuid'],
            'node' => $resolved['node'],
            'nodeState' => $resolved['nodeState'],
            'nodeResolution' => $resolved['nodeResolution'],
            'dns' => $resolved['dns'],
        ];
    }

    /**
     * Prefer a unique live endpoint match. A previous local mapping may
     * break a tie or remain visible for diagnostics, but never authorizes a write.
     *
     * @return array{
     *   nodeUuid:string|null,
     *   node:array<string,mixed>|null,
     *   nodeState:string,
     *   dns:array{state:string,name:string|null,ipv4:string|null,proxied:bool|null},
     *   nodeResolution:array{state:string,matchCount:int,mappingConflict:bool,dnsInventoryAvailable:bool,nodeInventoryAvailable:bool}
     * }
     */
    private function resolveNode(int $actorId, int $serverId, mixed $ipv4, bool $retryableReads): array
    {
        $link = $this->links->linked($actorId, $serverId);
        $nodesAvailable = true;
        try {
            $candidates = $this->nodes->managementEndpoints($actorId);
        } catch (Throwable $exception) {
            if ($retryableReads && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                throw $exception;
            }

            $candidates = [];
            $nodesAvailable = false;
        }

        $dnsAvailable = $this->dns->readEnabled();
        $hostnames = [];
        if ($dnsAvailable && is_string($ipv4)) {
            try {
                $hostnames = array_fill_keys($this->dns->hostnamesForIp($actorId, $ipv4), true);
            } catch (Throwable $exception) {
                if ($retryableReads && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                    throw $exception;
                }

                $dnsAvailable = false;
            }
        }

        $matches = [];
        if (is_string($ipv4)) {
            foreach ($candidates as $candidate) {
                $address = $candidate['address'];
                if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    if ($address === $ipv4) {
                        $matches[] = ['node' => $candidate, 'source' => 'direct_ip', 'record' => null];
                    }

                    continue;
                }

                $hostname = strtolower($address);
                if (! isset($hostnames[$hostname])) {
                    continue;
                }

                try {
                    $snapshot = $this->dns->replacementRecord($actorId, $address);
                    $record = $snapshot['record'];
                    if ($record['content'] === $ipv4) {
                        $matches[] = ['node' => $candidate, 'source' => 'cloudflare_dns', 'record' => $record];
                    }
                } catch (Throwable $exception) {
                    if ($retryableReads && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                        throw $exception;
                    }

                    // Ambiguous or non-editable records are not a Node match.
                    // The dependency audit still detects the old-IP reference.
                }
            }
        }

        $selected = null;
        $usedMappingToDisambiguate = false;
        if (count($matches) === 1) {
            $selected = $matches[0];
        } elseif (count($matches) > 1 && $link !== null) {
            foreach ($matches as $match) {
                if ($match['node']['uuid'] === $link['nodeUuid']) {
                    $selected = $match;
                    $usedMappingToDisambiguate = true;
                    break;
                }
            }
        }

        $resolutionState = 'unmatched';
        if ($selected !== null) {
            $resolutionState = $usedMappingToDisambiguate ? 'saved_mapping' : $selected['source'];
        } elseif (count($matches) > 1) {
            $resolutionState = 'ambiguous';
        } elseif ($link !== null) {
            $resolutionState = 'saved_mapping';
            $selected = [
                'node' => ['uuid' => $link['nodeUuid']],
                'source' => 'saved_mapping',
                'record' => null,
            ];
        } elseif (! $nodesAvailable) {
            $resolutionState = 'unavailable';
        }

        $node = null;
        $nodeUuid = null;
        $nodeState = $resolutionState === 'ambiguous' ? 'ambiguous' : 'unlinked';
        $dns = ['state' => 'not_applicable', 'name' => null, 'ipv4' => null, 'proxied' => null];

        if ($selected !== null) {
            $nodeUuid = $selected['node']['uuid'];
            try {
                $node = $this->nodes->managementEndpointNode($actorId, $nodeUuid);
                if ($selected['source'] === 'direct_ip') {
                    $nodeState = 'ip_match';
                } elseif ($selected['source'] === 'cloudflare_dns') {
                    $nodeState = 'hostname';
                    $record = $selected['record'];
                    $dns = [
                        'state' => $record['content'] === $ipv4 ? 'match' : 'mismatch',
                        'name' => $record['name'],
                        'ipv4' => $record['content'],
                        'proxied' => $record['proxied'],
                    ];
                } elseif (filter_var($node['address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    $nodeState = $node['address'] === $ipv4 ? 'ip_match' : 'ip_mismatch';
                } elseif (filter_var($node['address'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false) {
                    $nodeState = 'hostname';
                    $dns['state'] = 'unverified';
                    try {
                        $snapshot = $this->dns->replacementRecord($actorId, $node['address']);
                        $record = $snapshot['record'];
                        $dns = [
                            'state' => is_string($ipv4) && $record['content'] === $ipv4 ? 'match' : 'mismatch',
                            'name' => $record['name'],
                            'ipv4' => $record['content'],
                            'proxied' => $record['proxied'],
                        ];
                    } catch (Throwable $exception) {
                        if ($retryableReads && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                            throw $exception;
                        }

                        // A saved mapping remains visible, but unavailable DNS is never accepted.
                    }
                } else {
                    $nodeState = 'unavailable';
                }
            } catch (Throwable $exception) {
                if ($retryableReads && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                    throw $exception;
                }

                // Preserve the UUID for diagnostics; the dependency audit fails closed.
                $nodeState = 'unavailable';
            }
        }

        return [
            'nodeUuid' => $nodeUuid,
            'node' => $node,
            'nodeState' => $nodeState,
            'dns' => $dns,
            'nodeResolution' => [
                'state' => $resolutionState,
                'matchCount' => count($matches),
                'mappingConflict' => $link !== null && $nodeUuid !== null && $link['nodeUuid'] !== $nodeUuid,
                'dnsInventoryAvailable' => $dnsAvailable,
                'nodeInventoryAvailable' => $nodesAvailable,
            ],
        ];
    }
}
