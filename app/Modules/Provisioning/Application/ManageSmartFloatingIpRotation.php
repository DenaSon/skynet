<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudReadClient;
use App\Modules\Provisioning\Infrastructure\NodeSetup\FloatingIpv4Guest;
use App\Modules\Provisioning\Jobs\ContinueSmartFloatingIpRotationJob;
use App\Modules\Provisioning\Jobs\ProviderQueueConnection;
use App\Support\CriticalOperationLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * One approved Floating IPv4 rotation. Child receipts remain authoritative.
 * No old-address cleanup in FIP-05B.
 */
final readonly class ManageSmartFloatingIpRotation
{
    private const TABLE = 'arianet_cloud_floating_operations';

    private const OPERATION = 'rotation';

    public function __construct(
        private AssertCatalogManagementAccess $access,
        private ManageAdminArianetFloatingIps $floating,
        private ReadAdminArianetCloud $inventory,
        private ArianetCloudReadClient $cloud,
        private ReplaceAdminNode $replacement,
        private ManageCloudflareDns $dns,
        private FloatingIpv4Guest $guest,
        private ReadNetworkIpRegistry $bank,
    ) {}

    public static function enabled(): bool
    {
        return config('services.arianet_cloud.smart_rotation_enabled') === true
            && ManageAdminArianetFloatingIps::enabled()
            && ManageAdminArianetFloatingIps::activationEnabled();
    }

    /** @return array{id:int,token:string,snapshot:array<string,mixed>} */
    public function prepare(int $actor, string $uuid): array
    {
        $this->guard($actor);
        $source = $this->source($actor, $uuid);
        $serverId = $source['serverId'];
        $key = 'rotation:'.$serverId;
        $quote = $this->inventory->floatingPurchaseQuote($actor, $source['datacenter']);
        $host = $this->guest->host($source['primaryIp']);
        $snapshot = $source + ['quote' => $quote, 'fingerprint' => $host['fingerprint']];
        $token = bin2hex(random_bytes(12));

        $id = DB::transaction(function () use ($actor, $snapshot, $token, $key): int {
            DB::table(self::TABLE)->where('active_key', $key)->where('operation', self::OPERATION)
                ->where('status', 'prepared')->where('expires_at', '<=', now())
                ->update(['status' => 'expired', 'active_key' => null, 'updated_at' => now()]);
            if (DB::table(self::TABLE)->where('active_key', $key)->exists()) {
                throw new RuntimeException('A smart rotation already requires attention.');
            }

            return (int) DB::table(self::TABLE)->insertGetId([
                'actor_user_id' => $actor, 'active_key' => $key, 'operation' => self::OPERATION,
                'token_hash' => hash('sha256', $token), 'snapshot' => self::encode($snapshot),
                'status' => 'prepared', 'expires_at' => now()->addMinutes(10),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return ['id' => $id, 'token' => $token, 'snapshot' => $snapshot];
    }

    /** Consent is consumed before dispatch; no provider write in the callback. */
    public function confirm(int $actor, int $id, string $token): void
    {
        $this->guard($actor);
        $row = $this->row($actor, $id);
        if (! hash_equals($row->token_hash, hash('sha256', $token))
            || $row->status !== 'prepared') {
            throw new RuntimeException('Smart rotation confirmation is invalid or consumed.');
        }
        // Verify that an asynchronous queue exists before consuming the intent.
        ProviderQueueConnection::name();
        $state = self::decode($row->snapshot);
        Cache::lock('arianet:ipv4:'.$state['serverId'], 120)->block(2, function () use ($actor, $id, $state): void {
            $this->assertSource($actor, $state, $id);
            if (DB::table(self::TABLE)->where('id', $id)->where('status', 'prepared')
                ->where('expires_at', '>', now())->update(['status' => 'queued', 'updated_at' => now()]) !== 1) {
                throw new RuntimeException('Smart rotation confirmation expired or consumed.');
            }
        });

        $this->resume($actor, $id);
    }

    /** Resume only the same durable intent, never create another purchase. */
    public function resume(int $actor, int $id): void
    {
        $this->guard($actor);
        $row = $this->row($actor, $id);
        if (! in_array($row->status, ['queued', 'purchasing', 'purchased', 'assigning', 'assigned', 'configuring', 'ready', 'activating'], true)) {
            throw new RuntimeException('Smart rotation is not resumable.');
        }

        ContinueSmartFloatingIpRotationJob::dispatch($actor, $id);
    }

    public function cancel(int $actor, int $id, string $token): void
    {
        $this->access->handle($actor);
        $row = $this->row($actor, $id);
        if (! hash_equals($row->token_hash, hash('sha256', $token))
            || DB::table(self::TABLE)->where('id', $id)->where('status', 'prepared')
                ->update(['status' => 'cancelled', 'active_key' => null, 'updated_at' => now()]) !== 1) {
            throw new RuntimeException('Only an unconfirmed rotation can be cancelled.');
        }
    }

    /** @return array{status:string,snapshot:array<string,mixed>} */
    public function status(int $actor, int $id): array
    {
        $this->access->handle($actor);
        $row = $this->row($actor, $id);

        return ['status' => $row->status, 'snapshot' => self::decode($row->snapshot)];
    }

    /** Record a bounded worker failure; never dispatch another child here. */
    public function workerFailed(int $actor, int $id): void
    {
        Cache::lock('arianet:fip:rotation:'.$id, 120)->block(2, function () use ($actor, $id): void {
            $row = $this->row($actor, $id);
            if (! in_array($row->status, ['queued', 'purchasing', 'purchased', 'assigning', 'assigned', 'configuring', 'ready', 'activating'], true)) {
                return;
            }
            $state = self::decode($row->snapshot);
            $state['reviewStage'] = $row->status;
            $this->save($id, $row->status, 'review', $state);
        });
    }

    /** The latest owner-bound operation remains discoverable after leaving Telegram. */
    public function recent(int $actor, string $uuid): ?int
    {
        $this->access->handle($actor);
        $row = DB::table(self::TABLE)->where('operation', self::OPERATION)->where('actor_user_id', $actor)
            ->where('snapshot->uuid', strtolower($uuid))->whereNotIn('status', ['prepared', 'expired', 'cancelled'])
            ->latest('id')->value('id');

        return $row === null ? null : (int) $row;
    }

    /**
     * Execute at most one checkpoint. False means the worker may poll again.
     * The child intent is stored atomically before its one-shot confirmation.
     */
    public function advance(int $actor, int $id): bool
    {
        $this->guard($actor);

        return Cache::lock('arianet:fip:rotation:'.$id, 120)->block(2, function () use ($actor, $id): bool {
            $row = $this->row($actor, $id);
            $state = self::decode($row->snapshot);
            $stage = $row->status;
            if (! in_array($stage, ['queued', 'purchasing', 'purchased', 'assigning', 'assigned', 'configuring', 'ready', 'activating'], true)) {
                return true;
            }

            try {
                if (in_array($stage, ['purchasing', 'assigning', 'configuring', 'activating'], true)) {
                    return $this->poll($actor, $id, $stage, $state);
                }
                $this->assertSource($actor, $state, $id);
                if ($stage === 'queued') {
                    $this->startChild($actor, $id, $stage, 'purchasing', $state, function () use ($actor, $state, $id): array {
                        $child = $this->floating->preparePurchase($actor, $state['datacenter'], rotationId: $id);
                        foreach (['hourly', 'monthly'] as $key) {
                            if ((float) $child['snapshot'][$key] !== (float) $state['quote'][$key]) {
                                throw new RuntimeException('Approved Floating IPv4 price changed.');
                            }
                        }

                        return $child;
                    });
                } elseif ($stage === 'purchased') {
                    if ($this->duplicate($actor, $id, $stage, $state)) {
                        return true;
                    }
                    $this->startChild($actor, $id, $stage, 'assigning', $state, function () use ($actor, $state, $id): array {
                        $child = $this->floating->prepareOperation($actor, $state['newFloatingId'], 'assign', $state['serverId'], strictBank: true, rotationId: $id);
                        $this->assertChildTarget($state, $child['snapshot'], 'target');

                        return $child;
                    });
                } elseif ($stage === 'assigned') {
                    $this->startChild($actor, $id, $stage, 'configuring', $state, function () use ($actor, $state, $id): array {
                        $child = $this->floating->prepareGuest($actor, $state['newFloatingId'], 'configure', $state['fingerprint'], rotationId: $id);
                        $this->assertChildTarget($state, $child['snapshot'], 'serverId');

                        return $child;
                    });
                } else {
                    if ($this->bank->search($actor, $state['newIp']) !== null) {
                        throw new RuntimeException('Prepared Floating IPv4 entered the IP bank before cutover.');
                    }
                    $this->startChild($actor, $id, $stage, 'activating', $state, function () use ($actor, $state, $id): array {
                        $child = $this->floating->prepareActivation($actor, $state['uuid'], $state['newFloatingId'], rotationId: $id);
                        $this->assertChildTarget($state, $child['snapshot'], 'serverId');
                        if ($child['snapshot']['fingerprint'] !== $state['fingerprint']
                            || $child['snapshot']['sourceId'] !== $state['sourceId']) {
                            throw new RuntimeException('Approved smart rotation identity changed.');
                        }
                        self::assertApprovedCutover($state, $child['snapshot']['cutover']);

                        return $child;
                    });
                }

                return false;
            } catch (Throwable $exception) {
                // In particular, do not replay a provider call after an unknown outcome.
                $current = $this->row($actor, $id);
                $currentState = self::decode($current->snapshot);
                if (in_array($stage, ['purchasing', 'assigning', 'configuring', 'activating'], true)
                    && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                    return false;
                }
                // A duplicate may be entered in the bank after the initial check
                // but before assignment confirmation. Never classify a dispatched
                // or uncertain assignment as a harmless unassigned duplicate.
                if (in_array($current->status, ['purchased', 'assigning'], true)
                    && ($current->status === 'purchased'
                        || $this->floating->status($actor, $currentState['childId'])['status'] === 'expired')
                    && $this->duplicate($actor, $id, $current->status, $currentState)) {
                    return true;
                }
                $currentState['reviewStage'] = $current->status;
                $this->save($id, $current->status, 'review', $currentState);
                CriticalOperationLog::failure('cloud_operation', 'continuation', ['operation_id' => $id], $exception);

                return true;
            }
        });
    }

    /** @param array<string,mixed> $state
     * @param  array<string,mixed>  $target
     */
    private function assertChildTarget(array $state, array $target, string $serverKey): void
    {
        if ($target['id'] !== $state['newFloatingId'] || $target['ip'] !== $state['newIp']
            || $target['datacenter'] !== $state['datacenter'] || $target[$serverKey] !== $state['serverId']
            || $target['targetIp'] !== $state['primaryIp']) {
            throw new RuntimeException('Smart rotation target assignment changed.');
        }
    }

    /** @param array<string,mixed> $state
     * @param  \Closure():array{id:int,token:string,snapshot:array<string,mixed>}  $prepare
     */
    private function startChild(int $actor, int $id, string $from, string $to, array $state, \Closure $prepare): void
    {
        $child = DB::transaction(function () use ($id, $from, $to, $state, $prepare): array {
            $child = $prepare();
            $state['childId'] = $child['id'];
            $state['receipts'][$to] = $child['id'];
            $this->save($id, $from, $to, $state);

            return $child;
        });
        // The confirmation token is intentionally not persisted by the parent.
        // A crash before dispatch requires review rather than guessing/rebuying.
        $this->floating->confirm($actor, $child['id'], $child['token']);
    }

    /** @param array<string,mixed> $state */
    private function poll(int $actor, int $id, string $stage, array $state): bool
    {
        $childId = $state['childId'];
        $child = $this->floating->status($actor, $childId);
        if ($child['status'] === 'accepted'
            || (in_array($stage, ['configuring', 'activating'], true) && in_array($child['status'], ['reserved', 'uncertain'], true))) {
            $this->floating->reconcile($actor, $childId);
            $child = $this->floating->status($actor, $childId);
        }
        if ($child['status'] === 'accepted' || (in_array($stage, ['configuring', 'activating'], true) && $child['status'] === 'reserved')) {
            return false;
        }
        if ($child['status'] !== 'completed') {
            $state['reviewStage'] = $stage;
            $state['childStatus'] = $child['status'];
            $this->save($id, $stage, 'review', $state);

            return true;
        }

        if ($stage === 'purchasing') {
            $floatingId = $child['floatingId'];
            if (! is_int($floatingId) || $floatingId < 1) {
                throw new RuntimeException('Verified purchase has no Floating IPv4 identity.');
            }
            $ip = $this->inventory->floatingIp($actor, $floatingId);
            if ($ip['type'] !== 'ipv4' || $ip['serverId'] !== null || $ip['datacenter'] !== $state['datacenter']
                || ! is_string($ip['ip']) || $ip['ip'] === $state['primaryIp'] || $ip['ip'] === $state['currentIp']) {
                throw new RuntimeException('Purchased address is not an independent unassigned Floating IPv4.');
            }
            $state['newFloatingId'] = $floatingId;
            $state['newIp'] = $ip['ip'];
            $this->save($id, $stage, 'purchased', $state);

            return $this->duplicate($actor, $id, 'purchased', $state);
        }
        if ($stage === 'assigning') {
            $this->save($id, $stage, 'assigned', $state);

            return false;
        }
        if ($stage === 'activating') {
            $this->completeCutover($actor, $id, $stage, $state, $child);

            return true;
        }
        if (($child['snapshot']['guestResult']['state'] ?? null) !== 'managed'
            || ($child['snapshot']['guestResult']['reachability'] ?? null) !== 'verified') {
            $state['reviewStage'] = $stage;
            $this->save($id, $stage, 'review', $state);

            return true;
        }
        $this->save($id, $stage, 'ready', $state);

        return false;
    }

    /**
     * Inspect an interrupted child without ever issuing another provider write.
     * A partial cutover is not presented as success.
     */
    public function inspect(int $actor, int $id): void
    {
        $this->access->handle($actor);
        Cache::lock('arianet:fip:rotation:'.$id, 120)->block(2, function () use ($actor, $id): void {
            $row = $this->row($actor, $id);
            $state = self::decode($row->snapshot);
            if ($row->status !== 'review' || ! is_int($state['childId'] ?? null)) {
                return;
            }
            $childId = $state['childId'];
            $this->floating->reconcile($actor, $childId);
            $child = $this->floating->status($actor, $childId);
            $stage = $state['reviewStage'] ?? null;
            if ($child['status'] === 'completed' && $stage === 'activating') {
                $this->completeCutover($actor, $id, 'review', $state, $child);

                return;
            }
            if ($child['status'] === 'completed' && in_array($stage, ['purchasing', 'assigning', 'configuring'], true)
                && ($state['receipts'][$stage] ?? null) === $childId) {
                // A verified child can be restored without any new provider
                // write. A subsequent explicit resume continues the same intent.
                $this->save($id, 'review', $stage, $state);
                try {
                    $this->poll($actor, $id, $stage, $state);
                } catch (Throwable $exception) {
                    $current = $this->row($actor, $id);
                    $this->save($id, $current->status, 'review', self::decode($current->snapshot));

                    throw $exception;
                }

                return;
            }
            // MySQL reports zero changed rows for an identical checkpoint.
            if (($state['childStatus'] ?? null) !== $child['status']) {
                $state['childStatus'] = $child['status'];
                $this->save($id, 'review', 'review', $state);
            }
        });
    }

    /** Close only an explicitly reviewed, inactive child; no provider writes. */
    public function closeReview(int $actor, int $id): void
    {
        $this->access->handle($actor);
        Cache::lock('arianet:fip:rotation:'.$id, 120)->block(2, function () use ($actor, $id): void {
            $row = $this->row($actor, $id);
            if ($row->status !== 'review') {
                throw new RuntimeException('Smart rotation is not awaiting review.');
            }
            $state = self::decode($row->snapshot);
            if (isset($state['childId'])) {
                $child = $this->floating->status($actor, $state['childId']);
                if (! in_array($child['status'], ['completed', 'expired', 'failed', 'cancelled', 'reviewed'], true)) {
                    throw new RuntimeException('Review the unresolved child operation before closing.');
                }
                $state['childStatus'] = $child['status'];
            }
            $this->save($id, 'review', 'reviewed', $state);
        });
    }

    /** @param array<string,mixed> $state
     * @param  array<string,mixed>  $child
     */
    private function completeCutover(int $actor, int $id, string $from, array $state, array $child): void
    {
        $result = $child['snapshot']['cutoverResult'] ?? [];
        if ($from === 'review') {
            $result = $this->replacement->reconcileReadyAddress($actor, $child['snapshot']['cutoverId'], $child['snapshot']['cutover']);
        }
        if (($result['stage'] ?? null) !== 'completed' || ($result['nodeAddressStage'] ?? null) !== 'verified'
            || $this->replacement->currentIpv4($actor, $state['uuid'])['ip'] !== $state['newIp']) {
            throw new RuntimeException('Smart rotation cutover is not verified.');
        }
        // NW-05 captures the allocation. Verify it independently because the
        // existing registry capture deliberately does not propagate DB failures.
        $registry = app(NetworkIpRegistry::class);
        $registry->capturePrimary(NetworkIpRegistry::NODE_RESOURCE, $state['uuid'], $state['newIp'], $state['currentIp']);
        $history = $registry->nodeHistory($state['newIp']);
        if (($history['resource'] ?? null) !== $state['uuid'] || ($history['assignedAt'] ?? null) === null
            || $history['releasedAt'] !== null) {
            throw new RuntimeException('Verified Node allocation was not recorded in the IP bank.');
        }
        $state['cutoverResult'] = $result;
        $state['bankRecorded'] = true;
        $this->save($id, $from, 'switched', $state);
    }

    /** @param array<string,mixed> $state */
    private function duplicate(int $actor, int $id, string $stage, array $state): bool
    {
        $detail = $this->bank->search($actor, $state['newIp']);
        if ($detail === null) {
            return false;
        }
        $state['duplicate'] = $detail;
        $this->save($id, $stage, 'duplicate', $state);
        CriticalOperationLog::failure('ipv4_change', 'preflight', ['operation_id' => $id, 'server_id' => $state['serverId']], new RuntimeException('Floating IPv4 already belongs to the IP bank.'));

        return true;
    }

    /** @return array<string,mixed> */
    private function source(int $actor, string $uuid, ?int $rotationId = null): array
    {
        $match = $this->floating->activationCandidates($actor, $uuid);
        $server = $this->cloud->server($match['serverId'])['data'] ?? null;
        if (! is_array($server) || ($server['id'] ?? null) !== $match['serverId']
            || ($server['ipv4'] ?? null) !== $match['primaryIp']
            || ($server['status'] ?? null) !== 'running' || ($server['locked'] ?? false) !== false
            || ! is_string($server['datacenter'] ?? null)) {
            throw new RuntimeException('Smart rotation server identity is unverified.');
        }
        ManageAdminArianetOperations::assertNoActive($match['serverId'], $rotationId);
        if (DB::table('arianet_cloud_ipv4_changes')->where('active_server_id', $match['serverId'])
            ->where(function ($query): void {
                $query->where('status', '!=', 'prepared')->orWhere('expires_at', '>', now());
            })->exists()) {
            throw new RuntimeException('A primary IPv4 change is pending.');
        }
        $pending = DB::table(self::TABLE)->where('operation', '!=', self::OPERATION)->whereNotNull('active_key')
            ->where(function ($query): void {
                $query->where('status', '!=', 'prepared')->orWhere('expires_at', '>', now());
            })->get();
        foreach ($pending as $row) {
            $intent = self::decode($row->snapshot);
            if (($match['sourceId'] !== null && (int) $row->floating_id === $match['sourceId'])
                || ($intent['serverId'] ?? null) === $match['serverId'] || ($intent['target'] ?? null) === $match['serverId']) {
                throw new RuntimeException('A competing Floating IPv4 operation is pending.');
            }
        }
        foreach (array_unique([$match['primaryIp'], $match['currentIp']]) as $ip) {
            ManageAdminArianetOperations::assertNoHostOperation($ip, $rotationId);
            ManageAdminArianetOperations::assertHostAvailable($ip);
        }
        $plan = $this->replacement->previewSource($actor, $uuid);
        if ($plan['oldIp'] !== $match['currentIp'] || $plan['node']['disabled'] === true) {
            throw new RuntimeException('Smart rotation Node identity changed or is disabled.');
        }
        $plan['node'] = array_intersect_key($plan['node'], array_flip(['uuid', 'name', 'address', 'port', 'disabled', 'profileUuid', 'inboundUuids']));
        if ($plan['dnsRecords'] !== [] && config('services.cloudflare.dns_writes_enabled') !== true) {
            throw new RuntimeException('Cloudflare writes are disabled.');
        }
        $recordIds = array_map(static fn (array $entry): string => $entry['record']['id'], $plan['dnsRecords']);
        $this->dns->assertOnlyIpReferences($actor, $match['currentIp'], $recordIds);

        return [
            'uuid' => $match['uuid'], 'serverId' => $match['serverId'], 'sourceId' => $match['sourceId'],
            'primaryIp' => $match['primaryIp'], 'currentIp' => $match['currentIp'],
            'datacenter' => $server['datacenter'], 'plan' => $plan,
        ];
    }

    /** @param array<string,mixed> $state */
    private function assertSource(int $actor, array $state, int $rotationId): void
    {
        $fresh = $this->source($actor, $state['uuid'], $rotationId);
        $plan = $fresh['plan'];
        unset($fresh['plan']);
        // JSON object keys may be reordered by MySQL.
        if ($fresh != array_intersect_key($state, $fresh)
            || self::planIdentity($plan) != self::planIdentity($state['plan'])
            || ! hash_equals($state['fingerprint'], $this->guest->host($state['primaryIp'])['fingerprint'])) {
            throw new RuntimeException('Approved smart rotation targets or SSH identity changed.');
        }
    }

    /** @param array<string,mixed> $state
     * @param  array<string,mixed>  $plan
     */
    public static function assertApprovedCutover(array $state, array $plan): void
    {
        if ($plan['newIp'] !== $state['newIp'] || self::planIdentity($plan) != self::planIdentity($state['plan'])) {
            throw new RuntimeException('Smart rotation cutover targets changed after approval.');
        }
    }

    /** @param array<string,mixed> $plan
     * @return array<string,mixed>
     */
    private static function planIdentity(array $plan): array
    {
        $node = array_intersect_key($plan['node'], array_flip(['uuid', 'address', 'port', 'disabled', 'profileUuid', 'inboundUuids']));
        $hosts = array_map(static fn (array $host): array => array_intersect_key($host, array_flip(['uuid', 'address', 'port', 'disabled', 'profileUuid', 'inboundUuid', 'nodes', 'association'])), $plan['hosts']);
        $records = array_map(static fn (array $entry): array => [
            'zoneId' => $entry['zoneId'], 'hostname' => $entry['hostname'],
            'record' => array_intersect_key($entry['record'], array_flip(['id', 'name', 'type', 'content', 'proxied'])),
        ], $plan['dnsRecords']);

        return ['oldIp' => $plan['oldIp'], 'node' => $node, 'hosts' => $hosts, 'records' => $records];
    }

    private function guard(int $actor): void
    {
        $this->access->handle($actor);
        if (! self::enabled()) {
            throw new RuntimeException('Smart Floating IPv4 rotation is disabled.');
        }
    }

    private function row(int $actor, int $id): object
    {
        $row = DB::table(self::TABLE)->where('id', $id)->where('actor_user_id', $actor)
            ->where('operation', self::OPERATION)->first();
        if ($row === null) {
            throw new RuntimeException('Smart rotation operation does not exist.');
        }

        return $row;
    }

    /** @param array<string,mixed> $state */
    private function save(int $id, string $from, string $to, array $state): void
    {
        $values = ['status' => $to, 'snapshot' => self::encode($state), 'updated_at' => now()];
        if (in_array($to, ['switched', 'duplicate', 'reviewed'], true)) {
            $values['active_key'] = null;
        }
        if (DB::table(self::TABLE)->where('id', $id)->where('operation', self::OPERATION)
            ->where('status', $from)->update($values) !== 1) {
            throw new RuntimeException('Smart rotation checkpoint changed.');
        }
    }

    /** @param array<string,mixed> $state */
    private static function encode(array $state): string
    {
        return json_encode($state, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** @return array<string,mixed> */
    private static function decode(string $snapshot): array
    {
        $state = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($state) || array_is_list($state)) {
            throw new RuntimeException('Smart rotation snapshot is invalid.');
        }

        return $state;
    }
}
