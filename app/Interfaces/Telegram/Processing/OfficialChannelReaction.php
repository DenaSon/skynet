<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Processing;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class OfficialChannelReaction
{
    /** Best effort for a validated target in the authenticated, claimed Sales webhook. */
    public function send(int $channelId, int $messageId): void
    {
        $emoji = config('telegram.sales.channel_reaction');
        $token = config('telegram.sales.token');

        if (! is_string($emoji) || trim($emoji) === ''
            || config('telegram.sales.enabled', false) !== true
            || ! is_string($token) || $token === '' || $token === config('nutgram.token')) {
            return;
        }

        try {
            // Telegram sets a reaction rather than incrementing a counter, so
            // a repeated set does not accumulate reactions from the same bot.
            $response = Http::connectTimeout(2)->timeout(4)->withOptions(['allow_redirects' => false])
                ->asJson()->post('https://api.telegram.org/bot'.$token.'/setMessageReaction', [
                    'chat_id' => $channelId,
                    'message_id' => $messageId,
                    'reaction' => [['type' => 'emoji', 'emoji' => trim($emoji)]],
                ]);

            if (! $response->successful() || $response->json('ok') !== true || $response->json('result') !== true) {
                Log::warning('Official channel reaction rejected.', ['http_status' => $response->status()]);
            }
        } catch (Throwable $exception) {
            // The durable post was already saved. Never fail or replay its update
            // for an optional reaction; don't log URLs, tokens or response text.
            Log::warning('Official channel reaction unavailable.', ['exception_type' => $exception::class]);
        }
    }
}
