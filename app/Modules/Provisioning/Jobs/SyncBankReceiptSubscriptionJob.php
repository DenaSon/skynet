<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Provisioning\Application\SyncBankReceiptSubscription;
use App\Support\CriticalOperationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class SyncBankReceiptSubscriptionJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 55;

    public int $uniqueFor = 180;

    public function __construct(
        public int $actorId,
        public int $receiptId,
        public int $revision,
        public int $orderId,
    ) {
        $this->onConnection(ProviderQueueConnection::name());
    }

    public function uniqueId(): string
    {
        return 'bank-receipt-status:'.$this->receiptId.':'.$this->revision;
    }

    public function handle(SyncBankReceiptSubscription $sync): void
    {
        try {
            $sync->handle($this->actorId, $this->receiptId, $this->revision);
        } catch (Throwable $exception) {
            CriticalOperationLog::failure('subscription_status', 'reconcile', [
                'order_id' => $this->orderId,
            ], $exception);
        }
    }
}
