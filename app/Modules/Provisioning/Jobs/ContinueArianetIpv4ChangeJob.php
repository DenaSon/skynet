<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Provisioning\Application\ChangeAdminArianetIpv4;
use App\Modules\Provisioning\Application\CoordinateAdminArianetIpv4;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Resume the already approved operation; never submit another Cloud change. */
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
            if ($row === null || $row['id'] !== $this->operationId || ! $row['owner'] || ! $row['automatic']) {
                return;
            }
            if ($row['status'] === 'accepted') {
                $row = $changes->reconcile($this->actorId, $this->serverId, $this->operationId);
                if ($row['status'] === 'accepted') {
                    $this->release(5);

                    return;
                }
            }
            if ($row['status'] !== 'awaiting_coordination') {
                return;
            }
            $state = $coordination->status($this->actorId, $this->serverId);
            if ($state === null) {
                $coordination->prepare($this->actorId, $this->serverId, $this->operationId, 3);
                $this->release(2);

                return;
            }
            if ($state['operationId'] !== $this->operationId || $state['version'] !== 3 || ! $state['owner']) {
                return;
            }
            $index = $state['next'];
            if ($index === null || $state['steps'][$index]['state'] !== 'ready') {
                // An uncertain write is never replayed; the operator can
                // verify its outcome using the existing GET-only recovery.
                return;
            }
            $coordination->executeNext($this->actorId, $this->serverId, $index, $this->operationId, 3);
            $this->release(2);
        } catch (Throwable) {
            // Keep the durable checkpoint and avoid leaking remote errors.
            Log::warning('IPv4 continuation requires inspection.', ['operation_id' => $this->operationId]);
        }
    }
}
