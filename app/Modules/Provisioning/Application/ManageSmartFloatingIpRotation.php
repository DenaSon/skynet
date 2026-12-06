<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use App\Modules\Provisioning\Infrastructure\Arianet\ArianetCloudReadClient;
use App\Modules\Provisioning\Infrastructure\NodeSetup\FloatingIpv4Guest;
use App\Modules\Provisioning\Jobs\ContinueSmartFloatingIpRotationJob;
use App\Modules\Provisioning\Jobs\ProviderQueueConnection;
use App\Support\CriticalOperationLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * One approved Floating IPv4 rotation. Child receipts remain authoritative.
 * Retirement is limited to the approved old Floating IPv4, after verified cutover.
 */
final readonly class ManageSmartFloatingIpRotation
{
    private const TABLE = 'arianet_cloud_floating_operations';

    private const OPERATION = 'rotation';

    private const RETIRE_READY = ['retire_ready', 'guest_retired', 'assignment_retired'];

    private const RETIRE_PENDING = ['retiring_guest', 'retiring_assignment', 'retiring_resource'];

    private const RUNNING = ['queued', 'purchasing', 'purchased', 'assigning', 'assigned', 'configuring', 'ready', 'activating',
        ...self::RETIRE_READY, ...self::RETIRE_PENDING];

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
    public function prepare(int $actor, string $uuid, ?int $selection = null): array
    {
        $this->guard($actor);
        $source = $this->source($actor, $uuid, selection: $selection);
        $serverId = $source['serverId'];
        $key = 'rotation:'.$serverId;
        $quote = $this->inventory->floatingPurchaseQuote($actor, $source['datacenter']);
        $host = $this->guest->host($source['primaryIp']);
        $snapshot = $source + ['quote' => $quote, 'fingerprint' => $host['fingerprint']];
        if ($source['sourceId'] !== null) {
            try {
                $old = $this->floating->retirementSource($actor, $source['sourceId']);
                if ($old['ip'] === $source['currentIp'] && $old['serverId'] === $serverId
                    && $old['targetIp'] === $source['primaryIp'] && $old['datacenter'] === $source['datacenter']
                    && hash_equals($host['fingerprint'], $old['fingerprint'])) {
                    $snapshot['retirement'] = $old;
                }
            } catch (Throwable $exception) {
                // Ineligible retirement must not prevent a safe address change.
                CriticalOperationLog::failure('cloud_operation', 'continuation', ['server_id' => $serverId], $exception);
            }
        }
        $token = bin2hex(random_bytes(12));

        $id = DB::transaction(function () use ($actor, $snapshot, $token, $key): int {
            // An unconfirmed preview is not a paid operation. Allow the same
            // operator to replace it; confirmation and expiry race by status CAS.
            DB::table(self::TABLE)->where('active_key', $key)->where('operation', self::OPERATION)
                ->where('status', 'prepared')->where(function ($query) use ($actor): void {
                    $query->where('expires_at', '<=', now())->orWhere('actor_user_id', $actor);
                })->update(['status' => 'expired', 'active_key' => null, 'updated_at' => now()]);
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
        if (! in_array($row->status, self::RUNNING, true)) {
            throw new RuntimeException('Smart rotation is not resumable.');
        }

        ContinueSmartFloatingIpRotationJob::dispatch($actor, $id);
    }

    /**
     * Client acceptance is factual evidence, not another purchase approval.
     * No reservation is held while waiting for TTL or a real client test.
     */
    public function acceptClient(int $actor, int $id): void
    {
        $this->guard($actor);
        ProviderQueueConnection::name();
        Cache::lock('arianet:fip:rotation:'.$id, 120)->block(2, function () use ($actor, $id): void {
            $row = $this->row($actor, $id);
            $state = self::decode($row->snapshot);
            $retry = $row->status === 'retained' && ($state['reviewStage'] ?? null) === 'retire_ready'
                && ! isset($state['receipts']['retiring_guest']);
            if (($row->status !== 'switched' && ! $retry) || ! isset($state['retirement'], $state['retireAfter'])
                || now()->timestamp < $state['retireAfter'] || ($state['bankRecorded'] ?? false) !== true || ! self::regionalClear($state)) {
                throw new RuntimeException('Old Floating IPv4 retirement is not eligible.');
            }
            Cache::lock('arianet:ipv4:'.$state['serverId'], 120)->block(2, function () use ($id, $state, $row): void {
                ManageAdminArianetOperations::assertNoActive($state['serverId']);
                if (DB::table('arianet_cloud_ipv4_changes')->where('active_server_id', $state['serverId'])->exists()) {
                    throw new RuntimeException('A primary IPv4 change is pending.');
                }
                $key = 'rotation:'.$state['serverId'];
                DB::table(self::TABLE)->where('active_key', $key)->where('status', 'prepared')
                    ->where('expires_at', '<=', now())->update(['status' => 'expired', 'active_key' => null, 'updated_at' => now()]);
                if (DB::table(self::TABLE)->where('active_key', $key)->exists()) {
                    throw new RuntimeException('Another smart rotation is pending.');
                }
                $state['clientAcceptedAt'] = now()->timestamp;
                if (DB::table(self::TABLE)->where('id', $id)->where('status', $row->status)
                    ->whereNull('active_key')->update([
                        'status' => 'retire_ready', 'active_key' => $key,
                        'snapshot' => self::encode($state), 'updated_at' => now(),
                    ]) !== 1) {
                    throw new RuntimeException('Client acceptance is already consumed.');
                }
            });
        });

        $this->resume($actor, $id);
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
    public function workerFailed(int $actor, int $id, ?Throwable $exception = null): void
    {
        Cache::lock('arianet:fip:rotation:'.$id, 120)->block(2, function () use ($actor, $id, $exception): void {
            $row = $this->row($actor, $id);
            if (! in_array($row->status, self::RUNNING, true)) {
                return;
            }
            $state = self::decode($row->snapshot);
            $state['reviewStage'] = $row->status;
            if ($exception !== null) {
                $state['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception);
            }
            $this->stop($id, $row->status, $state);
            if ($exception !== null) {
                $ids = ['operation_id' => $id];
                if (is_int($state['serverId'] ?? null)) {
                    $ids['server_id'] = $state['serverId'];
                }
                if (is_int($state['childId'] ?? null)) {
                    $ids['child_id'] = $state['childId'];
                }
                CriticalOperationLog::failure('cloud_operation', 'continuation', $ids, $exception, checkpoint: $row->status);
            }
        });
    }

    /** The latest owner-bound operation remains discoverable after leaving Telegram. */
    public function recent(int $actor, string $uuid): ?int
    {
        $this->access->handle($actor);
        $row = DB::table(self::TABLE)->where('operation', self::OPERATION)->where('actor_user_id', $actor)
            ->where(function ($query) use ($uuid): void {
                $query->where('snapshot->uuid', strtolower($uuid))->orWhereJsonContains('snapshot->nodeUuids', strtolower($uuid))
                    ->orWhereJsonContains('snapshot->ingressNodeUuids', strtolower($uuid));
            })->whereNotIn('status', ['prepared', 'expired', 'cancelled'])
            ->latest('id')->value('id');

        return $row === null ? null : (int) $row;
    }

    /**
     * Execute at most one checkpoint. False means the worker may poll again.
     * The child intent is stored atomically before its one-shot confirmation.
     */
    public function advance(int $actor, int $id, ?int &$delay = null): bool
    {
        $delay = 10;
        $this->guard($actor);

        return Cache::lock('arianet:fip:rotation:'.$id, 120)->block(2, function () use ($actor, $id, &$delay): bool {
            $row = $this->row($actor, $id);
            $state = self::decode($row->snapshot);
            $stage = $row->status;
            if (! in_array($stage, self::RUNNING, true)) {
                return true;
            }

            try {
                if (in_array($stage, ['purchasing', 'assigning', 'configuring', 'activating', ...self::RETIRE_PENDING], true)) {
                    return $this->poll($actor, $id, $stage, $state, $delay);
                }
                if (in_array($stage, self::RETIRE_READY, true)) {
                    $this->retire($actor, $id, $stage, $state);
                    $delay = 1;

                    return false;
                }
                // The ready stage only prepares a child. That child audits the
                // exact approved target and revalidates it before any cutover.
                if ($stage !== 'ready') {
                    $this->assertSource($actor, $state, $id);
                }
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
                    if (isset($state['retirement'])) {
                        try {
                            $state['retireDelay'] = $this->dns->retirementDelay($actor, $state['plan']['dnsRecords'], $state['currentIp']);
                        } catch (Throwable) {
                            unset($state['retirement']);
                        }
                    }
                    $this->startChild($actor, $id, $stage, 'activating', $state, function () use ($actor, $state, $id): array {
                        $child = $this->floating->prepareActivation($actor, $state['uuid'], $state['newFloatingId'], rotationId: $id, selection: $state['selection'] ?? null);
                        $this->assertChildTarget($state, $child['snapshot'], 'serverId');
                        if ($child['snapshot']['fingerprint'] !== $state['fingerprint']
                            || $child['snapshot']['sourceId'] !== $state['sourceId']) {
                            throw new RuntimeException('Approved smart rotation identity changed.');
                        }
                        self::assertApprovedCutover($state, $child['snapshot']['cutover']);

                        return $child;
                    });
                }

                $delay = 1;

                return false;
            } catch (Throwable $exception) {
                // In particular, do not replay a provider call after an unknown outcome.
                $current = $this->row($actor, $id);
                $currentState = self::decode($current->snapshot);
                if (($current->status === $stage || in_array($stage, ['purchasing', 'assigning', 'configuring', 'activating', ...self::RETIRE_PENDING], true))
                    && CoordinateAdminArianetIpv4::retryableReadFailure($exception)) {
                    $delay = 10;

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
                $currentState['lastFailure'] = CriticalOperationLog::infrastructureFailureDetails($exception);
                // A failed preflight before dispatch must not leave the Node
                // reserved indefinitely. Retain the old address and report it.
                $this->stop($id, $current->status, $currentState);
                $ids = ['operation_id' => $id, 'server_id' => $currentState['serverId']];
                if (is_int($currentState['childId'] ?? null)) {
                    $ids['child_id'] = $currentState['childId'];
                }
                CriticalOperationLog::failure('cloud_operation', 'continuation', $ids, $exception, checkpoint: $current->status);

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
            unset($state['childStatus']);
            $state['receipts'][$to] = $child['id'];
            $this->save($id, $from, $to, $state);

            return $child;
        });
        // The confirmation token is intentionally not persisted by the parent.
        // A crash before dispatch requires review rather than guessing/rebuying.
        $this->floating->confirm($actor, $child['id'], $child['token']);
    }

    /** @param array<string,mixed> $state */
    private function poll(int $actor, int $id, string $stage, array $state, ?int &$delay = null): bool
    {
        $childId = $state['childId'];
        $child = $this->floating->status($actor, $childId);
        if ($stage === 'activating' && $child['status'] === 'reserved' && ($child['snapshot']['stepwiseActivation'] ?? false) === true) {
            $this->floating->advanceSmartActivation($actor, $childId, $id);
            $delay = 1;

            return false;
        }
        if ($child['status'] === 'accepted'
            || (in_array($stage, ['configuring', 'activating', 'retiring_guest'], true) && in_array($child['status'], ['reserved', 'uncertain'], true))) {
            $this->floating->reconcile($actor, $childId);
            $child = $this->floating->status($actor, $childId);
        }
        if ($child['status'] === 'accepted' || (in_array($stage, ['configuring', 'activating', 'retiring_guest'], true) && $child['status'] === 'reserved')) {
            return false;
        }
        if ($child['status'] !== 'completed') {
            $state['reviewStage'] = $stage;
            $state['childStatus'] = $child['status'];
            $failure = $child['snapshot']['lastFailure'] ?? $child['snapshot']['transferState']['lastFailure'] ?? null;
            if (is_array($failure)) {
                $state['lastFailure'] = $failure;
            }
            if ($stage === 'purchasing' && $this->failedPurchaseResolved($actor, $id, $state, $child)) {
                $this->save($id, $stage, 'failed', $state);
            } else {
                $this->stop($id, $stage, $state);
            }

            return true;
        }

        $delay = 1;
        $state['childStatus'] = 'completed';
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
        if (in_array($stage, self::RETIRE_PENDING, true)) {
            if ($child['floatingId'] !== $state['retirement']['id']
                || ($stage === 'retiring_guest' && ($child['snapshot']['guestResult']['state'] ?? null) !== 'absent')) {
                throw new RuntimeException('Old Floating IPv4 retirement receipt is unverified.');
            }
            $next = match ($stage) {
                'retiring_guest' => 'guest_retired',
                'retiring_assignment' => 'assignment_retired',
                'retiring_resource' => 'completed',
            };
            if ($next === 'completed') {
                app(NetworkIpRegistry::class)->releaseIngress($state['currentIp'], $state['retirement']['id']);
            }
            $this->save($id, $stage, $next, $state);

            return $next === 'completed';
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
            if ($stage === 'purchasing' && $child['status'] === 'failed') {
                $before = $state;
                if ($this->failedPurchaseResolved($actor, $id, $state, $child)) {
                    $this->save($id, 'review', 'failed', $state);
                } elseif ($before != $state) {
                    $this->save($id, 'review', 'review', $state);
                }

                return;
            }
            if ($child['status'] === 'completed' && $stage === 'activating') {
                $this->completeCutover($actor, $id, 'review', $state, $child);

                return;
            }
            if ($child['status'] === 'completed' && in_array($stage, self::RETIRE_PENDING, true)) {
                // A cleanup review has already released its server reservation.
                // Do not continue destructive steps from a historical approval.
                $state['childStatus'] = 'completed';
                if ($stage === 'retiring_resource') {
                    app(NetworkIpRegistry::class)->releaseIngress($state['currentIp'], $state['retirement']['id']);
                }
                $this->save($id, 'review', $stage === 'retiring_resource' ? 'completed' : 'retained', $state);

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

    /** @param array<string,mixed> $state
     * @param  array<string,mixed>  $child
     */
    private function failedPurchaseResolved(int $actor, int $id, array &$state, array $child): bool
    {
        if ($child['status'] !== 'failed' || $child['operation'] !== 'create'
            || ($state['receipts']['purchasing'] ?? null) !== $child['id']
            || ($state['childId'] ?? null) !== $child['id'] || isset($state['newFloatingId'])
            || ($child['snapshot']['rotationId'] ?? null) !== $id
            || $child['floatingId'] === null || $child['actionId'] === null) {
            return false;
        }
        try {
            $absent = $this->floating->failedPurchaseAbsent($actor, $child['id'], $id);
        } catch (Throwable $exception) {
            // A failed read cannot release the parent. Explicit inspection may
            // retry only these GETs; do not retry the paid POST.
            CriticalOperationLog::failure('cloud_operation', 'cloud_result', ['operation_id' => $id, 'child_id' => $child['id']], $exception);
            $absent = false;
        }
        $fresh = $this->floating->status($actor, $child['id']);
        $state['childStatus'] = 'failed';
        if (is_array($fresh['snapshot']['lastFailure'] ?? null)) {
            $state['lastFailure'] = $fresh['snapshot']['lastFailure'];
        }
        $state['failedPurchaseResourceMissing'] = $absent;
        $state['failedPurchaseResourceId'] = $child['floatingId'];

        return $absent;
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
        if (($result['stage'] ?? null) !== 'completed' || ($result['nodeAddressStage'] ?? null) !== 'verified') {
            throw new RuntimeException('Smart rotation cutover is not verified.');
        }
        // NW-05 captures the allocation. Verify it independently because the
        // existing registry capture deliberately does not propagate DB failures.
        $registry = app(NetworkIpRegistry::class);
        foreach ($state['nodeUuids'] ?? [$state['uuid']] as $uuid) {
            if ($this->replacement->currentIpv4($actor, $uuid)['ip'] !== $state['newIp']) {
                throw new RuntimeException('Smart rotation Node endpoint is not verified.');
            }
            $registry->capturePrimary(NetworkIpRegistry::NODE_RESOURCE, $uuid, $state['newIp'], $state['currentIp']);
            if (! $registry->hasActiveNode($state['newIp'], $uuid)) {
                throw new RuntimeException('Verified Node allocation was not recorded in the IP bank.');
            }
        }
        if (($state['plan']['addressScoped'] ?? false) === true && ! in_array($state['uuid'], $state['nodeUuids'] ?? [], true)) {
            $anchor = $this->replacement->currentIpv4($actor, $state['uuid']);
            if ($anchor['ip'] !== $state['plan']['managementIp'] || $anchor['address'] !== $state['plan']['node']['address']) {
                throw new RuntimeException('Node endpoint changed or is disabled.');
            }
        }
        if (($state['plan']['addressScoped'] ?? false) === true && ($state['nodeUuids'] ?? []) === []) {
            $registry->assign($state['newIp'], NetworkIpRegistry::INGRESS_RESOURCE, (string) $state['newFloatingId']);
            if (! $registry->hasActiveIngress($state['newIp'], $state['newFloatingId'])) {
                throw new RuntimeException('Verified ingress allocation was not recorded in the IP bank.');
            }
        }
        $state['cutoverResult'] = $result;
        $state['childStatus'] = 'completed';
        $state['bankRecorded'] = true;
        $state['switchedAt'] = now()->timestamp;
        if (isset($state['retirement'], $state['retireDelay'])) {
            $state['retireAfter'] = $state['switchedAt'] + $state['retireDelay'];
        }
        $this->save($id, $from, 'switched', $state);
    }

    /** @param array<string,mixed> $state */
    private function retire(int $actor, int $id, string $stage, array $state): void
    {
        $this->assertRetirementSafe($actor, $id, $stage, $state);
        $old = $state['retirement'];
        $next = match ($stage) {
            'retire_ready' => 'retiring_guest',
            'guest_retired' => 'retiring_assignment',
            'assignment_retired' => 'retiring_resource',
            default => throw new RuntimeException('Invalid Floating IPv4 retirement stage.'),
        };
        $this->startChild($actor, $id, $stage, $next, $state, function () use ($actor, $id, $stage, $old): array {
            $child = match ($stage) {
                'retire_ready' => $this->floating->prepareGuest($actor, $old['id'], 'remove', $old['fingerprint'], rotationId: $id),
                'guest_retired' => $this->floating->prepareOperation($actor, $old['id'], 'unassign', rotationId: $id),
                'assignment_retired' => $this->floating->prepareOperation($actor, $old['id'], 'delete', rotationId: $id),
            };
            $snapshot = $child['snapshot'];
            if ($snapshot['id'] !== $old['id'] || $snapshot['ip'] !== $old['ip']
                || $snapshot['datacenter'] !== $old['datacenter'] || $snapshot['protected'] !== false
                || $snapshot['serverId'] !== ($stage === 'assignment_retired' ? null : $old['serverId'])
                || ($stage === 'retire_ready' && $snapshot['targetIp'] !== $old['targetIp'])) {
                throw new RuntimeException('Approved old Floating IPv4 identity changed.');
            }

            return $child;
        });
    }

    /** @param array<string,mixed> $state */
    private function assertRetirementSafe(int $actor, int $id, string $stage, array $state): void
    {
        $old = $state['retirement'] ?? null;
        if (! is_array($old) || $old['id'] !== $state['sourceId'] || $old['id'] === $state['newFloatingId']
            || $old['ip'] !== $state['currentIp'] || $old['ip'] === $state['primaryIp'] || $old['ip'] === $state['newIp']
            || ($state['bankRecorded'] ?? false) !== true || ! isset($state['clientAcceptedAt'], $state['retireAfter'])
            || $state['clientAcceptedAt'] < $state['retireAfter']) {
            throw new RuntimeException('Old address is not approved for retirement.');
        }
        ManageAdminArianetOperations::assertNoActive($state['serverId'], $id);
        if (DB::table('arianet_cloud_ipv4_changes')->where('active_server_id', $state['serverId'])->exists()) {
            throw new RuntimeException('A primary IPv4 change is pending.');
        }
        $server = $this->cloud->server($state['serverId'])['data'] ?? null;
        $new = $this->inventory->floatingIp($actor, $state['newFloatingId']);
        if (! is_array($server) || ($server['ipv4'] ?? null) !== $state['primaryIp']
            || ($server['id'] ?? null) !== $state['serverId'] || ($server['status'] ?? null) !== 'running'
            || ($server['locked'] ?? false) !== false || ($server['datacenter'] ?? null) !== $state['datacenter']
            || $new['serverId'] !== $state['serverId'] || $new['ip'] !== $state['newIp']
            || $new['datacenter'] !== $state['datacenter'] || $new['type'] !== 'ipv4') {
            throw new RuntimeException('Replacement Cloud assignment is no longer verified.');
        }

        $nodes = app(ManageAdminNodes::class);
        $ports = [];
        if (($state['plan']['addressScoped'] ?? false) === true && ($state['nodeUuids'] ?? []) === []) {
            $anchor = $nodes->replacementSnapshot($actor, $state['uuid']);
            if ($this->replacement->currentIpv4($actor, $state['uuid'])['ip'] !== $state['plan']['managementIp']
                || ! $anchor['connected'] || $anchor['disabled']) {
                throw new RuntimeException('New Node connection is not verified.');
            }
            $ports[] = $anchor['port'];
        }
        foreach ($state['nodeUuids'] ?? [$state['uuid']] as $uuid) {
            $node = $nodes->replacementSnapshot($actor, $uuid);
            if ($this->replacement->currentIpv4($actor, $uuid)['ip'] !== $state['newIp'] || ! $node['connected'] || $node['disabled']) {
                throw new RuntimeException('New Node connection is not verified.');
            }
            $ports[] = $node['port'];
        }
        foreach ($nodes->replacementAddresses($actor) as $peer) {
            if ($peer['address'] === $old['ip']) {
                throw new RuntimeException('A Node still references the old address.');
            }
        }
        $hosts = app(ManageAdminHosts::class)->replacementInventory($actor);
        foreach ($hosts as $host) {
            if ($host['address'] === $old['ip']) {
                throw new RuntimeException('A Host still references the old address.');
            }
        }
        foreach ($state['plan']['dnsRecords'] as $entry) {
            $record = $this->dns->oneUniqueA($actor, $entry['zoneId'], $entry['zone'], $entry['record']['id']);
            if ($record['name'] !== $entry['hostname'] || $record['content'] !== $state['newIp']
                || $record['proxied'] !== $entry['record']['proxied']) {
                throw new RuntimeException('An approved DNS target changed after cutover.');
            }
        }
        $this->dns->assertNoIpReferences($actor, $old['ip']);
        if (! self::regionalClear($state)) {
            throw new RuntimeException('Fresh regional reachability is not verified.');
        }
        if ($stage === 'retire_ready') {
            $source = $this->floating->retirementSource($actor, $old['id']);
            $keys = array_flip(['id', 'ip', 'datacenter', 'serverId', 'targetIp', 'fingerprint', 'protected']);
            if (array_intersect_key($source, $keys) != array_intersect_key($old, $keys)) {
                throw new RuntimeException('Old Floating IPv4 configuration changed.');
            }
            foreach ($state['plan']['hosts'] as $host) {
                if ($host['disabled'] !== true) {
                    $ports[] = $host['port'];
                }
            }
            $this->guest->assertTcpReady($state['newIp'], array_values(array_unique($ports)));
        }
    }

    /** Existing per-IP regional observation; no additional probe or lock.
     *
     * @param  array<string,mixed>  $state
     */
    public static function regionalClear(array $state): bool
    {
        if (! isset($state['newIp'], $state['switchedAt'])) {
            return false;
        }
        $registry = app(NetworkIpRegistry::class);
        if (($state['plan']['addressScoped'] ?? false) === true && ($state['nodeUuids'] ?? []) === []) {
            $history = $registry->ingressHistory($state['newIp'], $state['newFloatingId']);
        } else {
            $history = $registry->nodeHistory($state['newIp']);
        }
        foreach ($state['nodeUuids'] ?? [$state['uuid']] as $uuid) {
            if (! $registry->hasActiveNode($state['newIp'], $uuid)) {
                return false;
            }
        }

        return ($history['releasedAt'] ?? null) === null
            && ($history['health'] ?? null) === NetworkIpRegistry::HEALTH_CLEAR
            && is_string($history['checkedAt'] ?? null)
            && CarbonImmutable::parse($history['checkedAt'])->timestamp >= $state['switchedAt']
            && CarbonImmutable::parse($history['checkedAt'])->timestamp >= now()->subMinutes(30)->timestamp;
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
        CriticalOperationLog::floatingIpDuplicate($id, $state['serverId']);

        return true;
    }

    /** @return array<string,mixed> */
    private function source(int $actor, string $uuid, ?int $rotationId = null, ?int $selection = null): array
    {
        ['plan' => $plan, 'match' => $match] = $this->floating->rotationSource($actor, $uuid, $selection);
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
            ManageAdminArianetOperations::assertNoHostOperation($ip, $rotationId, $match['serverId']);
            ManageAdminArianetOperations::assertHostAvailable($ip);
        }
        if ($plan['oldIp'] !== $match['currentIp'] || $plan['node']['disabled'] === true) {
            throw new RuntimeException('Smart rotation Node identity changed or is disabled.');
        }
        $keys = array_flip(['uuid', 'name', 'address', 'port', 'disabled', 'profileUuid', 'inboundUuids']);
        $plan['node'] = array_intersect_key($plan['node'], $keys);
        if (isset($plan['nodes'])) {
            $plan['nodes'] = array_map(static fn (array $node): array => array_intersect_key($node, $keys), $plan['nodes']);
        }
        if ($plan['dnsRecords'] !== [] && config('services.cloudflare.dns_writes_enabled') !== true) {
            throw new RuntimeException('Cloudflare writes are disabled.');
        }
        $recordIds = array_map(static fn (array $entry): string => $entry['record']['id'], $plan['dnsRecords']);
        $this->dns->assertOnlyIpReferences($actor, $match['currentIp'], $recordIds);

        return [
            'uuid' => $match['uuid'], 'serverId' => $match['serverId'], 'sourceId' => $match['sourceId'],
            'primaryIp' => $match['primaryIp'], 'currentIp' => $match['currentIp'],
            'datacenter' => $server['datacenter'], 'plan' => $plan,
            ...($selection !== null ? ['selection' => $selection] : []),
            ...(isset($plan['nodes']) ? ['nodeUuids' => array_column($plan['nodes'], 'uuid')] : []),
            ...(isset($plan['ingressNodes']) ? ['ingressNodeUuids' => array_column($plan['ingressNodes'], 'uuid')] : []),
        ];
    }

    /** @param array<string,mixed> $state */
    private function assertSource(int $actor, array $state, int $rotationId): void
    {
        $fresh = $this->source($actor, $state['uuid'], $rotationId, $state['selection'] ?? null);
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

        return ['oldIp' => $plan['oldIp'], 'node' => $node,
            'nodes' => array_map(static fn (array $member): array => array_intersect_key($member, array_flip(['uuid', 'address', 'port', 'disabled', 'profileUuid', 'inboundUuids'])), $plan['nodes'] ?? []),
            'ingressNodes' => array_map(static fn (array $member): array => array_intersect_key($member, array_flip(['uuid', 'address', 'port', 'disabled', 'profileUuid', 'inboundUuids'])), $plan['ingressNodes'] ?? []),
            'hosts' => $hosts, 'records' => $records,
            ...(($plan['addressScoped'] ?? false) === true ? ['addressScoped' => true, 'managementIp' => $plan['managementIp'], 'serverNodeUuids' => $plan['serverNodeUuids']] : [])];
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

    /**
     * Release a failed intent only when its purchase provably never started
     * or was definitively rejected. All possible paid outcomes keep review.
     *
     * @param  array<string,mixed>  $state
     */
    private function stop(int $id, string $stage, array $state): void
    {
        $terminal = $stage === 'queued' && ! isset($state['childId']) && empty($state['receipts']) && ! isset($state['newFloatingId']);
        if ($stage === 'purchasing' && isset($state['childId'], $state['receipts']['purchasing'])
            && $state['childId'] === $state['receipts']['purchasing'] && ! isset($state['newFloatingId'])) {
            $child = DB::table(self::TABLE)->where('id', $state['childId'])->where('operation', 'create')
                ->where('snapshot->rotationId', $id)->whereNull('floating_id')->whereNull('action_id');
            // A prepared child cannot have dispatched a provider POST. CAS
            // against confirmation so only one of expiry or dispatch can win.
            (clone $child)->where('status', 'prepared')->update([
                'status' => 'expired', 'active_key' => null, 'updated_at' => now(),
            ]);
            $childStatus = (clone $child)->whereIn('status', ['expired', 'cancelled', 'failed'])->whereNull('active_key')->value('status');
            $terminal = is_string($childStatus);
            if ($terminal) {
                $state['childStatus'] = $childStatus;
            }
        }
        $this->save($id, $stage, $terminal ? 'failed' : (in_array($stage, self::RETIRE_READY, true) ? 'retained' : 'review'), $state);
    }

    /** @param array<string,mixed> $state */
    private function save(int $id, string $from, string $to, array $state): void
    {
        $values = ['status' => $to, 'snapshot' => self::encode($state), 'updated_at' => now()];
        if (in_array($to, ['switched', 'duplicate', 'reviewed', 'retained', 'completed', 'failed'], true)
            || ($to === 'review' && in_array($state['reviewStage'] ?? null, self::RETIRE_PENDING, true))) {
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
