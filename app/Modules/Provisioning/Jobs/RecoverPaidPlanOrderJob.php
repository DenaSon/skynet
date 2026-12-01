<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Provisioning\Application\RecoverPaidPlanOrder;
use App\Support\CriticalOperationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** Single explicitly authorized recovery, isolated from regular sales workers. */
final class RecoverPaidPlanOrderJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 55;

    public int $uniqueFor = 180;

    public function __construct(public int $orderId, public int $actorId)
    {
        $this->onConnection(ProviderQueueConnection::name());
    }

    public function uniqueId(): string
    {
        // Share the order lock with regular provisioning/reconciliation workers.
        return 'parsa:fulfillment:'.$this->orderId;
    }

    public function handle(RecoverPaidPlanOrder $recovery): void
    {
        try {
            $recovery->handle($this->actorId, $this->orderId);
        } catch (Throwable $exception) {
            if (! CriticalOperationLog::expected($exception)) {
                CriticalOperationLog::failure('recovery', 'reconcile', ['order_id' => $this->orderId], $exception);
            }
        }
    }
}
