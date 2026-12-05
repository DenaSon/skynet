<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Provisioning\Application\ChangeAdminArianetIpv4;
use App\Modules\Provisioning\Application\CoordinateAdminArianetIpv4;
use App\Support\CriticalOperationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/** Resume the already approved IPv4 operation; never submit another Cloud change. */
final class ContinueArianetIpv4ChangeJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 50;

    public int $timeout = 55;

    public int $uniqueFor = 900;

    public function __construct(public int $actorId, public int $serverId, public int $operationId)
    {
        $this->onConnection(ProviderQueueConnection::name());
    }

    public function uniqueId(): string
    {
        return 'arianet:ipv4:continue:'.$this->operationId;
    }

    public function handle(ChangeAdminArianetIpv4 $changes, CoordinateAdminArianetIpv4 $coordination): void
    {
        $stopBefore = microtime(true) + 35;
        $stage = 'cloud_result';
        try {
            $row = $changes->status($this->actorId, $this->serverId);
            if ($row === null || $row['id'] !== $this->operationId || ! $row['owner']) {
                return;
            }

            // Even a legacy accepted Cloud action must be reconciled by GET.
            // Only automatic checkpoints may continue into Node/DNS writes.
            if ($row['status'] === 'accepted') {
                $row = $changes->reconcile($this->actorId, $this->serverId, $this->operationId);
                if ($row['status'] === 'accepted') {
                    if ($this->attempts() < $this->tries) {
                        $this->release(5);
                    } else {
                        CriticalOperationLog::failure('ipv4_change', 'cloud_result', [
                            'operation_id' => $this->operationId, 'server_id' => $this->serverId,
                        ], new RuntimeException('New IPv4 is not independently verified.'));
                    }

                    return;
                }
            }

            if ($row['status'] !== 'awaiting_coordination' || ! $row['automatic']) {
                return;
            }

            $stage = 'continuation';
            $state = $coordination->status($this->actorId, $this->serverId);
            $preparedNow = $state === null;
            if ($preparedNow) {
                $state = $coordination->prepare($this->actorId, $this->serverId, $this->operationId);
            }
            if (in_array($state['stage'], ['completed', 'historical_reviewed', 'superseded'], true)) {
                return;
            }
            if ($state['next'] !== null && $state['steps'][$state['next']]['state'] === 'uncertain') {
                // A worker terminated after the claim may not have reached its catch.
                // Never replay it; expose the exact checkpoint for GET reconciliation.
                if ($this->attempts() > 1) {
                    $step = $state['steps'][$state['next']];
                    CriticalOperationLog::failure('ipv4_change', $step['kind'] === 'node' ? 'node_address' : 'dns_update', [
                        'operation_id' => $this->operationId, 'server_id' => $this->serverId,
                    ], new RuntimeException('Provider outcome requires GET reconciliation; do not repeat.'), $step['targetId']);
                }

                return;
            }

            // prepare() just completed the full dependency audit. Do not
            // repeat it before the first write in this same queue execution.
            // A resumed operation performs one fresh scoped audit.
            $done = $coordination->continueDns(
                $this->actorId,
                $this->serverId,
                $this->operationId,
                preflightAlreadyVerified: $preparedNow,
                stopBefore: $stopBefore,
            );
            if (! $done) {
                if ($this->attempts() < $this->tries) {
                    $this->release(1);
                } else {
                    throw new RuntimeException('IPv4 continuation time budget exhausted.');
                }
            }
        } catch (Throwable $exception) {
            if (CoordinateAdminArianetIpv4::retryableReadFailure($exception) && $this->attempts() < $this->tries) {
                $this->release(5);

                return;
            }
            if (! CriticalOperationLog::reported($exception)) {
                $target = null;
                if ($stage === 'continuation') {
                    try {
                        $state = $coordination->status($this->actorId, $this->serverId);
                        if ($state !== null && $state['operationId'] === $this->operationId && $state['next'] !== null) {
                            $step = $state['steps'][$state['next']];
                            $stage = $step['kind'] === 'node' ? 'node_address' : 'dns_update';
                            $target = $step['targetId'];
                        }
                    } catch (Throwable) {
                        // Retain the operation-level diagnostic if its checkpoint cannot be read.
                    }
                }
                CriticalOperationLog::failure('ipv4_change', $stage, [
                    'operation_id' => $this->operationId, 'server_id' => $this->serverId,
                ], $exception, $target);
            }
        }
    }
}
