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
        } catch (Throwable $exception) {
            // Keep the durable checkpoint. Log only safe diagnostic metadata;
            // provider messages and response bodies may contain sensitive data.
            $state = null;
            try {
                $state = $coordination->status($this->actorId, $this->serverId);
            } catch (Throwable) {
                // The original failure remains the primary diagnostic.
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
                'identity_fields' => self::identityFields($exception),
            ]);
        }
    }

    /** @return list<string> */
    private static function identityFields(Throwable $exception): array
    {
        $prefix = 'Node identity changed during coordination: ';
        if (! str_starts_with($exception->getMessage(), $prefix)) {
            return [];
        }

        $fields = explode(',', substr($exception->getMessage(), strlen($prefix)));

        return array_values(array_filter(
            $fields,
            static fn (string $field): bool => preg_match('/\\A[a-zA-Z][a-zA-Z0-9_]*\\z/D', $field) === 1,
        ));
    }

    private static function reasonCode(Throwable $exception): string
    {
        if (str_starts_with($exception->getMessage(), 'Node identity changed during coordination:')) {
            return 'node_identity_changed';
        }

        return match ($exception->getMessage()) {
            'Cloud DNS/Node coordination writes are disabled.' => 'coordination_write_gate_disabled',
            'IPv4 coordination is unavailable or already registered.' => 'coordination_checkpoint_unavailable',
            'Cloud IPv4 or operation status changed.' => 'cloud_ipv4_or_status_changed',
            'Node identity changed during coordination.' => 'node_identity_changed',
            'Node address update has not been verified.' => 'node_address_unverified',
            'DNS update has not been verified.' => 'dns_record_unverified',
            'Provider outcome requires manual GET reconciliation; do not repeat.' => 'provider_outcome_uncertain',
            default => 'unclassified_failure',
        };
    }
}
