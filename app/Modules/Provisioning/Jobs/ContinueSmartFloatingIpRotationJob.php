<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Provisioning\Application\ManageSmartFloatingIpRotation;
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

final class ContinueSmartFloatingIpRotationJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 50;

    public int $timeout = 55;

    public int $uniqueFor = 900;

    public function __construct(public int $actorId, public int $operationId)
    {
        $this->onConnection(ProviderQueueConnection::name());
    }

    public function uniqueId(): string
    {
        return 'arianet:fip:rotation:'.$this->operationId;
    }

    public function handle(ManageSmartFloatingIpRotation $rotation): void
    {
        $delay = 10;
        try {
            if ($rotation->advance($this->actorId, $this->operationId, $delay)) {
                return;
            }
        } catch (LockTimeoutException) {
            // Another worker or an operator holds the existing short lease.
            // Revisit the durable checkpoint without failing or duplicating it.
            $delay = 10;
        }
        if ($this->attempts() >= $this->tries) {
            throw new RuntimeException('Smart rotation polling budget exhausted; inspect saved operation.');
        }
        $this->release($delay ?? 10);
    }

    public function failed(?Throwable $exception): void
    {
        try {
            app(ManageSmartFloatingIpRotation::class)->workerFailed($this->actorId, $this->operationId, $exception);
        } finally {
            if ($exception !== null) {
                CriticalOperationLog::failure('cloud_operation', 'continuation', ['operation_id' => $this->operationId], $exception);
            }
        }
    }
}
