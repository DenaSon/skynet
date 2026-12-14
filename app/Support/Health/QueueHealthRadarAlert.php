<?php

declare(strict_types=1);

namespace App\Support\Health;

use App\Interfaces\Telegram\Notifications\NotificationUnavailable;
use App\Interfaces\Telegram\Notifications\TelegramNotificationSender;
use App\Modules\Filtering\Application\FilteringGroupDestination;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Spatie\Health\Checks\Checks\QueueCheck;
use Spatie\Health\Enums\Status;
use Spatie\Health\Facades\Health;
use Throwable;

/** Scheduler-only alert: the queue must not be required to report its own outage. */
final readonly class QueueHealthRadarAlert
{
    public function __construct(private TelegramNotificationSender $sender) {}

    public function check(): void
    {
        if (config('denagate_health.enabled') !== true
            || config('telegram_notifications.enabled') !== true
            || config('telegram_notifications.operational_alerts_enabled') !== true) {
            return;
        }

        $chat = FilteringGroupDestination::chatId();
        if ($chat === null) {
            return;
        }

        try {
            $key = 'ops-alert:queue-health:'.$chat;
            // Same shared cache as the existing health heartbeat. One group-scoped
            // lock across scheduler replicas; the sender has bounded HTTP timeouts.
            Cache::lock($key.':lock', 60)->get(function () use ($key, $chat): void {
                $check = Health::registeredChecks()->first(static fn ($check): bool => $check instanceof QueueCheck);
                if (! $check instanceof QueueCheck) {
                    return;
                }

                $status = $check->run()->status;
                $state = Cache::get($key);
                $phase = is_array($state) ? ($state['phase'] ?? null) : null;
                $retryAt = is_array($state) ? ($state['retry_at'] ?? null) : null;
                $retryDue = is_int($retryAt) && $retryAt <= now()->timestamp;

                if ($status === Status::failed()) {
                    if ($phase === 'open' && ! $retryDue) {
                        return;
                    }

                    // Missing heartbeat on a cold start is not immediately an outage.
                    // A stale existing heartbeat already crossed Spatie's threshold.
                    if ($phase !== 'open' && $this->missingHeartbeat($check, $key)) {
                        return;
                    }

                    $this->send($key, $chat, 'open');
                } elseif ($status === Status::ok()) {
                    Cache::forget($key.':missing');

                    if ($phase === 'open' && $retryAt === null) {
                        $this->send($key, $chat, 'recovery');
                    } elseif ($phase === 'open') {
                        // Explicitly rejected alert never reached the group.
                        Cache::forget($key);
                    } elseif ($phase === 'recovery' && $retryDue) {
                        $this->send($key, $chat, 'recovery');
                    }
                }
                // Unknown or warning is never proof of recovery.
            });
        } catch (Throwable) {
            $this->warn('monitor_unavailable');
        }
    }

    private function missingHeartbeat(QueueCheck $check, string $key): bool
    {
        $store = Cache::store($check->getCacheStoreName());
        foreach ($check->getQueues() as $queue) {
            if ($store->get($check->getHeartbeatCacheKey((string) $queue))) {
                Cache::forget($key.':missing');

                return false;
            }
        }

        $first = Cache::get($key.':missing');
        if (! is_int($first)) {
            Cache::put($key.':missing', now()->timestamp, 3600);

            return true;
        }

        return now()->timestamp - $first < 300;
    }

    private function send(string $key, int $chat, string $phase): void
    {
        // Persist the attempt before transport: an uncertain reply must not cause
        // a second automatic send. A fresh incident may alert again after recovery.
        if (! Cache::forever($key, ['phase' => $phase, 'retry_at' => null])) {
            $this->warn('state_unavailable');

            return;
        }

        $opening = $phase === 'open';
        $title = $opening ? '🚨 اخطار مهم | دنابان' : '🟢 رفع اختلال | دنابان';
        $body = $opening
            ? 'پردازش صف سیستم متوقف شده یا با تأخیر غیرعادی مواجه است. فعال‌سازی خریدها و ارسال اعلان‌ها ممکن است به تأخیر بیفتند. بررسی فوری لازم است.'
            : 'پردازش وظیفه پایش صف دوباره تأیید شد. وضعیت سفارش‌ها و اعلان‌ها را در دنابان بررسی کنید.';

        try {
            $this->sender->operationalAlert(
                $chat,
                '<h2>'.$title.'</h2><p>'.$body.'</p><footer>دناگیت رادار</footer>',
                '<b>'.$title."</b>\n\n".$body,
            );
        } catch (NotificationUnavailable) {
            // The existing sender uses this type for missing credentials, changed
            // group or a definitive Telegram 403. No ambiguous send is replayed.
            $this->retryLater($key, $phase);
        } catch (RuntimeException $error) {
            if ($error->getCode() === 429) {
                $this->retryLater($key, $phase);
            } else {
                $this->warn('delivery_unconfirmed');
            }
        } catch (Throwable) {
            $this->warn('delivery_unconfirmed');
        }
    }

    private function retryLater(string $key, string $phase): void
    {
        if (! Cache::forever($key, ['phase' => $phase, 'retry_at' => now()->addMinutes(10)->timestamp])) {
            $this->warn('state_unavailable');

            return;
        }

        $this->warn('delivery_rejected');
    }

    private function warn(string $reason): void
    {
        try {
            Log::warning('Queue health Radar alert unavailable.', ['reason_code' => $reason]);
        } catch (Throwable) {
            // No recursive operational notification or scheduler failure.
        }
    }
}
