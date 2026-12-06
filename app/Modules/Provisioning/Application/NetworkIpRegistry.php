<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Local IP registry. Assignments record observed resource associations,
 * not ownership, availability or permission to change a remote resource.
 */
final class NetworkIpRegistry
{
    public const NODE_RESOURCE = 'node_management';

    public const INGRESS_RESOURCE = 'floating_ingress';

    public const BANK_MEMBERSHIP = "(manual_added_at IS NOT NULL OR EXISTS (SELECT 1 FROM network_ip_assignments WHERE network_ip_id = network_ips.id AND resource_type IN ('node_management', 'floating_ingress')))";

    public const HEALTH_UNKNOWN = 0;

    public const HEALTH_CLEAR = 1;

    public const HEALTH_POSSIBLE = 2;

    public const HEALTH_LIKELY = 3;

    public function findId(string $address): ?int
    {
        return $this->findPacked($this->pack($address));
    }

    public function register(string $address): int
    {
        return $this->registerPacked($this->pack($address));
    }

    /** @param list<string> $addresses
     * @return array{new:int,duplicates:int}
     */
    public function previewManual(array $addresses): array
    {
        $packed = $this->packManualAddresses($addresses);
        $identities = array_map(fn (string $value): Expression => $this->binaryLiteral($value), array_values($packed));
        $existing = DB::table('network_ips')->whereIn('address', $identities)
            ->whereRaw(self::BANK_MEMBERSHIP)->count();
        $new = count($packed) - $existing;

        return ['new' => $new, 'duplicates' => count($addresses) - $new];
    }

