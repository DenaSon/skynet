<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Jobs;

use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Provisioning\Application\ManageResellerSubscriptionRevoke;
use App\Support\CriticalOperationLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/** One queued provider-write attempt, never an automatic retry. */
final class RevokeResellerSubscriptionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 55;

    // Default keeps previously queued Sales jobs compatible.
    public bool $fromLive = false;

    public function __construct(
        public int $actorId,
        public ?int $telegramId,
        public int $orderId,
        public string $operationKey,
        public string $version,
        public int $deadline,
        bool $fromLive = false,
    ) {
        $this->fromLive = $fromLive;
        $this->onConnection(ProviderQueueConnection::name());
    }

    public function handle(ManageResellerSubscriptionRevoke $revoke): void
    {
        if (now()->timestamp >= $this->deadline) {
            return;
        }
        try {
            if ($this->fromLive) {
                $revoke->changeForLive($this->actorId, $this->orderId, $this->operationKey, $this->version);
            } elseif ($this->telegramId !== null) {
                $revoke->change(SubscriptionViewer::telegram($this->telegramId), $this->orderId, $this->operationKey, $this->version);
            }
        } catch (Throwable $exception) {
            // The action journals uncertain provider results and logs the safe
            // category. Never double-log it or serialize any upstream exception.
            if (! CriticalOperationLog::expected($exception)
                && $exception->getMessage() !== 'Remnawave revoke outcome is uncertain; reconciliation required.') {
                CriticalOperationLog::failure('subscription_revoke', 'preflight', [
                    'user_id' => $this->actorId, 'order_id' => $this->orderId,
                ], new \RuntimeException('Subscription revocation request could not be completed.'));
            }
        }
    }
}
