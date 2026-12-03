<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudReadClient;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteClient;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteRejected;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudWriteUncertain;
use App\Modules\Provisioning\Jobs\ContinueArianetIpv4ChangeJob;
use App\Support\CriticalOperationLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * ARI-03D: one-shot confirmed IPv4 change. DNS coordination follows only after
 * the Cloud action succeeds; confirmed coordination includes the Node IP.
 */
final readonly class ChangeAdminArianetIpv4
{
    private const TABLE = 'arianet_cloud_ipv4_changes';

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private PreviewAdminArianetIpv4Change $previews,
        private InspectAdminArianetIpv4Dependencies $dependencies,
        private ManageCloudflareDns $dns,
        private ArianetCloudWriteClient $write,
        private ArianetCloudReadClient $read,
        private ManageAdminArianetOperations $operations,
    ) {}

    public function enabled(bool $standalone = false): bool
    {
        $token = config('services.arianet_cloud.read_token');

        return config('services.arianet_cloud.writes_enabled') === true
            && ($standalone || config('services.remnawave.writes_enabled') === true)
            && is_string($token) && trim($token) !== '';
    }

    /**
     * Reserve a short-lived, actor-bound confirmation and prevent competing
     * operations for the same Cloud server. Returns only an opaque token.
     *
     * @return array{token:string,preview:array<string,mixed>}
     */
    public function prepare(int $actorId, int $serverId): array
    {
        $this->access->handle($actorId);
        $this->assertEnabled(true);
        $this->retireLegacyCoordination($serverId);
        $preview = $this->verifiedPreview($actorId, $serverId);
        $token = bin2hex(random_bytes(12));

        Cache::lock('arianet:ipv4:'.$serverId, 90)->block(2, function () use ($actorId, $serverId, $preview, $token): void {
            ManageAdminArianetOperations::assertNoActive($serverId);
            DB::transaction(function () use ($actorId, $serverId, $preview, $token): void {
                $active = DB::table(self::TABLE)->where('active_server_id', $serverId)->lockForUpdate()->first();
                if ($active !== null) {
                    if ($active->status !== 'prepared' || now()->lessThanOrEqualTo($active->expires_at)) {
                        throw new RuntimeException('An IPv4 operation already exists; inspect its status.');
                    }
                    DB::table(self::TABLE)->where('id', $active->id)->update([
                        'status' => 'expired', 'active_server_id' => null, 'updated_at' => now(),
                    ]);
                }

                DB::table(self::TABLE)->insert([
                    'cloud_server_id' => $serverId,
                    'active_server_id' => $serverId,
                    'actor_user_id' => $actorId,
                    'token_hash' => hash('sha256', $token),
                    'old_ipv4' => $preview['ipv4'],
                    'fee_rials' => self::fee($preview),
                    'free_left' => $preview['freeLeft'],
                    'snapshot_hash' => self::fingerprint($preview),
                    'coordination_state' => $preview['standalone'] ? self::STANDALONE
                        : json_encode(['mode' => 'automatic-ipv4', 'scopeHash' => self::scopeHash(
                            $preview['nodeIdentity'], $preview['dnsTargets'], $preview['affectedHosts'],
                        )], JSON_THROW_ON_ERROR),
                    'status' => 'prepared',
                    'expires_at' => now()->addMinutes(10),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        });

        return ['token' => $token, 'preview' => $preview];
    }

    /**
     * Consume one trusted preview. Store "reserved" durably BEFORE the only
     * external POST. Ambiguous results require a separate read-only review;
     * definite rejections release the slot. Never automatically retry.
     *
     * @return array{status:string,actionId:int|null}
     */
    public function apply(int $actorId, int $serverId, string $token): array
    {
        $this->access->handle($actorId);
        $this->assertEnabled(true);
        if (! preg_match('/\A[a-f0-9]{24}\z/D', $token)) {
            throw new RuntimeException('Invalid IPv4 confirmation.');
        }

        $result = Cache::lock('arianet:ipv4:'.$serverId, 600)->block(2, function () use ($actorId, $serverId, $token): array {
            ManageAdminArianetOperations::assertNoActive($serverId);
            $row = DB::table(self::TABLE)->where('cloud_server_id', $serverId)
                ->where('actor_user_id', $actorId)
                ->where('token_hash', hash('sha256', $token))
                ->where('status', 'prepared')->first();

            if ($row === null) {
                throw new RuntimeException('This IPv4 confirmation has expired or already been used.');
            }

            if (now()->greaterThan($row->expires_at)) {
                DB::table(self::TABLE)->where('id', $row->id)->where('status', 'prepared')->update([
                    'status' => 'expired', 'active_server_id' => null, 'updated_at' => now(),
                ]);
                throw new RuntimeException('IPv4 confirmation expired; start again.');
            }

            return Cache::lock(ManageAdminArianetOperations::hostLock($row->old_ipv4), 600)->block(2, function () use ($actorId, $serverId, $row): array {
                ManageAdminArianetOperations::assertHostAvailable($row->old_ipv4);
                ManageAdminArianetOperations::assertNoHostOperation($row->old_ipv4);

                // Re-read the complete dependency view under the IP lock.
                $fresh = $this->verifiedPreview($actorId, $serverId);
                if (self::isStandalone($row->coordination_state) !== $fresh['standalone']
                    || $row->old_ipv4 !== $fresh['ipv4'] || $row->snapshot_hash !== self::fingerprint($fresh)
                    || (int) $row->fee_rials !== self::fee($fresh)) {
                    DB::table(self::TABLE)->where('id', $row->id)->where('status', 'prepared')->update([
                        'status' => 'expired', 'active_server_id' => null, 'updated_at' => now(),
                    ]);
                    throw new RuntimeException('Cloud or related records changed; review a new preview.');
                }

                return $this->dispatchConfirmed($actorId, $serverId, $row);
            });
        });

        if ($result['status'] === 'accepted') {
            $row = DB::table(self::TABLE)->where('cloud_server_id', $serverId)
                ->where('actor_user_id', $actorId)->where('token_hash', hash('sha256', $token))->first();
            if ($row !== null && self::isAutomatic($row->coordination_state)) {
                try {
                    ContinueArianetIpv4ChangeJob::dispatch($actorId, $serverId, (int) $row->id);
                } catch (Throwable $exception) {
                    // Cloud already accepted the one-shot request. Queue failure
                    // must not change its result; the same journal can be resumed.
                    CriticalOperationLog::failure('ipv4_change', 'queue_dispatch', ['operation_id' => (int) $row->id, 'server_id' => $serverId], $exception);
                }
            }
        }

        return $result;
    }

    /** @return array{status:string,actionId:int|null} */
    private function dispatchConfirmed(int $actorId, int $serverId, object $row): array
    {
        $this->access->handle($actorId);
        $this->assertEnabled(self::isStandalone($row->coordination_state));
        if (now()->greaterThanOrEqualTo($row->expires_at)) {
            DB::table(self::TABLE)->where('id', $row->id)->where('status', 'prepared')->update([
                'status' => 'expired', 'active_server_id' => null, 'updated_at' => now(),
            ]);
            throw new RuntimeException('IPv4 confirmation expired; start again.');
        }
        $reserved = DB::table(self::TABLE)->where('id', $row->id)
            ->where('status', 'prepared')->where('active_server_id', $serverId)
            ->update(['status' => 'reserved', 'confirmed_at' => now(), 'updated_at' => now()]);
        if ($reserved !== 1) {
            throw new RuntimeException('IPv4 confirmation was already consumed.');
        }

        try {
            $receipt = $this->write->changeIpv4($serverId, (int) $row->free_left === 0);
            $this->updateStatus((int) $row->id, 'accepted', $receipt['action_id']);

            return ['status' => 'accepted', 'actionId' => $receipt['action_id']];
        } catch (ArianetCloudWriteRejected $exception) {
            DB::table(self::TABLE)->where('id', $row->id)->where('status', 'reserved')->update([
                'status' => 'failed', 'active_server_id' => null, 'updated_at' => now(),
            ]);

            CriticalOperationLog::failure('ipv4_change', 'cloud_write', ['operation_id' => (int) $row->id, 'server_id' => $serverId], $exception);

            return ['status' => 'failed', 'actionId' => null];
        } catch (ArianetCloudWriteUncertain $exception) {
            $this->updateStatus((int) $row->id, 'uncertain');
            CriticalOperationLog::failure('ipv4_change', 'cloud_write', ['operation_id' => (int) $row->id, 'server_id' => $serverId], $exception);

            return ['status' => 'uncertain', 'actionId' => null];
        } catch (Throwable $exception) {
            // Unexpected failures after reservation still require review.
            $this->updateStatus((int) $row->id, 'needs_review');
            CriticalOperationLog::failure('ipv4_change', 'cloud_write', ['operation_id' => (int) $row->id, 'server_id' => $serverId], $exception);

            return ['status' => 'needs_review', 'actionId' => null];
        }
    }

    /**
     * A deliberate cancellation may release only a never-dispatched preview.
     * Any reserved/accepted/uncertain operation remains blocked for review.
     */
    public function cancel(int $actorId, int $serverId, string $token): void
    {
        $this->access->handle($actorId);
        if (! preg_match('/\A[a-f0-9]{24}\z/D', $token) || $serverId < 1) {
            throw new RuntimeException('Invalid IPv4 confirmation.');
        }

        Cache::lock('arianet:ipv4:'.$serverId, 90)->block(2, function () use ($actorId, $serverId, $token): void {
            $updated = DB::table(self::TABLE)->where('cloud_server_id', $serverId)
                ->where('active_server_id', $serverId)
                ->where('actor_user_id', $actorId)
                ->where('token_hash', hash('sha256', $token))
                ->where('status', 'prepared')->update([
                    'status' => 'cancelled', 'active_server_id' => null, 'updated_at' => now(),
                ]);
            if ($updated !== 1) {
                throw new RuntimeException('The confirmation was already consumed or cannot be cancelled.');
            }
        });
    }

    /** @return array<string,mixed>|null */
    public function status(int $actorId, int $serverId): ?array
    {
        $this->access->handle($actorId);
        if ($serverId < 1) {
            throw new RuntimeException('Invalid Cloud server ID.');
        }

        $row = DB::table(self::TABLE)->where('cloud_server_id', $serverId)->latest('id')->first();
        if ($row === null) {
            return null;
        }

        return self::safeStatus($row) + ['owner' => (int) $row->actor_user_id === $actorId];
    }

    /**
     * GET-only, operator-triggered reconciliation of the exact action receipt.
     * Linked operations retain the coordination lock; standalone operations
     * release it only after independent verification of the new public IP.
     *
     * @return array<string,mixed>
     */
    public function reconcile(int $actorId, int $serverId, ?int $expectedOperationId = null): array
    {
        $this->access->handle($actorId);
        $row = DB::table(self::TABLE)->where('active_server_id', $serverId)->first();
        if ($row === null || $row->status !== 'accepted' || ! is_int($row->action_id)
            || $row->action_id < 1
            || ($expectedOperationId !== null && ((int) $row->id !== $expectedOperationId
                || (int) $row->actor_user_id !== $actorId))) {
            throw new RuntimeException('No accepted Cloud action is available for automatic status refresh.');
        }

        return Cache::lock('arianet:ipv4:'.$serverId, 90)->block(2, function () use ($actorId, $serverId, $row): array {
            $this->access->handle($actorId);
            $freshRow = DB::table(self::TABLE)->where('id', $row->id)->first();
            if ($freshRow === null || $freshRow->status !== 'accepted') {
                throw new RuntimeException('IPv4 operation status changed; reload it.');
            }

            $envelope = $this->read->action((int) $freshRow->action_id);
            $action = $envelope['data'] ?? null;
            $resource = is_array($action) ? ($action['resource'] ?? null) : null;
            if (! is_array($action) || array_is_list($action)
                || ($action['id'] ?? null) !== (int) $freshRow->action_id
                || ($action['command'] ?? null) !== 'change_ipv4'
                || ! is_array($resource) || ($resource['id'] ?? null) !== $serverId
                || ($resource['type'] ?? null) !== 'server') {
                throw new RuntimeException('Cloud action identity is unverified; manual review required.');
            }

            if (in_array($action['status'] ?? null, ['success', 'completed'], true)) {
                $new = $this->read->server($serverId)['data'] ?? null;
                $newIp = is_array($new) && ($new['id'] ?? null) === $serverId
                    ? ($new['ipv4'] ?? null) : null;
                if (! is_string($newIp) || filter_var($newIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                    || filter_var($newIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== $newIp
                    || (int) explode('.', $newIp)[0] >= 224
                    || $newIp === $freshRow->old_ipv4) {
                    throw new RuntimeException('New IPv4 is not independently verified.');
                }

                $standalone = self::isStandalone($freshRow->coordination_state);
                $automatic = self::pendingAutomatic($freshRow->coordination_state);
                $coordinationState = $automatic === null ? $freshRow->coordination_state
                    : json_encode([
                        ...$automatic,
                        'verifiedActionId' => (int) $freshRow->action_id,
                        'verifiedIp' => $newIp,
                    ], JSON_THROW_ON_ERROR);
                $updated = DB::table(self::TABLE)->where('id', $freshRow->id)->where('status', 'accepted')->update([
                    'status' => $standalone ? 'completed' : 'awaiting_coordination',
                    'active_server_id' => $standalone ? null : $serverId,
                    'new_ipv4' => $newIp, 'coordination_state' => $coordinationState, 'updated_at' => now(),
                ]);
                if ($updated === 1) {
                    app(NetworkIpRegistry::class)->capturePrimary('server_primary', 'arianet:'.$serverId, $newIp, $freshRow->old_ipv4);
                }
            } elseif (in_array($action['status'] ?? null, ['error', 'failed'], true)) {
                DB::table(self::TABLE)->where('id', $freshRow->id)->where('status', 'accepted')->update([
                    'status' => 'needs_review', 'updated_at' => now(),
                ]);
                CriticalOperationLog::failure('ipv4_change', 'cloud_result', ['operation_id' => (int) $freshRow->id, 'server_id' => $serverId], new RuntimeException('Cloud action reported failure.'));
            } elseif (! in_array($action['status'] ?? null, ['running', 'pending', 'queued'], true)) {
                throw new RuntimeException('Cloud action state is unknown; manual review required.');
            }

            return $this->status($actorId, $serverId) ?? throw new RuntimeException('Cloud operation disappeared.');
        });
    }

    /**
     * A review never repeats a provider write or claims the lost receipt was a success.
     * The operator independently verifies the Cloud panel before confirming.
     *
     * @return array{token:string,oldIp:string,currentIp:string}
     */
    public function reviewUnknown(int $actorId, int $serverId): array
    {
        $this->access->handle($actorId);

        return Cache::lock('arianet:ipv4:'.$serverId, 90)->block(2, function () use ($actorId, $serverId): array {
            $row = $this->unknownRow($serverId);
            $snapshot = $this->reviewSnapshot($actorId, $serverId, $row);
            $token = bin2hex(random_bytes(12));
            Cache::put('ari5:review:'.$actorId.':'.$token, $snapshot, now()->addMinutes(5));

            return ['token' => $token, 'oldIp' => $row->old_ipv4, 'currentIp' => $snapshot['currentIp']];
        });
    }

    public function closeUnknown(int $actorId, int $serverId, string $token): void
    {
        $this->access->handle($actorId);
        if (preg_match('/\A[a-f0-9]{24}\z/D', $token) !== 1) {
            throw new RuntimeException('Invalid IPv4 review confirmation.');
        }

        Cache::lock('arianet:ipv4:'.$serverId, 90)->block(2, function () use ($actorId, $serverId, $token): void {
            $draft = Cache::pull('ari5:review:'.$actorId.':'.$token);
            $row = $this->unknownRow($serverId);
            $current = $this->reviewSnapshot($actorId, $serverId, $row);
            if ($draft !== $current) {
                throw new RuntimeException('IPv4 review changed or expired.');
            }
            $this->access->handle($actorId);
            $changed = $current['currentIp'] !== $row->old_ipv4;
            $coordinate = $changed && ! self::isStandalone($row->coordination_state);
            // A linked changed IP must retain the coordination lock. A reviewed
            // unchanged or standalone IP is terminal, but not proof of success.
            $updated = DB::table(self::TABLE)->where('id', $row->id)->where('active_server_id', $serverId)->update([
                'status' => $coordinate ? 'awaiting_coordination' : 'reviewed',
                'active_server_id' => $coordinate ? $serverId : null,
                'new_ipv4' => $changed ? $current['currentIp'] : null,
                // A manual review is not an exact successful action receipt.
                // The recovery preview may authorize the verified targets,
                // but must never repeat the Cloud request.
                'coordination_state' => self::pendingAutomatic($row->coordination_state) !== null
                    ? null : $row->coordination_state,
                'updated_at' => now(),
            ]);
            if ($updated === 1) {
                app(NetworkIpRegistry::class)->capturePrimary('server_primary', 'arianet:'.$serverId, $current['currentIp'], $row->old_ipv4);
            }
        });
    }

    private function unknownRow(int $serverId): object
    {
        $row = DB::table(self::TABLE)->where('active_server_id', $serverId)->first();
        if ($row === null || ! in_array($row->status, ['reserved', 'uncertain', 'needs_review', 'accepted'], true)
            || now()->lessThan(Carbon::parse($row->updated_at)->addMinutes(10))) {
            throw new RuntimeException('IPv4 operation is not ready for review.');
        }

        return $row;
    }

    /** @return array{id:int,serverId:int,state:string,updatedAt:string,currentIp:string,actionId:int|null} */
    private function reviewSnapshot(int $actorId, int $serverId, object $row): array
    {
        if ($row->action_id !== null) {
            $action = $this->read->action((int) $row->action_id)['data'] ?? null;
            if (! is_array($action) || ($action['id'] ?? null) !== (int) $row->action_id
                || ($action['resource']['id'] ?? null) !== $serverId || ($action['resource']['type'] ?? null) !== 'server'
                || ($action['command'] ?? null) !== 'change_ipv4'
                || ! in_array($action['status'] ?? null, ['success', 'error', 'completed', 'failed'], true)) {
                throw new RuntimeException('IPv4 provider action is not terminal.');
            }
        }
        $this->operations->assertIdleServerActions($actorId, $serverId);
        $server = $this->read->server($serverId)['data'] ?? null;
        $ip = is_array($server) ? ($server['ipv4'] ?? null) : null;
        if (! is_array($server) || ($server['id'] ?? null) !== $serverId
            || ! in_array($server['status'] ?? null, ['running', 'off', 'stopped', 'powered_off', 'poweredoff'], true)
            || ($server['ip_change']['pending'] ?? null) !== false || ($server['locked'] ?? false) !== false
            || ! is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== $ip
            || (int) explode('.', $ip)[0] >= 224) {
            throw new RuntimeException('Cloud IPv4 or stable server state cannot be verified.');
        }

        return [
            'id' => (int) $row->id, 'serverId' => $serverId, 'state' => $row->status,
            'updatedAt' => (string) $row->updated_at, 'currentIp' => $ip,
            'actionId' => $row->action_id === null ? null : (int) $row->action_id,
        ];
    }

    /** @return array<string,mixed> */
    private function verifiedPreview(int $actorId, int $serverId): array
    {
        $preview = $this->previews->handle($actorId, $serverId);
        $ip = $preview['ipv4'];
        if ($preview['status'] !== 'running' || ! is_string($ip)
            || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== $ip
            || (int) explode('.', $ip)[0] >= 224
            || $preview['changeAllowed'] !== true || $preview['pending'] !== false
            || ! is_int($preview['freeLeft']) || $preview['freeLeft'] < 0
            || ($preview['freeLeft'] === 0 && (! is_int($preview['feeRials']) || $preview['feeRials'] < 1))) {
            throw new RuntimeException('Cloud or price readiness could not be verified.');
        }

        $impact = $this->dependencies->handle($actorId, $serverId, minimalNodeIdentity: true);
        if (! $impact['ready'] || $impact['issues'] !== [] || $impact['oldIp'] !== $ip) {
            throw new RuntimeException('Related DNS records or Host ownership require review.');
        }

        $preview['standalone'] = $preview['nodeUuid'] === null && $impact['standalone'] === true;
        $this->assertEnabled($preview['standalone']);
        if ($preview['standalone']) {
            $preview['dnsTargets'] = [];
            $preview['affectedHosts'] = [];
            $preview['nodeIdentity'] = [];

            return $preview;
        }

        if (! is_string($preview['nodeUuid'])
            || ($preview['nodeState'] !== 'ip_match'
                && ! ($preview['nodeState'] === 'hostname'
                    && $preview['dns']['state'] === 'match'
                    && $preview['dns']['proxied'] === false))
            || ! $this->dns->wizardEnabled()) {
            throw new RuntimeException('Cloud/Node/DNS or price readiness could not be verified.');
        }

        // Pin only the management endpoint as Node identity. Host ownership
        // remains established independently by explicit membership or managed DNS evidence.
        if ($impact['standalone'] || $impact['dns'] === [] || $impact['directHostCount'] !== 0
            || $impact['nodeAddress'] !== ($preview['node']['address'] ?? null)
            || $impact['nodeSnapshot']['uuid'] !== $preview['nodeUuid']) {
            throw new RuntimeException('Related DNS records or Host ownership require review.');
        }
        $preview['dnsTargets'] = $impact['dns'];
        $preview['affectedHosts'] = $impact['hosts'];
        $preview['nodeIdentity'] = self::nodeEndpointIdentity($impact['nodeSnapshot']);

        return $preview;
    }

    private function assertEnabled(bool $standalone = false): void
    {
        if (! $this->enabled($standalone)) {
            throw new RuntimeException('Cloud IPv4 writes are disabled in this environment.');
        }
    }

    /** @param array<string,mixed> $preview */
    private static function fee(array $preview): int
    {
        return $preview['freeLeft'] > 0 ? 0 : $preview['feeRials'];
    }

    /** @param array<string,mixed> $preview */
    private static function fingerprint(array $preview): string
    {
        $snapshot = [
            $preview['standalone'] ? 'standalone-ipv4' : 'node-ipv4',
            $preview['serverId'], $preview['ipv4'], $preview['status'],
            $preview['changeAllowed'], $preview['pending'], $preview['freeLeft'],
            $preview['changeUsed'], $preview['feeRials'], $preview['nodeUuid'],
            $preview['nodeState'], $preview['dns'],
            self::scopeHash(
                $preview['nodeIdentity'] ?? [],
                $preview['dnsTargets'] ?? [],
                $preview['affectedHosts'] ?? [],
            ),
        ];

        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    private const STANDALONE = '{"mode":"standalone-ipv4"}';

    public static function isStandalone(?string $state): bool
    {
        return $state !== null && in_array(json_decode($state, true), [
            ['mode' => 'standalone-ipv4'],
            ['mode' => 'standalone-ipv4-v1'],
        ], true);
    }

    /** Old v1/v2 plans are retired, never resumed or replayed. */
    private static function isLegacyCoordination(?string $state): bool
    {
        if ($state === null) {
            // A v2 operation could be awaiting coordination before its plan
            // was ever written. New operations always have an explicit mode.
            return true;
        }
        $decoded = json_decode($state, true);

        return is_array($decoded) && in_array($decoded['version'] ?? null, [1, 2], true);
    }

    /** Retire unsupported history without discarding a live, reviewed IP change. */
    private function retireLegacyCoordination(int $serverId): void
    {
        $active = DB::table(self::TABLE)->where('active_server_id', $serverId)->first();
        if ($active === null || $active->status !== 'awaiting_coordination'
            || ! self::isLegacyCoordination($active->coordination_state)) {
            return;
        }

        // A reviewed Cloud change without a plan is recoverable. Only retire
        // this old checkpoint if the live server no longer has its new IP.
        if ($active->coordination_state === null && is_string($active->new_ipv4)) {
            $server = $this->read->server($serverId)['data'] ?? null;
            if (! is_array($server) || ($server['id'] ?? null) !== $serverId
                || ! is_string($server['ipv4'] ?? null)
                || filter_var($server['ipv4'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== $server['ipv4']
                || $server['ipv4'] === $active->new_ipv4) {
                throw new RuntimeException('An IPv4 operation already exists; inspect its status.');
            }
        }

        $query = DB::table(self::TABLE)->where('id', $active->id)
            ->where('status', 'awaiting_coordination')
            ->where('active_server_id', $serverId);
        if ($active->coordination_state !== null && DB::connection()->getDriverName() === 'mysql') {
            $query->whereRaw('coordination_state = CAST(? AS JSON)', [$active->coordination_state]);
        } else {
            $query->where('coordination_state', $active->coordination_state);
        }

        $query->update([
            'status' => 'superseded',
            'active_server_id' => null,
            'updated_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $node
     * @param  array<mixed>  $dns
     * @param  array<mixed>  $hosts
     */
    public static function scopeHash(array $node, array $dns, array $hosts): string
    {
        $dnsScope = array_map(static fn (array $entry): array => array_intersect_key($entry, array_flip([
            'recordId', 'hostname', 'ipv4', 'proxied', 'matched',
        ])), $dns);
        $hostScope = array_map(static fn (array $host): array => array_intersect_key($host, array_flip([
            'uuid', 'address', 'nodes', 'type', 'shared', 'unverified', 'domainMatched',
        ])), $hosts);

        return hash('sha256', json_encode([
            self::nodeEndpointIdentity($node), $dnsScope, $hostScope,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Match a saved scope, including the historical full-snapshot hash.
     *
     * @param  array<string,mixed>  $node
     * @param  array<mixed>  $dns
     * @param  array<mixed>  $hosts
     */
    public static function matchesScope(string $expected, array $node, array $dns, array $hosts): bool
    {
        if (hash_equals($expected, self::scopeHash($node, $dns, $hosts))) {
            return true;
        }

        // Previously confirmed intents may already have the normalized mode,
        // but retain the original digest. Never reinterpret or relax that hash.
        return hash_equals($expected, hash('sha256', json_encode([
            self::nodeEndpointIdentity($node), $dns, $hosts,
        ], JSON_THROW_ON_ERROR)));
    }

    /** @param array<string,mixed> $node
     * @return array{uuid?:mixed,address?:mixed,port?:mixed}
     */
    private static function nodeEndpointIdentity(array $node): array
    {
        return array_intersect_key($node, array_flip(['uuid', 'address', 'port']));
    }

    /** @return array{mode:string,scopeHash:string,verifiedActionId:int|null,verifiedIp:string|null}|null */
    public static function pendingAutomatic(?string $json): ?array
    {
        $state = $json === null ? null : json_decode($json, true);
        if (! is_array($state) || ! in_array($state['mode'] ?? null, [
            'automatic-ipv4', 'automatic-ipv4-v3',
        ], true) || ! is_string($state['scopeHash'] ?? null)) {
            return null;
        }

        return [
            'mode' => 'automatic-ipv4',
            'scopeHash' => $state['scopeHash'],
            'verifiedActionId' => is_int($state['verifiedActionId'] ?? null) ? $state['verifiedActionId'] : null,
            'verifiedIp' => is_string($state['verifiedIp'] ?? null) ? $state['verifiedIp'] : null,
        ];
    }

    public static function isAutomatic(?string $json): bool
    {
        $state = $json === null ? null : json_decode($json, true);

        return self::pendingAutomatic($json) !== null || (is_array($state)
            && (in_array($state['mode'] ?? null, ['automatic-ipv4', 'automatic-ipv4-v3'], true)
                || ($state['version'] ?? null) === 3));
    }

    private function updateStatus(int $id, string $status, ?int $actionId = null): void
    {
        DB::table(self::TABLE)->where('id', $id)->whereIn('status', ['reserved', 'accepted'])->update([
            'status' => $status, 'action_id' => $actionId, 'updated_at' => now(),
        ]);
    }

    /** @return array<string,mixed> */
    private static function safeStatus(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'serverId' => (int) $row->cloud_server_id,
            'status' => $row->status,
            'standalone' => self::isStandalone($row->coordination_state),
            'automatic' => self::isAutomatic($row->coordination_state),
            'recoverable' => $row->status === 'awaiting_coordination'
                && ($row->coordination_state === null || self::pendingAutomatic($row->coordination_state) !== null),
            'oldIpv4' => $row->old_ipv4,
            'newIpv4' => $row->new_ipv4,
            'feeRials' => (int) $row->fee_rials,
            'actionId' => $row->action_id === null ? null : (int) $row->action_id,
        ];
    }
}
