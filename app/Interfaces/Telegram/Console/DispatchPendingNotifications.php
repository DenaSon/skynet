<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Console;

use App\Interfaces\Telegram\Notifications\CrmCampaign;
use App\Interfaces\Telegram\Notifications\DispatchTelegramNotification;
use App\Modules\Filtering\Application\FilteringGroupDestination;
use App\Modules\Sales\Application\AdminPendingReceiptFollowup;
use App\Modules\Sales\Application\AdminSubscriptionLinkResend;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class DispatchPendingNotifications extends Command
{
    protected $signature = 'telegram:notifications:dispatch {--limit=50} {--retry-id=}';

    protected $description = 'Enqueue due Telegram notifications for bounded recovery';

    public function handle(): int
    {
        if (config('telegram_notifications.enabled', false) !== true) {
            return self::SUCCESS;
        }

        $retry = $this->option('retry-id');

        if ($retry !== null) {
            if (preg_match('/\\A[1-9][0-9]{0,14}\\z/D', $retry) !== 1) {
                $this->error('Invalid delivery ID.');

                return self::FAILURE;
            }

            // An ambiguous one-shot customer message may already have been
            // delivered. Operator retries cannot bypass its at-most-once fence
            // or revive retired reseller announcements.
            $reset = DB::table('telegram_notification_deliveries')
                ->where('id', (int) $retry)
                ->whereNotIn('event_type', [AdminPendingReceiptFollowup::EVENT, AdminSubscriptionLinkResend::EVENT, CrmCampaign::EVENT, 'ResellerAnnouncement'])
                ->whereIn('state', ['dead', 'unavailable'])
                ->where(function ($query): void {
                    $query->whereNotIn('event_type', FilteringGroupDestination::EVENTS)
                        ->orWhereIn('last_failure', FilteringGroupDestination::RETRYABLE_FAILURES);
                })
                ->update([
                    'state' => 'pending', 'attempts' => 0,
                    'available_at' => now(), 'leased_until' => null,
                    'last_failure' => null, 'updated_at' => now(),
                ]);

            if ($reset !== 1) {
                $this->error('Delivery not found or not eligible for manual retry.');

                return self::FAILURE;
            }

            DispatchTelegramNotification::dispatch((int) $retry);
            $this->info('Manual retry enqueued.');

            return self::SUCCESS;
        }

        $limit = max(1, min(100, (int) $this->option('limit')));
        // A filtering worker may have died after Telegram accepted the
        // message. Expire that fence visibly, never requeue it.
        $expired = DB::table('telegram_notification_deliveries')
            ->whereIn('event_type', FilteringGroupDestination::EVENTS)
            ->where('state', 'sending')->where('leased_until', '<', now())
            ->orderBy('id')->limit($limit)->pluck('id');
        foreach ($expired as $id) {
            $changed = DB::table('telegram_notification_deliveries')
                ->where('id', $id)->where('state', 'sending')->where('leased_until', '<', now())
                ->update([
                    'state' => 'unavailable', 'leased_until' => null,
                    'last_failure' => 'filtering_delivery_uncertain', 'updated_at' => now(),
                ]);
            if ($changed === 1) {
                Log::warning('Filtering notification send lease expired', ['delivery_id' => (int) $id]);
            }
        }

        DB::table('telegram_notification_deliveries')->where('event_type', CrmCampaign::EVENT)
            ->where('state', 'sending')->where('leased_until', '<', now())
            ->update(['state' => 'dead', 'leased_until' => null, 'last_failure' => 'delivery_uncertain', 'updated_at' => now()]);

        $ids = DB::table('telegram_notification_deliveries')
            ->where('available_at', '<=', now())
            ->where(function ($query): void {
                $query->where('state', 'pending')->orWhere(function ($expired): void {
                    $expired->where('state', 'processing')->where('leased_until', '<', now());
                });
            })
            ->orderByRaw('case when event_type = ? then 1 else 0 end', [CrmCampaign::EVENT])
            ->orderBy('id')->limit($limit)->pluck('id');

        foreach ($ids as $id) {
            DispatchTelegramNotification::dispatch((int) $id);
        }

        if ($ids->isNotEmpty()) {
            Log::info('Telegram notification dispatcher enqueued due messages.', [
                'count' => $ids->count(),
            ]);
        }

        $this->info('Enqueued '.count($ids).' due notification(s).');

        return self::SUCCESS;
    }
}