    /**
     * Explicit manual membership; never create an assignment or overwrite an
     * existing bank record or regional observation. Validate the entire batch.
     *
     * @param  list<string>  $addresses
     * @return array{added:int,duplicates:int}
     */
    public function registerManual(array $addresses, int $health): array
    {
        if (! in_array($health, [self::HEALTH_UNKNOWN, self::HEALTH_CLEAR, self::HEALTH_LIKELY], true)) {
            throw new InvalidArgumentException('Invalid manual IP batch.');
        }

        $packed = $this->packManualAddresses($addresses);
        // Consistent write order for overlapping batches.
        ksort($packed, SORT_STRING);

        return DB::transaction(function () use ($packed, $addresses, $health): array {
            $now = now();
            $rows = [];
            $identities = [];
            foreach ($packed as $value) {
                $identity = $this->binaryLiteral($value);
                $identities[] = $identity;
                $rows[] = [
                    'address' => $identity,
                    'health_status' => self::HEALTH_UNKNOWN,
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            // Existing rows receive a no-op conflict update. No timestamps or
            // health evidence are changed by duplicates.
            DB::table('network_ips')->upsert($rows, ['address'], ['address']);
            $added = DB::table('network_ips')->whereIn('address', $identities)
                ->whereNull('manual_added_at')
                ->whereNotExists(function ($query): void {
                    $query->selectRaw('1')->from('network_ip_assignments')
                        ->whereColumn('network_ip_id', 'network_ips.id')
                        ->whereIn('resource_type', [self::NODE_RESOURCE, self::INGRESS_RESOURCE]);
                })
                ->update(['manual_added_at' => $now, 'manual_health_status' => $health, 'updated_at' => $now]);

            return ['added' => $added, 'duplicates' => count($addresses) - $added];
        });
    }

    /**
     * Replaying an active IP/resource pair returns the existing assignment.
     * Sharing an IP across different resources is allowed.
     */
    public function assign(string $address, string $resourceType, string $resourceId): int
    {
        $packed = $this->pack($address);
        $this->validateResource($resourceType, $resourceId);

        return DB::transaction(function () use ($packed, $resourceType, $resourceId): int {
            $ipId = $this->registerPacked($packed);
            $identity = [
                'network_ip_id' => $ipId,
                'resource_type' => $resourceType,
                'resource_id' => $this->binaryLiteral($resourceId),
                'active' => 1,
            ];

            DB::table('network_ip_assignments')->upsert(
                [$identity + ['assigned_at' => now()]],
                array_keys($identity),
                ['active'],
            );

            $id = DB::table('network_ip_assignments')->useWritePdo()->where($identity)->value('id');

            if ($id === null) {
                throw new RuntimeException('Network IP assignment could not be read.');
            }

            return (int) $id;
        });
    }

    /**
     * Release only the exact assignment, never a later reuse of the address.
     */
    public function release(int $assignmentId): bool
    {
        if ($assignmentId < 1) {
            throw new InvalidArgumentException('Invalid network IP assignment ID.');
        }

        return DB::table('network_ip_assignments')
            ->where('id', $assignmentId)
            ->where('active', 1)
            ->update(['active' => null, 'released_at' => now()]) === 1;
    }

    /**
     * Capture a verified single-primary-address observation from an existing
     * operation. Use a dedicated resource type for each single-address role.
     * A known previous literal is retained, without inventing allocation dates.
     * Registry failures must never change the outcome of an upstream mutation.
     */
    public function capturePrimary(string $resourceType, string $resourceId, string $address, ?string $previousAddress = null): void
    {
        try {
            $this->validateResource($resourceType, $resourceId);
            DB::transaction(function () use ($resourceType, $resourceId, $address, $previousAddress): void {
                $isIp = filter_var($address, FILTER_VALIDATE_IP) !== false;
                if (! $isIp && filter_var($address, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                    throw new InvalidArgumentException('Invalid observed primary address.');
                }

                if ($previousAddress !== null && filter_var($previousAddress, FILTER_VALIDATE_IP) !== false
                    && (! $isIp || $this->pack($previousAddress) !== $this->pack($address))) {
                    $this->register($previousAddress);
                }

                $assignmentId = $isIp ? $this->assign($address, $resourceType, $resourceId) : null;
                $previous = DB::table('network_ip_assignments')
                    ->where('resource_type', $resourceType)
                    ->where('resource_id', $this->binaryLiteral($resourceId))
                    ->where('active', 1);

                if ($assignmentId !== null) {
                    $previous->where('id', '<>', $assignmentId);
                }

                $previous->update(['active' => null, 'released_at' => now()]);
            });
        } catch (Throwable $exception) {
            Log::warning('network_ip_registry.capture_failed', ['exception_type' => $exception::class]);
        }
    }

    /**
     * Real Node history, with independent manual registration when present.
     * Retain the existing snapshot shape for Node-only records.
     *
     * @return array{count:int,resource:?string,assignedAt:?string,releasedAt:?string,health:int,checkedAt:?string,manualAddedAt?:string,manualHealth?:int}|null
     */
    public function nodeHistory(string $address): ?array
    {
        $ip = DB::table('network_ips')->useWritePdo()->where('address', $this->binaryLiteral($this->pack($address)))
            ->first(['id', 'health_status', 'last_checked_at', 'manual_added_at', 'manual_health_status']);
        if ($ip === null) {
            return null;
        }

        $query = DB::table('network_ip_assignments')->where('network_ip_id', $ip->id)
            ->where('resource_type', self::NODE_RESOURCE);
        $latest = (clone $query)->orderByDesc('id')->first();
        if ($latest === null && $ip->manual_added_at === null) {
            return null;
        }

        $history = [
            'count' => $latest === null ? 0 : $query->count(),
            'resource' => $latest === null ? null : (string) $latest->resource_id,
            'assignedAt' => $latest === null ? null : (string) $latest->assigned_at,
            'releasedAt' => $latest === null || $latest->released_at === null ? null : (string) $latest->released_at,
            'health' => (int) $ip->health_status,
            'checkedAt' => $ip->last_checked_at === null ? null : (string) $ip->last_checked_at,
        ];
        if ($ip->manual_added_at !== null) {
            $history['manualAddedAt'] = (string) $ip->manual_added_at;
            $history['manualHealth'] = (int) $ip->manual_health_status;
        }

        return $history;
    }

    /** Check the exact active assignment, including addresses shared by Nodes. */
    public function hasActiveNode(string $address, string $uuid): bool
    {
        $id = $this->findId($address);

        return $id !== null && DB::table('network_ip_assignments')->useWritePdo()->where('network_ip_id', $id)
            ->where('resource_type', self::NODE_RESOURCE)->where('resource_id', $this->binaryLiteral($uuid))
            ->where('active', 1)->whereNull('released_at')->exists();
    }

    /** Release the recorded Node associations only after verified deletion. */
    public function releaseNode(string $uuid): void
    {
        try {
            DB::table('network_ip_assignments')->where('resource_type', self::NODE_RESOURCE)
                ->where('resource_id', $this->binaryLiteral($uuid))->where('active', 1)
                ->update(['active' => null, 'released_at' => now()]);
        } catch (Throwable $exception) {
            Log::warning('network_ip_registry.release_failed', ['exception_type' => $exception::class]);
        }
    }

    /** Separate ingress allocation; never replace the Node management record. */
    public function hasActiveIngress(string $address, int $floatingId): bool
    {
        $id = $this->findId($address);

        return $id !== null && DB::table('network_ip_assignments')->useWritePdo()
            ->where('network_ip_id', $id)->where('resource_type', self::INGRESS_RESOURCE)
            ->where('resource_id', $this->binaryLiteral((string) $floatingId))->where('active', 1)->exists();
    }

    /** @return array{health:int,checkedAt:?string,releasedAt:null}|null */
    public function ingressHistory(string $address, int $floatingId): ?array
    {
        if (! $this->hasActiveIngress($address, $floatingId)) {
            return null;
        }
        $ip = DB::table('network_ips')->useWritePdo()->where('id', $this->findId($address))->first();

        return $ip === null ? null : ['health' => (int) $ip->health_status,
            'checkedAt' => $ip->last_checked_at === null ? null : (string) $ip->last_checked_at, 'releasedAt' => null];
    }

    public function releaseIngress(string $address, int $floatingId): void
    {
        $id = $this->findId($address);
        if ($id !== null) {
            DB::table('network_ip_assignments')->where('network_ip_id', $id)
                ->where('resource_type', self::INGRESS_RESOURCE)
                ->where('resource_id', $this->binaryLiteral((string) $floatingId))->where('active', 1)
                ->update(['active' => null, 'released_at' => now()]);
        }
    }

    /**
     * Record the latest regional TCP round for the actual tested IP, not the
     * Node UUID or its incident state. No allocation is inferred from a probe.
     */
    public function recordRegionalObservation(string $address, string $round, DateTimeInterface $observedAt): void
    {
        try {
            $status = match ($round) {
                'clear' => self::HEALTH_CLEAR,
                'possible' => self::HEALTH_POSSIBLE,
                'likely' => self::HEALTH_LIKELY,
                'unknown' => self::HEALTH_UNKNOWN,
                default => throw new InvalidArgumentException('Invalid regional observation.'),
            };
            $observed = CarbonImmutable::instance($observedAt)->utc()->startOfSecond();
            $id = $this->findId($address);
            if ($id === null || ! DB::table('network_ip_assignments')->where('network_ip_id', $id)
                ->whereIn('resource_type', [self::NODE_RESOURCE, self::INGRESS_RESOURCE])->exists()) {
                return;
            }

            DB::table('network_ips')->where('id', $id)
                ->where(function ($query) use ($observed): void {
                    $query->whereNull('last_checked_at')->orWhere('last_checked_at', '<', $observed);
                })->update([
                    'health_status' => $status,
                    'last_checked_at' => $observed,
                    'updated_at' => now(),
                ]);
        } catch (Throwable $exception) {
            Log::warning('network_ip_registry.observation_failed', ['exception_type' => $exception::class]);
        }
    }

    private function validateResource(string $resourceType, string $resourceId): void
    {
        if (preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/', $resourceType) !== 1
            || preg_match('/\A[\x21-\x7e]{1,128}\z/', $resourceId) !== 1) {
            throw new InvalidArgumentException('Invalid network IP resource identity.');
        }
    }

    private function registerPacked(string $packed): int
    {
        $now = now();

        DB::table('network_ips')->upsert([[
            'address' => $this->binaryLiteral($packed),
            'health_status' => self::HEALTH_UNKNOWN,
            'first_seen_at' => $now,
            'last_seen_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]], ['address'], ['last_seen_at', 'updated_at']);

        $id = $this->findPacked($packed);
        if ($id === null) {
            throw new RuntimeException('Network IP could not be read.');
        }

        return $id;
    }

    private function findPacked(string $packed): ?int
    {
        $id = DB::table('network_ips')->useWritePdo()
            ->where('address', $this->binaryLiteral($packed))
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /** @param list<string> $addresses
     * @return array<array-key,string>
     */
    private function packManualAddresses(array $addresses): array
    {
        if ($addresses === [] || count($addresses) > 50) {
            throw new InvalidArgumentException('Invalid manual IP batch.');
        }
        $packed = [];
        foreach ($addresses as $address) {
            $value = $this->pack($address);
            $packed[bin2hex($value)] = $value;
        }

        return $packed;
    }

    private function pack(string $address): string
    {
        $address = trim($address, " \t\r\n");
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('Invalid IP address.');
        }

        $packed = inet_pton($address);
        if ($packed === false) {
            throw new InvalidArgumentException('Invalid IP address.');
        }

        // IPv4-mapped IPv6 denotes the same IPv4 address.
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return substr($packed, 12);
        }

        return $packed;
    }

    private function binaryLiteral(string $value): Expression
    {
        // Hex contains only [0-9a-f]. The standard literal is binary on both
        // MySQL and SQLite, unlike PDO's default string parameter on SQLite.
        return DB::raw("X'".bin2hex($value)."'");
    }
}
