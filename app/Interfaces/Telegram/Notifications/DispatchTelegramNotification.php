<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

use App\Modules\Filtering\Application\FilteringGroupDestination;
use App\Modules\Filtering\Application\FilteringIncidentNotice;
use App\Modules\Sales\Application\AdminSubscriptionLinkResend;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DispatchTelegramNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(TelegramNotificationSender $sender): void
    {
        if (config('telegram_notifications.enabled', false) !== true) {
            return;
        }

        $claimed = DB::table('telegram_notification_deliveries')
            ->where('id', $this->deliveryId)
            ->where(function ($query): void {
                $query->where('state', 'pending')
                    ->orWhere(function ($expired): void {
                        $expired->where('state', 'processing')->where('leased_until', '<', now());
                    });
            })
            ->where('available_at', '<=', now())
            ->update([
                'state' => 'processing',
                'leased_until' => now()->addMinutes(2),
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return;
        }

        $row = DB::table('telegram_notification_deliveries')->where('id', $this->deliveryId)->first();

        if ($row === null) {
            return;
        }

        $filtering = in_array($row->event_type, FilteringGroupDestination::EVENTS, true);
        if ($filtering && FilteringIncidentNotice::waitsForPredecessor($row)) {
            // Dependency waiting is not a delivery attempt. The existing
            // minute dispatcher retries after the predecessor has finished.
            DB::table('telegram_notification_deliveries')
                ->where('id', $this->deliveryId)->where('state', 'processing')->update([
                    'state' => 'pending', 'leased_until' => null,
                    'attempts' => DB::raw('attempts - 1'),
                    'available_at' => now()->addSeconds(10), 'updated_at' => now(),
                ]);

            return;
        }

        // Filtering group messages also fence ambiguous transport/crashes.
        // Only explicit Telegram rejection permits a subsequent attempt.
        // Keep the historical reseller event fenced during rolling deployments.
        $campaign = $row->event_type === CrmCampaign::EVENT;
        $state = $campaign || $filtering || in_array($row->event_type, ['ResellerAnnouncement', AdminSubscriptionLinkResend::EVENT, CrmPrivateCampaignPilot::EVENT], true)
            ? 'sending' : 'processing';
        if ($state === 'sending' && DB::table('telegram_notification_deliveries')
            ->where('id', $this->deliveryId)->where('state', 'processing')
            ->update(['state' => 'sending', 'leased_until' => $filtering || $campaign ? now()->addMinutes(2) : null, 'updated_at' => now()]) !== 1) {
            return;
        }

        try {
            $incidentId = $filtering ? FilteringGroupDestination::incidentId($row) : null;
            $incident = $incidentId === null ? null : DB::table('filtering_incidents')->where('id', $incidentId)->first();
            $notifiedState = $incident === null ? null : FilteringIncidentNotice::eventState($incident, $row);
            $deliveryMode = $sender->send($row);
            $updates = [
                'state' => 'sent',
                'sent_at' => now(),
                'leased_until' => null,
                'last_failure' => null,
                'updated_at' => now(),
            ];
            if ($deliveryMode !== null) {
                $updates['subscription_delivery_mode'] = $deliveryMode;
            }

            if ($filtering) {
                DB::transaction(function () use ($row, $incidentId, $notifiedState, $updates, $state): void {
                    // Same lock order as FilteringIncidentAlerts: incident
                    // before outbox. Only a confirmed send updates the marker.
                    $incident = $incidentId === null ? null : DB::table('filtering_incidents')
                        ->where('id', $incidentId)->lockForUpdate()->first();
                    $sent = DB::table('telegram_notification_deliveries')
                        ->where('id', $this->deliveryId)->where('state', $state)->update($updates);
                    if ($sent === 1 && $incident !== null && $notifiedState !== null
                        && FilteringGroupDestination::incidentId($row) === $incidentId) {
                        DB::table('filtering_incidents')->where('id', $incidentId)->update([
                            'last_notified_state' => $notifiedState,
                            'last_notified_at' => $updates['sent_at'],
                        ]);
                    }
                }, 3);
            } else {
                DB::table('telegram_notification_deliveries')
                    ->where('id', $this->deliveryId)->where('state', $state)->update($updates);
            }
        } catch (CampaignDelay $delay) {
            $terminal = $delay->rejected && (int) $row->attempts >= (int) config('telegram_notifications.max_attempts', 5);
            $at = now()->addSeconds($delay->seconds);
            DB::transaction(function () use ($row, $delay, $at, $terminal): void {
                $id = (int) (explode(':', $row->event_key)[1] ?? 0);
                $stopped = DB::table('crm_campaigns')->where('id', $id)->lockForUpdate()->value('stopped_at') !== null;
                $updated = DB::table('telegram_notification_deliveries')
                    ->where('id', $this->deliveryId)->where('state', 'sending')->update([
                        'state' => $stopped ? 'cancelled' : ($terminal ? 'dead' : 'pending'),
                        'available_at' => $at, 'leased_until' => null, 'updated_at' => now(),
                        'attempts' => $delay->rejected ? $row->attempts : DB::raw('attempts - 1'),
                        'last_failure' => $delay->rejected ? 'telegram_429' : $row->last_failure,
                    ]);
                if ($updated && ! $terminal && ! $stopped) {
                    self::dispatch($this->deliveryId)->delay($at)->afterCommit();
                }
            });
        } catch (FilteringNotificationRateLimited $e) {
            $terminal = (int) $row->attempts >= (int) config('telegram_notifications.max_attempts', 5);
            DB::table('telegram_notification_deliveries')
                ->where('id', $this->deliveryId)->where('state', $state)->update([
                    'state' => $terminal ? 'dead' : 'pending',
                    'available_at' => now()->addSeconds(max(5, $e->retryAfter)),
                    'leased_until' => null, 'last_failure' => 'filtering_rate_limited',
                    'updated_at' => now(),
                ]);
            Log::warning('Filtering notification rate limited', [
                'delivery_id' => $this->deliveryId, 'attempts' => (int) $row->attempts,
                'retry_after' => $e->retryAfter, 'terminal' => $terminal,
            ]);
        } catch (NotificationUnavailable $e) {
            DB::table('telegram_notification_deliveries')
                ->where('id', $this->deliveryId)->where('state', $state)->update([
                    'state' => 'unavailable', 'leased_until' => null,
                    'last_failure' => $e->category,
                    'updated_at' => now(),
                ]);
            $this->logFilteringUnavailable($row, $e);
        } catch (Throwable $error) {
            if ($filtering) {
                DB::table('telegram_notification_deliveries')
                    ->where('id', $this->deliveryId)->where('state', $state)->update([
                        'state' => 'unavailable', 'leased_until' => null,
                        'last_failure' => 'filtering_delivery_uncertain', 'updated_at' => now(),
                    ]);
                Log::warning('Filtering notification delivery uncertain', [
                    'delivery_id' => $this->deliveryId, 'event_type' => $row->event_type,
                    'exception_type' => class_basename($error),
                ]);

                return;
            }

            if ($row->event_type === CrmPrivateCampaignPilot::EVENT) {
                Log::warning('CRM private preview delivery uncertain', [
                    'delivery_id' => $this->deliveryId,
                    'exception_type' => class_basename($error),
                    'code' => (int) $error->getCode(),
                ]);
            }

            $attempts = (int) $row->attempts;
            $terminal = $state === 'sending'
                || $attempts >= (int) config('telegram_notifications.max_attempts', 5);

            DB::table('telegram_notification_deliveries')
                ->where('id', $this->deliveryId)->where('state', $state)->update([
                    'state' => $terminal ? 'dead' : 'pending',
                    'available_at' => now()->addSeconds(min(300, 5 * (4 ** min($attempts - 1, 3)))),
                    'leased_until' => null,
                    'last_failure' => $row->event_type === CrmPrivateCampaignPilot::EVENT && $error instanceof ConnectionException
                    ? 'connection_uncertain'
                    : ($state === 'sending' ? 'delivery_uncertain' : 'transport'),
                    'updated_at' => now(),
                ]);
        }
    }

    private function logFilteringUnavailable(object $row, NotificationUnavailable $error): void
    {
        if (! in_array($row->event_type, FilteringGroupDestination::EVENTS, true)) {
            return;
        }

        Log::log($error->category === 'obsolete_filtering_notice' ? 'info' : 'warning', 'Filtering notification unavailable', [
            'delivery_id' => $this->deliveryId, 'event_type' => $row->event_type, 'reason' => $error->category,
        ]);
    }
}
