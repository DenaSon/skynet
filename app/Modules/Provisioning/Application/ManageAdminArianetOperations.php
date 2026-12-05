<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudReadClient;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteClient;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteRejected;
use App\Support\CriticalOperationLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/** Single-use, durable Cloud operations; provider outcomes are reconciled by GET only. */
final readonly class ManageAdminArianetOperations
{
    private const TABLE = 'arianet_cloud_operations';

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private ArianetCloudReadClient $read,
        private ArianetCloudWriteClient $write,
        private ManageAdminArianetCloudLinks $links,
        private ManageAdminNodes $nodes,
        private ManageAdminHosts $hosts,
        private ManageCloudflareDns $dns,
        private PreviewAdminArianetPurchase $catalog,
        private ReadAdminArianetCloud $inventory,
    ) {}

    public function enabled(): bool
    {
        return config('services.arianet_cloud.operations_enabled') === true
            && filled(config('services.arianet_cloud.read_token'));
    }

    public function maintenanceEnabled(): bool
    {
        return $this->enabled() && config('services.arianet_cloud.maintenance_enabled') === true;
    }

    /** @return list<array{value:string,label:string}> */
    public function choices(int $actor, int $serverId, string $operation): array
    {
        $this->access->handle($actor);
        if (! $this->maintenanceEnabled() || ! in_array($operation, ['rebuild', 'change_plan'], true)) {
            throw new RuntimeException('Cloud maintenance is disabled.');
        }
        $server = $this->read->server($serverId)['data'];
        if (($server['id'] ?? null) !== $serverId || ! is_string($server['datacenter'] ?? null)
            || ! is_int($server['plan_id'] ?? null)) {
            throw new RuntimeException('Cloud server identity cannot be verified.');
        }
        if ($operation === 'rebuild') {
            if (! is_int($server['disk_gb'] ?? null)) {
                throw new RuntimeException('Existing disk size cannot be verified.');
            }
            $images = $this->catalog->imagesForDisk($actor, $server['datacenter'], $server['disk_gb']);

            return array_map(static fn (array $image): array => ['value' => $image['image'], 'label' => $image['name']], $images);
        }
        if (! in_array($server['status'] ?? null, ['off', 'stopped', 'powered_off', 'poweredoff'], true)) {
            throw new RuntimeException('Stop the server before changing its plan.');
        }
        $current = $this->catalog->plan($actor, $server['datacenter'], $server['plan_id'], orderable: false);
        $rows = $this->read->plans($server['datacenter'])['data'];
        if (! array_is_list($rows) || count($rows) > 200) {
            throw new RuntimeException('Cloud plan catalog is unverified.');
        }
        $choices = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_int($row['id'] ?? null) || $row['id'] < 1 || $row['id'] === $current['id']
                || ($row['datacenter'] ?? null) !== $server['datacenter']
                || ($row['is_active'] ?? null) !== true || ($row['availability']['available'] ?? null) !== true
                || ($row['currency'] ?? null) !== 'IRR'
                || ! is_int($row['vcpu'] ?? null) || ! is_int($row['ram_mb'] ?? null) || ! is_int($row['disk_gb'] ?? null)
                || $row['vcpu'] < $current['cores'] || $row['ram_mb'] < $current['memoryMb'] || $row['disk_gb'] < $current['diskGb']
                || ! is_int($server['disk_gb'] ?? null) || $row['disk_gb'] < $server['disk_gb']
                || ! is_int($row['hourly_price'] ?? null) || $row['hourly_price'] < $current['hourlyRials']
                || ! is_int($row['monthly_price'] ?? null) || $row['monthly_price'] < $current['monthlyRials']) {
                continue;
            }
            $choices[] = [
                'value' => (string) $row['id'],
                'label' => $row['vcpu'].' vCPU · '.$row['ram_mb'].' MB RAM · '.$row['disk_gb'].' GB Disk',
            ];
        }

        return $choices;
    }

    /** @return list<string> */
    public static function available(string $state): array
    {
        return match ($state) {
            'running' => ['shutdown', 'reboot'],
            'off', 'stopped', 'powered_off', 'poweredoff' => ['poweron'],
            default => [],
        };
    }

    /** A per-IP coordination lease, not a global operational lock. */
    public static function hostLock(string $ip): string
    {
        return 'arianet:host-operation:'.$ip;
    }

    /** Only an active installation protects the address; NW-05 receipts are not locks. */
    public static function assertHostAvailable(string $ip): void
    {
        $install = Cache::get('nw02:active-host:'.$ip) ?? Cache::get('nw02:host:'.$ip);
        if (is_string($install)) {
            $state = Cache::get('nw02:status:'.$install);
            if (! is_array($state) || in_array($state['state'] ?? null, ['queued', 'launching', 'started', 'installing', 'starting', 'pending', 'uncertain'], true)) {
                throw new RuntimeException('A Node installation is active for this address.');
            }
        }
    }

    /** Check the Cloud journal pointer when entering a Node workflow. */
    public static function assertNoHostOperation(string $ip, ?int $rotationId = null, ?int $verifiedServerId = null): void
    {
        SmartFloatingIpRotationGuard::assertFree(address: $ip, except: $rotationId);
        if (Schema::hasTable(self::TABLE)) {
            // Reuse the database cache, not the short-lived workflow cache.
            // The exact journal row, rather than the pointer's age, determines protection.
            $operationId = Cache::store('database')->get('ari9:host:'.$ip);
            if (is_int($operationId) && DB::table(self::TABLE)->where('id', $operationId)
                ->whereNotNull('active_server_id')->where('status', '!=', 'prepared')->exists()) {
                throw new RuntimeException('A Cloud server operation is awaiting review.');
            }
        }
        if (! Schema::hasTable('arianet_cloud_ipv4_changes')) {
            return;
        }
        $changes = DB::table('arianet_cloud_ipv4_changes')->useWritePdo()->whereNotNull('active_server_id')
            ->where('status', '!=', 'prepared')
            ->where(function (Builder $query) use ($ip): void {
                $query->where('old_ipv4', $ip)->orWhere('new_ipv4', $ip);
            })->get();
        foreach ($changes as $change) {
            if ($verifiedServerId !== null && (int) $change->cloud_server_id !== $verifiedServerId
                && self::retireMissingIpv4Coordination($change)) {
                continue;
            }

            throw new RuntimeException('A Cloud IPv4 change is awaiting review.');
        }
    }

    /**
     * Only callers with a freshly verified current server may retire a
     * historical address conflict. An authoritative missing-server response,
     * not list absence or age alone, is required. Preserve every journal field
     * and prevent a concurrent coordination claim from being superseded.
     */
    private static function retireMissingIpv4Coordination(object $change): bool
    {
        if ($change->status !== 'awaiting_coordination'
            || (int) $change->active_server_id !== (int) $change->cloud_server_id) {
            return false;
        }
        $checkpoint = $change->coordination_state;
        if ($checkpoint !== null) {
            $state = json_decode($checkpoint, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($state)) {
                return false;
            }
            $legacy = in_array($state['version'] ?? null, [1, 2], true);
            $pending = ChangeAdminArianetIpv4::pendingAutomatic($checkpoint) !== null;
            if (! $legacy && ! $pending && (! ChangeAdminArianetIpv4::isAutomatic($checkpoint)
                || ! is_array($state['steps'] ?? null) || $state['steps'] === [])) {
                return false;
            }
            if (isset($state['steps']) && ! is_array($state['steps'])) {
                return false;
            }
            foreach ($state['steps'] ?? [] as $index => $step) {
                if (! is_array($step)) {
                    return false;
                }
                if (($step['state'] ?? null) === 'uncertain'
                    && ($state['stage'] ?? null) === 'historical_reviewed'
                    && ($state['historicalReviewedStep'] ?? null) === $index
                    && ChangeAdminArianetIpv4::isAutomatic($checkpoint)) {
                    // Exact target observed by the owner after a confirmed
                    // missing-server review; preserve the original claim.
                    continue;
                }
                if (! in_array($step['state'] ?? null, ['ready', 'verified'], true)) {
                    return false;
                }
            }
        }
        if (! app(ArianetCloudReadClient::class)->serverMissing((int) $change->cloud_server_id)) {
            return false;
        }
        $query = DB::table('arianet_cloud_ipv4_changes')->where('id', $change->id)
            ->where('status', 'awaiting_coordination')->where('active_server_id', $change->active_server_id)
            ->where('updated_at', $change->updated_at);
        if ($checkpoint === null) {
            $query->whereNull('coordination_state');
        } elseif (DB::connection()->getDriverName() === 'mysql') {
            $query->whereRaw('coordination_state = CAST(? AS JSON)', [$checkpoint]);
        } else {
            $query->where('coordination_state', $checkpoint);
        }

        return $query->update(['status' => 'superseded', 'active_server_id' => null, 'updated_at' => now()]) === 1;
    }

    /** Original purchase stays immutable; only a completed upgrade can supersede its plan. */
    public static function verifiedPlan(int $serverId, int $original): int
    {
        if (! Schema::hasTable(self::TABLE)) {
            return $original;
        }
        $target = DB::table(self::TABLE)->where('server_id', $serverId)->where('operation', 'change_plan')
            ->where('status', 'completed')->latest('id')->value('target');

        return is_string($target) && ctype_digit($target) && (int) $target > 0 ? (int) $target : $original;
    }

    /** Prevent IPv4 changes even when operations are switched off after a write. */
    public static function assertNoActive(int $serverId, ?int $rotationId = null): void
    {
        SmartFloatingIpRotationGuard::assertFree(serverId: $serverId, except: $rotationId);
        if (! Schema::hasTable(self::TABLE)) {
            if (config('services.arianet_cloud.operations_enabled') === true) {
                throw new RuntimeException('Cloud operations migration is missing.');
            }

            return;
        }

        if (DB::table(self::TABLE)->where('active_server_id', $serverId)
            ->where(function (Builder $query): void {
                $query->where('status', '!=', 'prepared')->orWhere('expires_at', '>=', now());
            })->exists()) {
            throw new RuntimeException('A Cloud server operation is awaiting review.');
        }
    }

    /** @return array{token:string,snapshot:array<string,mixed>} */
    public function prepare(int $actor, int $serverId, string $operation, string $target = ''): array
    {
        $this->access->handle($actor);
        $this->guard();

        return Cache::lock('arianet:ipv4:'.$serverId, 600)->block(2, function () use ($actor, $serverId, $operation, $target): array {
            $snapshot = $this->snapshot($actor, $serverId, $operation, $target);
            $token = bin2hex(random_bytes(12));
            DB::transaction(function () use ($actor, $serverId, $operation, $snapshot, $token, $target): void {
                $active = DB::table(self::TABLE)->where('active_server_id', $serverId)->lockForUpdate()->first();
                if ($active !== null) {
                    if ($active->status !== 'prepared' || now()->lessThanOrEqualTo($active->expires_at)) {
                        throw new RuntimeException('A previous operation requires review.');
                    }
                    $this->finish((int) $active->id, 'expired');
                }

                DB::table(self::TABLE)->insert([
                    'server_id' => $serverId,
                    'active_server_id' => $serverId,
                    'actor_user_id' => $actor,
                    'operation' => $operation,
                    'target' => $target === '' ? null : $target,
                    'token_hash' => hash('sha256', $token),
                    'snapshot_hash' => self::fingerprint($snapshot),
                    'status' => 'prepared',
                    'expires_at' => now()->addMinutes(10),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });

            return ['token' => $token, 'snapshot' => $snapshot];
        });
    }

    public function confirm(int $actor, int $serverId, string $token): void
    {
        $this->access->handle($actor);
        $this->guard();

        Cache::lock('arianet:ipv4:'.$serverId, 600)->block(2, function () use ($actor, $serverId, $token): void {
            $row = $this->prepared($actor, $serverId, $token);
            if (now()->greaterThanOrEqualTo($row->expires_at)) {
                $this->expirePrepared((int) $row->id);
                throw new RuntimeException('Cloud operation confirmation expired.');
            }
            try {
                // This read only locates the IP lock; it does not authorize a write.
                $server = $this->read->server($serverId)['data'];
                $ip = $server['ipv4'] ?? null;
                if (($server['id'] ?? null) !== $serverId || ! is_string($ip)
                    || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                    throw new RuntimeException('Cloud server address cannot be verified.');
                }
            } catch (Throwable) {
                $this->expirePrepared((int) $row->id);
                throw new RuntimeException('Cloud preflight changed; review a fresh request.');
            }

            Cache::lock(self::hostLock($ip), 600)->block(2, function () use ($actor, $serverId, $row, $ip): void {
                try {
                    // Recheck the complete dependency snapshot after acquiring the IP lock.
                    $snapshot = $this->snapshot($actor, $serverId, $row->operation, $row->target ?? '');
                    if ($snapshot['ipv4'] !== $ip) {
                        throw new RuntimeException('Cloud preflight changed; review a fresh request.');
                    }
                    self::assertNoHostOperation($ip, verifiedServerId: $serverId);
                } catch (Throwable) {
                    $this->expirePrepared((int) $row->id);
                    throw new RuntimeException('Cloud preflight changed; review a fresh request.');
                }
                if ($snapshot['ipv4'] !== $ip || $row->snapshot_hash !== self::fingerprint($snapshot)) {
                    $this->expirePrepared((int) $row->id);
                    throw new RuntimeException('Cloud operation confirmation expired or changed.');
                }

                $this->dispatchConfirmed($actor, $serverId, $row, $ip);
            });
        });
    }

    private function expirePrepared(int $id): void
    {
        DB::table(self::TABLE)->where('id', $id)->where('status', 'prepared')->update([
            'status' => 'expired', 'active_server_id' => null, 'updated_at' => now(),
        ]);
    }

    private function dispatchConfirmed(int $actor, int $serverId, object $row, string $ip): void
    {
        $this->access->handle($actor);
        $this->guard();
        if (now()->greaterThanOrEqualTo($row->expires_at)) {
            $this->expirePrepared((int) $row->id);
            throw new RuntimeException('Cloud operation confirmation expired.');
        }
        DB::transaction(function () use ($row, $ip): void {
            if (DB::table(self::TABLE)->where('id', $row->id)->where('status', 'prepared')
                ->update(['status' => 'reserved', 'updated_at' => now()]) !== 1) {
                throw new RuntimeException('Confirmation already consumed.');
            }
            // A durable pointer is written before dispatch; terminal journal rows never block.
            if (! Cache::store('database')->forever('ari9:host:'.$ip, (int) $row->id)) {
                throw new RuntimeException('Cloud operation address protection could not be recorded.');
            }
        });

        try {
            $receipt = in_array($row->operation, ['rebuild', 'change_plan', 'delete'], true)
                ? $this->write->maintenanceAction($serverId, $row->operation, $row->target ?? '')
                : $this->write->powerAction($serverId, $row->operation);
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'status' => 'accepted', 'action_id' => $receipt['action_id'], 'updated_at' => now(),
            ]);
        } catch (ArianetCloudWriteRejected $exception) {
            $this->finish((int) $row->id, 'failed');
            CriticalOperationLog::failure('cloud_operation', 'cloud_write', ['operation_id' => (int) $row->id, 'server_id' => $serverId], $exception);
        } catch (Throwable $exception) {
            // A consumed confirmation is never sent again after an ambiguous outcome.
            DB::table(self::TABLE)->where('id', $row->id)->update([
                'status' => 'uncertain', 'updated_at' => now(),
            ]);
            CriticalOperationLog::failure('cloud_operation', 'cloud_write', ['operation_id' => (int) $row->id, 'server_id' => $serverId], $exception);
        }
    }

    public function cancel(int $actor, int $serverId, string $token): void
    {
        $this->access->handle($actor);
        Cache::lock('arianet:ipv4:'.$serverId, 600)->block(2, function () use ($actor, $serverId, $token): void {
            $row = $this->prepared($actor, $serverId, $token);
            $this->finish((int) $row->id, 'cancelled');
        });
    }

    /** Cancel only the current actor's never-dispatched preview, without a provider write. */
    public function discardPrepared(int $actor, int $serverId): void
    {
        $this->access->handle($actor);
        Cache::lock('arianet:ipv4:'.$serverId, 90)->block(2, function () use ($actor, $serverId): void {
            $this->access->handle($actor);
            if (DB::table(self::TABLE)->where('active_server_id', $serverId)
                ->where('actor_user_id', $actor)->where('status', 'prepared')
                ->update(['status' => 'cancelled', 'active_server_id' => null, 'updated_at' => now()]) !== 1) {
                throw new RuntimeException('No owned, undispatched preview to cancel.');
            }
        });
    }

    public function recent(int $actor): ?int
    {
        $this->access->handle($actor);
        if (! Schema::hasTable(self::TABLE)) {
            return null;
        }
        $id = DB::table(self::TABLE)->where('actor_user_id', $actor)->latest('id')->value('server_id');

        return $id === null ? null : (int) $id;
    }

    /** @return array{operation:string,status:string,actionId:int|null}|null */
    public function status(int $actor, int $serverId): ?array
    {
        $this->access->handle($actor);
        $row = DB::table(self::TABLE)->where('server_id', $serverId)->latest('id')->first();

        return $row === null ? null : [
            'operation' => $row->operation,
            'status' => $row->status,
            'actionId' => $row->action_id === null ? null : (int) $row->action_id,
        ];
    }

    public function reconcile(int $actor, int $serverId): void
    {
        $this->access->handle($actor);
        Cache::lock('arianet:ipv4:'.$serverId, 600)->block(2, function () use ($serverId): void {
            $row = DB::table(self::TABLE)->where('active_server_id', $serverId)->first();
            if ($row === null) {
                return;
            }
            if ($row->status === 'prepared' && now()->greaterThan($row->expires_at)) {
                $this->finish((int) $row->id, 'expired');

                return;
            }
            if ($row->status !== 'accepted' || $row->action_id === null) {
                return;
            }
            $action = $this->read->action((int) $row->action_id)['data'];
            if (($action['id'] ?? null) !== (int) $row->action_id
                || ($action['resource']['id'] ?? null) !== $serverId
                || ($action['resource']['type'] ?? null) !== 'server'
                || ($action['command'] ?? null) !== $row->operation) {
                throw new RuntimeException('Cloud action identity is unverified.');
            }
            if (($action['status'] ?? null) === 'error') {
                $this->finish((int) $row->id, 'failed');
                CriticalOperationLog::failure('cloud_operation', 'cloud_result', ['operation_id' => (int) $row->id, 'server_id' => $serverId], new RuntimeException('Cloud action reported failure.'));
            } elseif (($action['status'] ?? null) === 'success') {
                if ($row->operation === 'delete') {
                    if ($this->read->serverMissing($serverId)) {
                        $this->finish((int) $row->id, 'completed');
                    }

                    return;
                }
                $server = $this->read->server($serverId)['data'];
                if ($row->operation === 'change_plan') {
                    if (($server['id'] ?? null) === $serverId && ($server['plan_id'] ?? null) === (int) $row->target) {
                        $this->finish((int) $row->id, 'completed');
                    }

                    return;
                }
                if ($row->operation === 'rebuild') {
                    if (($server['id'] ?? null) === $serverId
                        && ($server['image'] ?? null) === $row->target
                        && in_array($server['status'] ?? null, ['running', 'off', 'stopped', 'powered_off', 'poweredoff'], true)) {
                        $this->finish((int) $row->id, 'completed');
                    }

                    return;
                }
                $status = $server['status'] ?? null;
                $expected = $row->operation === 'shutdown'
                    ? ['off', 'stopped', 'powered_off', 'poweredoff'] : ['running'];
                if (($server['id'] ?? null) === $serverId && in_array($status, $expected, true)) {
                    $this->finish((int) $row->id, 'completed');
                }
            }
        });
    }

    /**
     * An operator may close an unknown outcome only after reviewing the provider
     * panel. Verify a quiet provider and bind confirmation to this journal row.
     * This is not a success result and never retries the original request.
     *
     * @return array{token:string,actionId:int|null}
     */
    public function reviewUnknown(int $actor, int $serverId): array
    {
        $this->access->handle($actor);

        return Cache::lock('arianet:ipv4:'.$serverId, 90)->block(2, function () use ($actor, $serverId): array {
            $row = $this->unknownRow($serverId);
            $this->assertReviewable($row);
            $token = bin2hex(random_bytes(12));
            Cache::put('ari9:review:'.$actor.':'.$token, ['id' => (int) $row->id, 'serverId' => $serverId], now()->addMinutes(5));

            return ['token' => $token, 'actionId' => $row->action_id === null ? null : (int) $row->action_id];
        });
    }

    public function closeUnknown(int $actor, int $serverId, string $token): void
    {
        $this->access->handle($actor);
        if (preg_match('/\A[a-f0-9]{24}\z/D', $token) !== 1) {
            throw new RuntimeException('Invalid review confirmation.');
        }
        Cache::lock('arianet:ipv4:'.$serverId, 90)->block(2, function () use ($actor, $serverId, $token): void {
            $draft = Cache::pull('ari9:review:'.$actor.':'.$token);
            $row = $this->unknownRow($serverId);
            if ($draft !== ['id' => (int) $row->id, 'serverId' => $serverId]) {
                throw new RuntimeException('Review confirmation expired.');
            }
            $this->assertReviewable($row);
            $this->access->handle($actor);
            $this->finish((int) $row->id, 'reviewed');
        });
    }

    private function unknownRow(int $serverId): object
    {
        $row = DB::table(self::TABLE)->where('active_server_id', $serverId)->first();
        if ($row === null || ! in_array($row->status, ['reserved', 'uncertain', 'accepted'], true)
            || now()->lessThan(Carbon::parse($row->updated_at)->addMinutes(10))) {
            throw new RuntimeException('Operation is not ready for manual review.');
        }

        return $row;
    }

    private function assertReviewable(object $row): void
    {
        $serverId = (int) $row->server_id;
        if ($row->action_id !== null) {
            $action = $this->read->action((int) $row->action_id)['data'] ?? null;
            if (! is_array($action) || ($action['id'] ?? null) !== (int) $row->action_id
                || ($action['resource']['id'] ?? null) !== $serverId || ($action['resource']['type'] ?? null) !== 'server'
                || ($action['command'] ?? null) !== $row->operation
                || ! in_array($action['status'] ?? null, ['success', 'error', 'completed', 'failed'], true)) {
                throw new RuntimeException('The known provider action is not terminal.');
            }
        }
        if ($row->operation === 'delete' && $this->read->serverMissing($serverId)) {
            return;
        }
        $server = $this->read->server($serverId)['data'] ?? null;
        if (! is_array($server) || ($server['id'] ?? null) !== $serverId
            || ! in_array($server['status'] ?? null, ['running', 'off', 'stopped', 'powered_off', 'poweredoff'], true)
            || ($server['ip_change']['pending'] ?? false) !== false
            || ($server['locked'] ?? false) !== false) {
            throw new RuntimeException('Server is not in a stable state.');
        }
        $this->assertIdleActions($serverId);
    }

    /** Complete flat history or bounded provider pagination, without a 25-action lifetime limit.
     * @return list<array<string,mixed>>
     */
    private function actionInventory(int $serverId): array
    {
        $all = [];
        $seen = [];
        $pages = 1;
        for ($page = 1; $page <= $pages; $page++) {
            $response = $this->read->serverActions($serverId, $page, 25);
            $rows = $response['data'] ?? null;
            if (! is_array($rows) || ! array_is_list($rows)) {
                throw new RuntimeException('Cloud action list cannot be verified.');
            }
            if (array_key_exists('meta', $response)) {
                $meta = $response['meta']['pagination'] ?? null;
                if (! is_array($meta) || ($meta['page'] ?? null) !== $page
                    || ! is_int($meta['last_page'] ?? null) || $meta['last_page'] < 0
                    || $meta['last_page'] > 100 || count($rows) > 25
                    || ($page > 1 && max(1, $meta['last_page']) !== $pages)) {
                    throw new RuntimeException('Cloud action pagination cannot be verified.');
                }
                $pages = max(1, $meta['last_page']);
            } elseif ($page !== 1 || count($rows) > 2500) {
                throw new RuntimeException('Cloud action history cannot be verified.');
            }
            foreach ($rows as $row) {
                if (! is_array($row) || ! is_int($row['id'] ?? null) || $row['id'] < 1 || isset($seen[$row['id']])) {
                    throw new RuntimeException('Cloud action identity cannot be verified.');
                }
                $seen[$row['id']] = true;
                $all[] = $row;
            }
        }

        return $all;
    }

    /** Read-only complete provider history gate for other Cloud recovery actions. */
    public function assertIdleServerActions(int $actorId, int $serverId): void
    {
        $this->access->handle($actorId);
        $this->assertIdleActions($serverId);
    }

    private function assertIdleActions(int $serverId): void
    {
        foreach ($this->actionInventory($serverId) as $action) {
            if (! in_array($action['status'] ?? null, ['success', 'error', 'completed', 'failed'], true)) {
                throw new RuntimeException('Cloud server has an unfinished action.');
            }
        }
    }

    /** @return array<string,mixed> */
    private function snapshot(int $actor, int $serverId, string $operation, string $target): array
    {
        SmartFloatingIpRotationGuard::assertFree(serverId: $serverId);
        if ($serverId < 1 || DB::table('arianet_cloud_ipv4_changes')->where('active_server_id', $serverId)
            ->where(function (Builder $query): void {
                $query->where('status', '!=', 'prepared')->orWhere('expires_at', '>=', now());
            })->exists()) {
            throw new RuntimeException('Cloud IPv4 operation is pending.');
        }
        if (DB::table('arianet_cloud_purchases')->where('server_id', $serverId)->where('active_slot', 1)->exists()) {
            throw new RuntimeException('Cloud purchase is pending.');
        }
        $server = $this->read->server($serverId)['data'];
        $maintenance = in_array($operation, ['rebuild', 'change_plan', 'delete'], true);
        if (($server['id'] ?? null) !== $serverId || ! is_string($server['name'] ?? null)
            || ! is_string($server['status'] ?? null)
            || (! $maintenance && (! in_array($operation, self::available($server['status']), true) || $target !== ''))
            || ($server['ip_change']['pending'] ?? false) !== false
            || ! is_string($server['ipv4'] ?? null)) {
            throw new RuntimeException('Cloud server state cannot be verified.');
        }
        self::assertHostAvailable($server['ipv4']);
        $this->assertIdleActions($serverId);

        $link = $this->links->linked($actor, $serverId);
        $extra = [];
        if ($maintenance) {
            if (! $this->maintenanceEnabled() || ($server['locked'] ?? null) !== false
                || ($server['rescue_enabled'] ?? null) !== false
                || ! in_array($server['status'], ['running', 'off', 'stopped', 'powered_off', 'poweredoff'], true)) {
                throw new RuntimeException('Cloud server maintenance state cannot be verified.');
            }
            if ($operation === 'delete' || $operation === 'rebuild') {
                $protection = $operation === 'delete' ? 'protection_delete' : 'protection_rebuild';
                if (($server[$protection] ?? null) !== false || $link !== null) {
                    throw new RuntimeException('Server protection or Node link blocks this operation.');
                }
                $this->assertUnused($actor, $server);
            }
            if ($operation === 'change_plan') {
                if (! in_array($server['status'], ['off', 'stopped', 'powered_off', 'poweredoff'], true)
                    || ! in_array($target, array_column($this->choices($actor, $serverId, $operation), 'value'), true)
                    || ! is_string($server['datacenter'] ?? null) || ! is_int($server['plan_id'] ?? null)) {
                    throw new RuntimeException('Cloud upgrade cannot be verified.');
                }
                $old = $this->catalog->plan($actor, $server['datacenter'], $server['plan_id'], orderable: false);
                $new = $this->catalog->plan($actor, $server['datacenter'], (int) $target);
                if ($new['cores'] < $old['cores'] || $new['memoryMb'] < $old['memoryMb']
                    || $new['diskGb'] < $server['disk_gb'] || $new['diskGb'] < $old['diskGb']
                    || $new['hourlyRials'] < $old['hourlyRials'] || $new['monthlyRials'] < $old['monthlyRials']) {
                    throw new RuntimeException('Cloud plan is no longer an eligible upgrade.');
                }
                $extra = ['oldPlan' => $old, 'newPlan' => $new];
            } elseif ($operation === 'rebuild') {
                if (! in_array($target, array_column($this->choices($actor, $serverId, $operation), 'value'), true)) {
                    throw new RuntimeException('Cloud system image cannot be verified.');
                }
                $extra = ['image' => $target];
            } else {
                if ($target !== '') {
                    throw new RuntimeException('Invalid Cloud deletion.');
                }
                $cost = $this->inventory->costs($actor, $serverId);
                if ($cost['hourlyRials'] === null || $cost['monthlyRials'] === null) {
                    throw new RuntimeException('Cloud cost cannot be verified.');
                }
                $extra = ['hourlyRials' => $cost['hourlyRials'], 'monthlyRials' => $cost['monthlyRials']];
            }
        }

        return [
            ...$extra,
            'serverId' => $serverId,
            'name' => $server['name'],
            'status' => $server['status'],
            'ipv4' => $server['ipv4'],
            'operation' => $operation,
            'link' => $link,
            'target' => $target,
        ];
    }

    /**
     * Require no managed Node, Host or direct DNS dependency. External
     * resources outside the approved managed inventory remain operator responsibility.
     *
     * @param  array<string,mixed>  $server
     */
    private function assertUnused(int $actor, array $server): void
    {
        $ip = $server['ipv4'] ?? null;
        $ipv6 = ($server['ipv6'] ?? null) === '' ? null : ($server['ipv6'] ?? null);
        if (! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== $ip
            || ! array_key_exists('ipv6', $server)
            || ($ipv6 !== null && (! is_string($ipv6) || filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false))) {
            throw new RuntimeException('Cloud public addresses cannot be verified.');
        }
        $addresses = array_unique([
            ...array_column($this->nodes->replacementAddresses($actor), 'address'),
            ...array_column($this->hosts->replacementInventory($actor), 'address'),
        ]);
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
                if (inet_pton($address) === inet_pton($ip) || ($ipv6 !== null && inet_pton($address) === inet_pton($ipv6))) {
                    throw new RuntimeException('A Node or Host still uses this server address.');
                }
            } else {
                $record = $this->dns->replacementRecord($actor, $address);
                if ($record['record']['content'] === $ip) {
                    throw new RuntimeException('A Node or Host still resolves to the server.');
                }
            }
        }
        $this->dns->assertNoIpReferences($actor, $ip);
        if ($ipv6 !== null) {
            $this->dns->assertNoIpReferences($actor, $ipv6);
        }
    }

    private function prepared(int $actor, int $serverId, string $token): object
    {
        if (preg_match('/\A[a-f0-9]{24}\z/D', $token) !== 1) {
            throw new RuntimeException('Invalid Cloud confirmation.');
        }
        $row = DB::table(self::TABLE)->where('active_server_id', $serverId)
            ->where('actor_user_id', $actor)->where('status', 'prepared')
            ->where('token_hash', hash('sha256', $token))->first();
        if ($row === null) {
            throw new RuntimeException('Cloud confirmation expired or already used.');
        }

        return $row;
    }

    private function guard(): void
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Cloud operations are disabled.');
        }
    }

    private function finish(int $id, string $status): void
    {
        DB::table(self::TABLE)->where('id', $id)->update([
            'status' => $status, 'active_server_id' => null, 'updated_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $snapshot */
    private static function fingerprint(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }
}
