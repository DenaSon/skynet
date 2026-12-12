<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Keep the shared worker queue bounded even after downtime. The minute dispatcher recovers interrupted batches. */
final class QueueCrmCampaignBatch implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $campaignId, public readonly int $afterId = 0) {}

    public function handle(): void
    {
        if (! config('telegram_notifications.enabled') || config('queue.default') === 'sync') {
            return;
        }

        $rows = DB::table('telegram_notification_deliveries')
            ->where('event_type', CrmCampaign::EVENT)->where('event_key', 'like', "campaign:{$this->campaignId}:%")
            ->where('id', '>', $this->afterId)->where('state', 'pending')->orderBy('id')
            ->limit(CrmCampaign::RATE + 1)->get(['id', 'available_at']);
        $cursor = $this->afterId;
        foreach ($rows->take(CrmCampaign::RATE) as $row) {
            $cursor = (int) $row->id;
            DispatchTelegramNotification::dispatch($cursor)->delay(Carbon::parse($row->available_at));
        }
        if ($rows->count() > CrmCampaign::RATE) {
            self::dispatch($this->campaignId, $cursor)->delay(now()->addSecond());
        }
    }
}
