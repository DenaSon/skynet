<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Processing;

use App\Modules\Sales\Application\OfficialChannelPosts;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class OfficialChannelButton
{
    /** Best effort, only after first durable receipt of a new official channel post. */
    public function send(int $channelId, int $messageId, int $updateId, mixed $post): void
    {
        $token = config('telegram.sales.token');
        $username = config('telegram.sales.bot_username');
        if (config('telegram.sales.channel_button_enabled', true) !== true
            || config('telegram.sales.enabled', false) !== true
            || ! is_string($token) || $token === '' || $token === config('nutgram.token')
            || ! is_string($username) || preg_match('/\A[A-Za-z][A-Za-z0-9_]{4,31}\z/D', $username) !== 1
            || ! is_array($post) || array_key_exists('reply_markup', $post)
            || array_key_exists('edit_date', $post) || array_key_exists('media_group_id', $post)) {
            return;
        }

        // Never decorate a delayed/replayed post whose current keyboard could
        // have changed. Telegram has no conditional edit-of-empty-markup method.
        $date = $post['date'] ?? null;
        $now = now()->timestamp;
        if (! is_int($date) || $date < $now - 120 || $date > $now + 5) {
            return;
        }

        try {
            if (! app(OfficialChannelPosts::class)->isCurrentObservation($channelId, $messageId, $updateId, $post['chat'] ?? null)) {
                return;
            }
            $response = Http::connectTimeout(2)->timeout(4)->withOptions(['allow_redirects' => false])
                ->asJson()->post('https://api.telegram.org/bot'.$token.'/editMessageReplyMarkup', [
                    'chat_id' => $channelId,
                    'message_id' => $messageId,
                    'reply_markup' => ['inline_keyboard' => [[[
                        'text' => '🚀 ورود به دناگیت',
                        'url' => 'https://t.me/'.$username,
                    ]]]],
                ]);

            if (! $response->successful() || $response->json('ok') !== true
                || $response->json('result.message_id') !== $messageId) {
                Log::warning('Official channel button rejected.', ['http_status' => $response->status()]);
            }
        } catch (Throwable $exception) {
            // No retries or alternate edit: the outcome may already have been
            // accepted, and manual buttons could have appeared in the meantime.
            Log::warning('Official channel button unavailable.', ['exception_type' => $exception::class]);
        }
    }
}
