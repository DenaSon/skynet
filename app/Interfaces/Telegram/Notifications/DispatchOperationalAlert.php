<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

use App\Interfaces\Telegram\Support\TelegramUi;
use App\Modules\Filtering\Application\FilteringGroupDestination;
use App\Modules\Provisioning\Application\LogSanitizer;
use App\Modules\Provisioning\Jobs\ProviderQueueConnection;
use App\Support\CriticalOperationLog;
use App\Support\PersianCalendar;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Best-effort, isolated operational diagnostics on the existing worker. */
final class DispatchOperationalAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    /** @param array<string,mixed> $context */
    public function __construct(
        public readonly int $chat,
        public readonly string $event,
        public readonly array $context,
        public readonly string $occurredAt,
    ) {}

    /** @param array<string,mixed> $context */
    public static function enqueue(string $event, array $context): void
    {
        try {
            $chat = FilteringGroupDestination::chatId();
            if (! self::enabled() || $chat === null || ! isset(CriticalOperationLog::EVENTS[$event])
                || LogSanitizer::errorId($context['error_id'] ?? null) === null) {
                return;
            }

            // Fixed allowlisted context, excluding the occurrence ID, defines a repeat.
            $fingerprint = $context;
            unset($fingerprint['error_id'], $fingerprint['diagnostic'], $fingerprint['exception_type'], $fingerprint['exception_location'], $fingerprint['transport_error'], $fingerprint['curl_errno']);
            ksort($fingerprint);
            $key = 'ops-alert:'.hash('sha256', json_encode([$chat, $event, $fingerprint], JSON_THROW_ON_ERROR));
            if (! Cache::add($key, true, 900)) {
                return;
            }

            Bus::dispatch((new self($chat, $event, $context, now('UTC')->toDateTimeString()))
                ->onConnection(ProviderQueueConnection::name()));
        } catch (Throwable) {
            // The original failure and its log remain authoritative.
            self::warn($context, 'enqueue_failed');
        }
    }

    public function handle(TelegramNotificationSender $sender): void
    {
        try {
            $id = LogSanitizer::errorId($this->context['error_id'] ?? null);
            if (! self::enabled() || $this->chat !== FilteringGroupDestination::chatId()
                || $id === null || ! isset(CriticalOperationLog::EVENTS[$this->event])) {
                return;
            }

            // A manually replayed or redelivered job must not resend a message.
            if (! Cache::add('ops-alert:send:'.$id, true, 86400)) {
                return;
            }

            $rows = ['نوع عملیات' => CriticalOperationLog::EVENTS[$this->event]] + LogSanitizer::operationRows($this->context, includeDiagnostics: false);
            $rows['زمان رخداد'] = PersianCalendar::utcDateTime($this->occurredAt).' (تهران)';
            $title = $this->event === 'floating_ip_duplicate' ? '🟠 هشدار عملیاتی' : '🔴 خطای عملیاتی';
            $rich = '<h2>'.$title.'</h2><table bordered striped compact>';
            $plain = '<b>'.$title."</b>\n";
            foreach ($rows as $label => $value) {
                $label = TelegramUi::escape($label);
                $value = TelegramUi::escape($value);
                $rich .= '<tr><td>'.$label.'</td><td><b>'.$value.'</b></td></tr>';
                $plain .= "\n".$label.': <b>'.$value.'</b>';
            }
            $rich .= '</table><footer>دناگیت رادار</footer>';
            $keyboard = [[['text' => 'کپی شناسه خطا', 'copy_text' => ['text' => $id]]]];
            $username = config('telegram.bot_username');
            if (is_string($username) && preg_match('/\A@?[A-Za-z][A-Za-z0-9_]{4,31}\z/D', $username) === 1) {
                $keyboard[] = [['text' => 'مشاهده جزئیات خطا', 'url' => 'https://t.me/'.ltrim($username, '@').'?start=ops_'.$id]];
            }

            $sender->operationalAlert($this->chat, $rich, $plain, json_encode(['inline_keyboard' => $keyboard], JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            self::warn($this->context, 'delivery_unconfirmed');
        }
    }

    private static function enabled(): bool
    {
        return config('telegram_notifications.enabled', false) === true
            && config('telegram_notifications.operational_alerts_enabled', false) === true;
    }

    /** @param array<string,mixed> $context */
    private static function warn(array $context, string $reason): void
    {
        try {
            Log::warning('Operational Radar alert unavailable.', [
                'error_id' => LogSanitizer::errorId($context['error_id'] ?? null),
                'reason_code' => $reason,
            ]);
        } catch (Throwable) {
            // No recursive operational alert or exception from diagnostics.
        }
    }
}
