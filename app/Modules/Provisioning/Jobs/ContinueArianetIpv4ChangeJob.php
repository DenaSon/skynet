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
                    $this->release(5);

                    return;
                }
            }

            if ($row['status'] !== 'awaiting_coordination' || ! $row['automatic']) {
                return;
            }

            $state = $coordination->status($this->actorId, $this->serverId);
            $preparedNow = $state === null;
            if ($preparedNow) {
                $state = $coordination->prepare($this->actorId, $this->serverId, $this->operationId);
            }
            if ($state['stage'] === 'completed') {
                return;
            }

            // prepare() just completed the full dependency audit. Do not
            // repeat it before the first write in this same queue execution.
            // A resumed operation performs one fresh scoped audit.
            $coordination->continueDns(
                $this->actorId,
                $this->serverId,
                $this->operationId,
                preflightAlreadyVerified: $preparedNow,
            );
        } catch (Throwable $exception) {
            if (! CriticalOperationLog::expected($exception)) {
                CriticalOperationLog::failure('ipv4_change', 'continuation', [
                    'operation_id' => $this->operationId, 'server_id' => $this->serverId,
                ], $exception);
            }
        }
    }
}
