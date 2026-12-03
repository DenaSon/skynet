<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * @phpstan-type IpRow array{id:int,address:string,health:int,firstSeen:string,lastSeen:string,checkedAt:?string,active:bool,manualAddedAt:?string,manualHealth:?int}
 * @phpstan-type AssignmentRow array{id:int,type:string,resource:string,assignedAt:string,releasedAt:?string}
 * @phpstan-type Detail array{ip:IpRow,items:list<AssignmentRow>,next:?int}
 */
final readonly class ReadNetworkIpRegistry
{
    private const PAGE_SIZE = 8;

    private const BANK_MEMBERSHIP = "(manual_added_at IS NOT NULL OR EXISTS (SELECT 1 FROM network_ip_assignments WHERE network_ip_id = network_ips.id AND resource_type = 'node_management'))";

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private NetworkIpRegistry $registry,
    ) {}

    /** @return array{items:list<IpRow>,next:?int,total:?int,assigned:?int} */
    public function page(int $actorId, int $before = 0): array
    {
        $this->access->handle($actorId);
        $this->validateCursor($before);

        $query = DB::table('network_ips')
            ->select(['id', 'address', 'health_status', 'first_seen_at', 'last_seen_at', 'last_checked_at', 'manual_added_at', 'manual_health_status'])
            ->selectRaw('EXISTS (SELECT 1 FROM network_ip_assignments WHERE network_ip_id = network_ips.id AND resource_type = \'node_management\' AND active = 1) AS is_assigned');
        $query->whereRaw(self::BANK_MEMBERSHIP);
        if ($before > 0) {
            $query->where('id', '<', $before);
        }

        $rows = $query->orderByDesc('id')->limit(self::PAGE_SIZE + 1)->get();
        $items = $rows->take(self::PAGE_SIZE)->map(fn (object $row): array => $this->ipRow($row))->values()->all();

        return [
            'items' => $items,
            'next' => $rows->count() > self::PAGE_SIZE ? $items[self::PAGE_SIZE - 1]['id'] : null,
            'total' => $before === 0 ? DB::table('network_ips')->whereRaw(self::BANK_MEMBERSHIP)->count() : null,
            'assigned' => $before === 0 ? DB::table('network_ip_assignments')->where('resource_type', NetworkIpRegistry::NODE_RESOURCE)->where('active', 1)->distinct()->count('network_ip_id') : null,
        ];
    }

    /** @return Detail|null */
    public function search(int $actorId, string $address): ?array
    {
        $this->access->handle($actorId);
        $id = $this->registry->findId($address);

        return $id === null ? null : $this->readDetail($id, 0);
    }

    /** @return Detail|null */
    public function detail(int $actorId, int $id, int $before = 0): ?array
    {
        $this->access->handle($actorId);
        $this->validateCursor($before);
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid network IP ID.');
        }

        return $this->readDetail($id, $before);
    }

    /** @return Detail|null */
    private function readDetail(int $id, int $before): ?array
    {
        $row = DB::table('network_ips')->where('id', $id)->whereRaw(self::BANK_MEMBERSHIP)
            ->select(['id', 'address', 'health_status', 'first_seen_at', 'last_seen_at', 'last_checked_at', 'manual_added_at', 'manual_health_status'])
            ->selectRaw('EXISTS (SELECT 1 FROM network_ip_assignments WHERE network_ip_id = network_ips.id AND resource_type = \'node_management\' AND active = 1) AS is_assigned')
            ->first();
        if ($row === null) {
            return null;
        }

        $query = DB::table('network_ip_assignments')->where('network_ip_id', $id)
            ->where('resource_type', NetworkIpRegistry::NODE_RESOURCE);
        if ($before > 0) {
            $query->where('id', '<', $before);
        }
        $rows = $query->orderByDesc('id')->limit(self::PAGE_SIZE + 1)
            ->get(['id', 'resource_type', 'resource_id', 'assigned_at', 'released_at']);
        $items = $rows->take(self::PAGE_SIZE)->map(static fn (object $assignment): array => [
            'id' => (int) $assignment->id,
            'type' => (string) $assignment->resource_type,
            'resource' => (string) $assignment->resource_id,
            'assignedAt' => (string) $assignment->assigned_at,
            'releasedAt' => $assignment->released_at === null ? null : (string) $assignment->released_at,
        ])->values()->all();

        return [
            'ip' => $this->ipRow($row),
            'items' => $items,
            'next' => $rows->count() > self::PAGE_SIZE ? $items[self::PAGE_SIZE - 1]['id'] : null,
        ];
    }

    /** @return IpRow */
    private function ipRow(object $row): array
    {
        $address = inet_ntop((string) $row->address);
        if ($address === false) {
            throw new RuntimeException('Invalid stored network IP.');
        }

        return [
            'id' => (int) $row->id,
            'address' => $address,
            'health' => (int) $row->health_status,
            'firstSeen' => (string) $row->first_seen_at,
            'lastSeen' => (string) $row->last_seen_at,
            'checkedAt' => $row->last_checked_at === null ? null : (string) $row->last_checked_at,
            'active' => (bool) $row->is_assigned,
            'manualAddedAt' => $row->manual_added_at === null ? null : (string) $row->manual_added_at,
            'manualHealth' => $row->manual_health_status === null ? null : (int) $row->manual_health_status,
        ];
    }

    private function validateCursor(int $before): void
    {
        if ($before < 0) {
            throw new InvalidArgumentException('Invalid network IP cursor.');
        }
    }
}
