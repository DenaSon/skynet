<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Provisioning\Application\ManageAdminArianetFloatingIps;
use App\Support\CriticalOperationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

final class ContinueFloatingIpAssignmentJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 50;

    public int $timeout = 55;

    public int $uniqueFor = 900;

    public int $backoff = 10;

    public function __construct(public int $actorId, public int $operationId)
    {
        $this->onConnection(ProviderQueueConnection::name());
    }

    public function uniqueId(): string
    {
        return 'arianet:fip:assignment:'.$this->operationId;
    }

    public function handle(ManageAdminArianetFloatingIps $operations): void
    {
        try {
            if ($operations->advanceAssignment($this->actorId, $this->operationId)) {
                return;
            }
        } catch (LockTimeoutException) {
            // The existing server lease is held by another operation.
        }
        if ($this->attempts() >= $this->tries) {
            throw new RuntimeException('Floating assignment polling budget exhausted; check saved operation.');
        }
        $this->release(10);
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            CriticalOperationLog::failure('cloud_operation', 'continuation', ['operation_id' => $this->operationId], $exception);
        }
    }
}
