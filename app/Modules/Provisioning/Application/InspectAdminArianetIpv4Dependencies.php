<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * ARI-03D: bounded GET-only ownership/DNS audit before a Production IP change.
 * A clean inventory is not a write authorization or proof of client connectivity.
 */
final readonly class InspectAdminArianetIpv4Dependencies
{
    public function __construct(
        private AssertCatalogManagementAccess $access,
        private PreviewAdminArianetIpv4Change $cloud,
        private ManageAdminNodes $nodes,
        private ManageAdminHosts $hosts,
        private ManageCloudflareDns $dns,
    ) {}

    /** @return array<string,mixed> */
    public function handle(int $actorId, int $serverId, bool $minimalNodeIdentity = false, bool $retryableReads = false): array
    {
        return $this->inspect($actorId, $serverId, minimalNodeIdentity: $minimalNodeIdentity, retryableReads: $retryableReads);
    }

    /**
     * Display only: reuse the fresh discovery result from this preview request.
     * Write preparation and execution continue to use handle() with fresh reads.
     *
     * @param  array<string,mixed>  $preview
     * @return array<string,mixed>
     */
    public function inspectPreview(
        int $actorId,
        int $serverId,
        array $preview,
        ?string $previewMatchIp,
        bool $minimalNodeIdentity = false,
    ): array {
        return $this->inspect($actorId, $serverId, $preview, $previewMatchIp, $minimalNodeIdentity);
    }

    /**
     * @param  array<string,mixed>|null  $preview
     * @return array<string,mixed>
     */
    /** @param array<string,mixed> $node */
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

    private function inspect(
        int $actorId,
        int $serverId,
        ?array $preview = null,
        ?string $previewMatchIp = null,
        bool $minimalNodeIdentity = false,
        bool $retryableReads = false,
    ): array {
        $this->access->handle($actorId);
        if ($serverId < 1) {
            throw new RuntimeException('Invalid Cloud server identity.');
        }
        // Read the existing journal directly to avoid coupling the read-only
        // dependency audit to the action that uses it as its preflight.
        $operation = DB::table('arianet_cloud_ipv4_changes')
            ->where('cloud_server_id', $serverId)->latest('id')->first();
        $change = $operation === null ? null : [
            'status' => $operation->status,
            'oldIpv4' => $operation->old_ipv4,
            'newIpv4' => $operation->new_ipv4,
        ];
        $matchIp = ($change['status'] ?? null) === 'awaiting_coordination'
            && is_string($change['oldIpv4']) ? $change['oldIpv4'] : null;
        if ($preview !== null && (($preview['serverId'] ?? null) !== $serverId || $previewMatchIp !== $matchIp)) {
            throw new RuntimeException('Cloud preview changed during dependency inspection.');
        }
        $cloud = $preview ?? $this->cloud->handle($actorId, $serverId, $matchIp, $retryableReads);
        $oldIp = $cloud['ipv4'];
        $newIp = null;
        $issues = [];

        if (($change['status'] ?? null) === 'awaiting_coordination') {
            $oldIp = $change['oldIpv4'];
            $newIp = $change['newIpv4'];
            if (! is_string($newIp) || $cloud['ipv4'] !== $newIp) {
                $issues[] = 'IPv4 جدید هنوز با اطلاعات زنده سرور تأیید نشده است.';
            }
        } elseif ($change !== null && in_array($change['status'], [
            'accepted', 'reserved', 'uncertain', 'needs_review',
        ], true)) {
            $issues[] = 'عملیات تعویض هنوز نتیجه قطعی ندارد و به بررسی نیاز دارد.';
        }

        if (! is_string($oldIp) || filter_var($oldIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('Old Cloud IPv4 is unavailable.');
        }

        $uuid = $cloud['nodeUuid'];
        if (! is_string($uuid)) {
            $resolution = $cloud['nodeResolution'] ?? [];
            if (($resolution['state'] ?? null) === 'ambiguous') {
                $issues[] = 'چند نود با IP یا دامنه فعلی تطبیق دارند؛ انتخاب نود قطعی نیست.';
            } elseif (($resolution['state'] ?? null) === 'unavailable') {
                $issues[] = 'موجودی نودها برای شناسایی خودکار در دسترس نیست.';
            }

            // Only direct-IP endpoints and managed Cloudflare references can
            // prove a dependency here. Unrelated external hostnames are not
            // resolved one by one and cannot block this server's preview.
            try {
                if (! $this->dns->readEnabled()) {
                    throw new RuntimeException('Managed DNS inventory is unavailable.');
                }
                $addresses = [
                    ...array_column($this->nodes->replacementAddresses($actorId), 'address'),
                    ...array_column($this->hosts->replacementInventory($actorId), 'address'),
                ];
                foreach ($addresses as $address) {
                    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $address === $oldIp) {
                        throw new RuntimeException('A direct Node or Host still references the server.');
                    }
                }
                $this->dns->assertNoIpReferences($actorId, $oldIp);
            } catch (Throwable $exception) {
                if ($retryableReads && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                    throw $exception;
                }

                $issues[] = 'نبود وابستگی نود یا دامنه به IP سرور تأیید نشد.';
            }

            return [
                'cloudName' => $cloud['name'], 'oldIp' => $oldIp, 'newIp' => $newIp,
                'nodeName' => 'ثبت نشده', 'nodeAddress' => null,
                'nodeResolution' => $resolution,
                'hosts' => [], 'dns' => [], 'issues' => array_values(array_unique($issues)),
                'ready' => $issues === [], 'standalone' => $issues === [],
                'affectedHostCount' => 0, 'directHostCount' => 0,
                'otherNodeHostCount' => 0, 'unassignedOtherCount' => 0,
                'ambiguousHostCount' => 0, 'sharedHostCount' => 0,
                'domainMatchedHostCount' => 0,
            ];
        }

        /** @var array<string,mixed> $node */
        $node = $minimalNodeIdentity
            ? $this->nodes->managementEndpointSnapshot($actorId, $uuid)
            : $this->nodes->replacementSnapshot($actorId, $uuid);
        if ($minimalNodeIdentity && $node['uuid'] !== strtolower($uuid)) {
            throw new RuntimeException('Node identity changed during coordination: uuid');
        }
        $allNodes = $minimalNodeIdentity
            ? $this->nodes->managementEndpoints($actorId)
            : $this->nodes->replacementAddresses($actorId);
        $allHosts = $this->hosts->replacementInventory($actorId);
        $nodeName = $minimalNodeIdentity
            ? (is_string($cloud['node']['name'] ?? null) ? $cloud['node']['name'] : 'Node')
            : (is_string($node['name'] ?? null) ? $node['name'] : 'Node');
        $nodeAddress = $node['address'];
        $oldIpHostnames = [];
        try {
            if (! $this->dns->readEnabled()) {
                throw new RuntimeException('Managed DNS inventory is unavailable.');
            }
            $oldIpHostnames = array_fill_keys($this->dns->hostnamesForIp($actorId, $oldIp), true);
        } catch (Throwable $exception) {
            if ($retryableReads && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                throw $exception;
            }

            $issues[] = 'فهرست DNS مدیریت‌شده برای تشخیص وابستگی‌ها قابل بررسی نیست.';
        }
        if (self::hasLegacyNodeSnapshot($node) && $node['disabled'] === true) {
            $issues[] = 'نود مرتبط غیرفعال است.';
        }
        // The selected Node's exact management port is pinned by UUID/IP/port
        // during preparation; it is not forced to one application-wide constant.
        try {
            if (self::hasLegacyNodeSnapshot($node)) {
                $this->nodes->validateRegistrationIdentity($actorId, $nodeName, $oldIp);
            } else {
                $this->nodes->validateManagementIpv4($actorId, $oldIp);
            }
        } catch (ValidationException) {
            $issues[] = $minimalNodeIdentity
                ? 'IPv4 عمومی مدیریت سرور معتبر نیست.'
                : 'نام نود یا IPv4 عمومی سرور معتبر نیست.';
        }

        $dns = [];
        $dnsSnapshots = [];
        $addresses = [];
        $directNode = filter_var($nodeAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        if ($directNode) {
            if ($nodeAddress !== $oldIp) {
                $issues[] = 'IP مدیریتی نود با IPv4 قبلی سرور مطابقت ندارد.';
            }
        } else {
            $this->addDns($actorId, $nodeAddress, $oldIp, $dns, $issues, $dnsSnapshots, management: true, retryableReads: $retryableReads);
        }
        $addresses[strtolower($nodeAddress)] = true;

        $hosts = [];
        $direct = 0;
        $targetIds = [];
        $explicitOther = 0;
        $unassignedUnrelated = 0;
        $ambiguous = 0;
        $shared = 0;
        $domainMatched = 0;
        $peerAddresses = [];
        foreach ($allNodes as $peer) {
            if ($peer['uuid'] !== $uuid) {
                $peerAddresses[strtolower($peer['address'])] = true;
            }
        }
        foreach ($allHosts as $host) {
            $members = $host['nodes'];
            $assigned = in_array($uuid, $members, true);
            // Shared Profile/Inbound never proves ownership. An empty Node
            // membership needs exact management-hostname or managed old-IP DNS evidence.
            $sameEndpoint = $host['address'] === $oldIp
                || strtolower($host['address']) === strtolower($nodeAddress);
            $possibleLegacy = $members === [] && $sameEndpoint;
            // A Host without explicit Node membership may still use the
            // exact, managed Node hostname. It needs no Remnawave mutation.
            // Peer-Node/Host collisions and DNS mismatches are checked below.
            $sameNodeDomain = $members === [] && ! $directNode
                && strtolower($host['address']) === strtolower($nodeAddress);

            // A direct-IP Node has no management hostname to compare against.
            // For a legacy unassigned Host, require independent managed-DNS
            // evidence of the old IP and exclude endpoints owned by peer Nodes.
            $legacyConfigMatches = ! self::hasLegacyNodeSnapshot($node);
            if (self::hasLegacyNodeSnapshot($node)) {
                $legacyConfigMatches = $host['profileUuid'] === $node['profileUuid']
                    && in_array($host['inboundUuid'], $node['inboundUuids'], true);
            }
            if ($directNode && $members === [] && ! $possibleLegacy
                && ! isset($peerAddresses[strtolower($host['address'])])
                && filter_var($host['address'], FILTER_VALIDATE_IP) === false
                && isset($oldIpHostnames[strtolower($host['address'])])
                && $legacyConfigMatches) {
                $possibleLegacy = $sameNodeDomain = true;
            }

            if (! $assigned && ! $possibleLegacy) {
                if ($members === []) {
                    $unassignedUnrelated++;
                    // An unrelated endpoint is not an ownership claim even
                    // when a reusable Profile/Inbound is shared.
                } else {
                    $explicitOther++;
                }

                continue;
            }

            $targetIds[$host['uuid']] = true;
            if ($sameNodeDomain) {
                $domainMatched++;
            } elseif ($possibleLegacy) {
                $ambiguous++;
                $issues[] = 'وابستگی یکی از دامنه‌های اتصال به نود قطعی نیست؛ بررسی دستی لازم است.';
            }
            if ($assigned && count($members) !== 1) {
                $shared++;
                $issues[] = 'یکی از دامنه‌های اتصال بین چند نود مشترک است.';
            }

            $address = $host['address'];
            $type = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                ? 'direct_ip' : 'hostname';
            if ($type === 'direct_ip') {
                $direct++;
                $issues[] = 'اتصال مستقیم IP در محدوده نود شناسایی شد؛ تغییر خودکار DNS کافی نیست.';
            } else {
                $this->addDns($actorId, $address, $oldIp, $dns, $issues, $dnsSnapshots, retryableReads: $retryableReads);
            }
            $addresses[strtolower($address)] = true;
            $hosts[] = [
                'uuid' => $host['uuid'],
                'name' => $host['remark'],
                'address' => $address,
                'port' => $host['port'],
                'disabled' => $host['disabled'],
                'profileUuid' => $host['profileUuid'],
                'inboundUuid' => $host['inboundUuid'],
                'nodes' => $members,
                'type' => $type,
                'shared' => count($members) > 1,
                'unverified' => $possibleLegacy && ! $sameNodeDomain,
                'domainMatched' => $sameNodeDomain,
            ];
        }

        if ($dns !== []) {
            try {
                $this->dns->assertOnlyIpReferences($actorId, $oldIp, array_column($dns, 'recordId'));
            } catch (Throwable $exception) {
                if ($retryableReads && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                    throw $exception;
                }

                $issues[] = 'رکورد DNS دیگری در دامنه‌های مدیریت‌شده به IPv4 قبلی اشاره می‌کند؛ بررسی دستی لازم است.';
            }
            if ($newIp !== null) {
                try {
                    $this->dns->assertNoIpReferences($actorId, $newIp);
                } catch (Throwable $exception) {
                    if ($retryableReads && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                        throw $exception;
                    }

                    $issues[] = 'IPv4 جدید در یک رکورد DNS مدیریت‌شده دیگر استفاده شده است.';
                }
            }
        }

        // Never assume an unassigned Host or another Node belongs to this server.
        // Report collisions with known target endpoints instead of modifying them.
        foreach ($allNodes as $other) {
            if ($other['uuid'] === $uuid) {
                continue;
            }
            $peerAddress = $other['address'];
            $peerName = strtolower($peerAddress);
            if ($peerAddress === $oldIp
                || ($newIp !== null && $peerAddress === $newIp)
                || isset($addresses[$peerName])
                || isset($oldIpHostnames[$peerName])) {
                $issues[] = 'یک نود دیگر از آدرس وابسته به این سرور استفاده می‌کند.';
            }
        }
        foreach ($allHosts as $host) {
            if (isset($targetIds[$host['uuid']])) {
                continue;
            }
            if ($host['address'] === $oldIp || isset($addresses[strtolower($host['address'])])
                || ($newIp !== null && $host['address'] === $newIp)) {
                $issues[] = 'یک دامنه اتصال دیگر از آدرس مشترک استفاده می‌کند.';
            }
        }

        if (count($hosts) > 10 || count($dns) > 10 || $direct > 10) {
            $issues[] = 'تعداد وابستگی‌ها از محدوده بررسی امن فراتر است.';
        }
        if ($hosts === [] || $dns === []) {
            $issues[] = 'دامنه اتصال مرتبط با این نود شناسایی نشد؛ عضویت و تنظیمات را بررسی کنید.';
        }

        return [
            'cloudName' => $cloud['name'],
            'oldIp' => $oldIp,
            'newIp' => $newIp,
            'nodeName' => $nodeName,
            'nodeAddress' => $nodeAddress,
            'nodeResolution' => $cloud['nodeResolution'] ?? [],
            'nodeSnapshot' => $node,
            'hostInventory' => $allHosts,
            'peerInventory' => $allNodes,
            'hosts' => array_slice($hosts, 0, 10),
            'dns' => array_values(array_slice($dns, 0, 10)),
            'dnsSnapshots' => $dnsSnapshots,
            'issues' => array_values(array_unique($issues)),
            'ready' => $issues === [], 'standalone' => false,
            'affectedHostCount' => count($hosts),
            'directHostCount' => $direct,
            'otherNodeHostCount' => $explicitOther,
            'unassignedOtherCount' => $unassignedUnrelated,
            'ambiguousHostCount' => $ambiguous,
            'sharedHostCount' => $shared,
            'domainMatchedHostCount' => $domainMatched,
        ];
    }

    /**
     * Inspect only one unique editable A record in a trusted Cloudflare zone.
     * Do not silently assume missing/ambiguous records are safe to transfer.
     *
     * @param  array<string,array<string,mixed>>  $dns
     * @param  list<string>  $issues
     * @param  array<string,array<string,mixed>>  $dnsSnapshots
     */
    private function addDns(
        int $actorId,
        string $hostname,
        string $oldIp,
        array &$dns,
        array &$issues,
        array &$dnsSnapshots,
        bool $management = false,
        bool $retryableReads = false,
    ): void {
        $key = strtolower($hostname);
        if (isset($dns[$key])) {
            return;
        }
        try {
            $snapshot = $this->dns->replacementRecord($actorId, $hostname);
            $record = $snapshot['record'];
            $recordId = $record['id'] ?? null;
            if (! is_string($recordId) || preg_match('/\A[a-f0-9]{32}\z/D', $recordId) !== 1) {
                throw new RuntimeException('Invalid DNS record identity.');
            }
            $dnsSnapshots[$recordId] = $snapshot;
            if ($record['content'] !== $oldIp) {
                $issues[] = 'یک رکورد DNS به IPv4 قبلی سرور اشاره نمی‌کند.';
            }
            if ($management && $record['proxied'] !== false) {
                $issues[] = 'رکورد مدیریت نود باید در حالت DNS Only باشد.';
            }
            $dns[$key] = [
                'recordId' => $record['id'],
                'hostname' => $record['name'],
                'ipv4' => $record['content'],
                'proxied' => $record['proxied'],
                'matched' => $record['content'] === $oldIp,
            ];
        } catch (Throwable $exception) {
            if ($retryableReads && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                throw $exception;
            }

            $issues[] = 'یکی از رکوردهای DNS قابل بررسی یا دارای مالکیت قطعی نیست.';
        }
    }
}
