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
            $state = null;
            try {
                $state = $coordination->status($this->actorId, $this->serverId);
            } catch (Throwable) {
                // Keep the original exception as the primary diagnostic.
            }

            $next = is_array($state) ? ($state['next'] ?? null) : null;
            $stepKind = null;
            if (is_array($state) && is_int($next) && is_array($state['steps'] ?? null)) {
                $step = $state['steps'][$next] ?? null;
                $stepKind = is_array($step) && is_string($step['kind'] ?? null) ? $step['kind'] : null;
            }

            Log::warning('IPv4 continuation requires inspection.', [
                'operation_id' => $this->operationId,
                'reason_code' => self::reasonCode($exception),
                'exception' => $exception::class,
                'stage' => is_array($state) ? ($state['stage'] ?? 'unknown') : 'unavailable',
                'step_kind' => $stepKind,
            ]);
        }
    }

    private static function reasonCode(Throwable $exception): string
    {
        return match ($exception->getMessage()) {
            'Cloud DNS/Node coordination writes are disabled.' => 'coordination_write_gate_disabled',
            'IPv4 coordination is unavailable or already registered.' => 'coordination_checkpoint_unavailable',
            'Cloud IPv4 or operation status changed.' => 'cloud_ipv4_or_status_changed',
            'Selected Node management endpoint changed.',
            'Selected Node management endpoint changed before update.' => 'node_endpoint_changed',
            'Node address update has not been verified.' => 'node_address_unverified',
            'DNS update has not been verified.' => 'dns_record_unverified',
            'Provider outcome requires GET reconciliation; do not repeat.' => 'provider_outcome_uncertain',
            default => 'unclassified_failure',
        };
    }
}
