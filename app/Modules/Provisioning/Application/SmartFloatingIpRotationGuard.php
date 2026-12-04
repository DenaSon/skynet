<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Protect only targets of a confirmed, unresolved smart rotation. */
final class SmartFloatingIpRotationGuard
{
    public static function assertFree(
        ?int $serverId = null,
        ?int $floatingId = null,
        ?string $address = null,
        ?string $nodeUuid = null,
        ?string $hostUuid = null,
        ?int $except = null,
    ): void {
        if (! Schema::hasTable('arianet_cloud_floating_operations')) {
            return;
        }

        $query = DB::table('arianet_cloud_floating_operations')->useWritePdo()
            ->where('operation', 'rotation')->whereNotNull('active_key')->where('status', '!=', 'prepared');
        if ($except !== null) {
            $query->where('id', '!=', $except);
        }
        foreach ($query->cursor() as $row) {
            $state = json_decode($row->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $plan = $state['plan'] ?? [];
            // The provider receipt can exist before the parent has observed
            // the purchased ID. Protect that resource during the gap as well.
            $receiptId = $state['receipts']['purchasing'] ?? ($row->status === 'purchasing' ? ($state['childId'] ?? null) : null);
            $purchased = $floatingId !== null && is_int($receiptId)
                ? DB::table('arianet_cloud_floating_operations')->where('id', $receiptId)->where('operation', 'create')->value('floating_id')
                : null;
            $addresses = [$state['primaryIp'] ?? null, $state['currentIp'] ?? null, $state['newIp'] ?? null,
                $plan['node']['address'] ?? null, ...array_column($plan['nodes'] ?? [], 'address'), ...array_column($plan['hosts'] ?? [], 'address'),
                ...array_column($plan['dnsRecords'] ?? [], 'hostname')];
            if (($serverId !== null && ($state['serverId'] ?? null) === $serverId)
                || ($floatingId !== null && in_array($floatingId, [$state['sourceId'] ?? null, $state['newFloatingId'] ?? null, $purchased === null ? null : (int) $purchased], true))
                || ($address !== null && in_array(strtolower($address), array_map('strtolower', array_filter($addresses, 'is_string')), true))
                || ($nodeUuid !== null && in_array(strtolower($nodeUuid), [$state['uuid'] ?? null, ...array_column($plan['nodes'] ?? [], 'uuid'), ...array_column($plan['ingressNodes'] ?? [], 'uuid')], true))
                || ($hostUuid !== null && in_array(strtolower($hostUuid), array_column($plan['hosts'] ?? [], 'uuid'), true))) {
                throw new RuntimeException('A smart Floating IPv4 rotation requires attention.');
            }
        }
    }
}
