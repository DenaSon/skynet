<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Provisioning\Application\ManageFulfilledSubscriptionStatus;
use App\Support\CriticalOperationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** One explicit request; no retry on ambiguous remote status updates. */
final class ChangeFulfilledSubscriptionStatusJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 55;

    public int $uniqueFor = 180;

    // A property default preserves older serialized queue payloads without
    // this field; promoted constructor defaults do not cover unserialization.
    public ?string $reasonCode = null;

    public function __construct(
        public int $orderId,
        public int $actorId,
        public string $mode,
        public string $operationKey = '',
        ?string $reasonCode = null,
    ) {
        $this->reasonCode = $reasonCode;
        $this->onConnection(ProviderQueueConnection::name());
    }

    public function uniqueId(): string
    {
        return 'parsa:subscription-status:'.$this->orderId;
    }

    public function handle(ManageFulfilledSubscriptionStatus $statuses): void
    {
        try {
            if ($this->mode === 'reconcile') {
                $statuses->reconcile($this->actorId, $this->orderId);
            } else {
                $statuses->change($this->actorId, $this->orderId, $this->mode, $this->operationKey, $this->reasonCode ?? null);
            }
        } catch (Throwable $exception) {
            if (! CriticalOperationLog::expected($exception)) {
                $stage = in_array($this->mode, ['enable', 'disable'], true) ? $this->mode : 'reconcile';
                CriticalOperationLog::failure('subscription_status', $stage, [
                    'order_id' => $this->orderId,
                ], $exception);
            }
        }
    }
}
