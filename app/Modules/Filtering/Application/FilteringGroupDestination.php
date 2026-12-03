<?php

declare(strict_types=1);

namespace App\Modules\Filtering\Application;

final class FilteringGroupDestination
{
    public const EVENTS = ['FilteringOpened', 'FilteringEscalated', 'FilteringRecovered'];

    public const RETRYABLE_FAILURES = [
        'not_authorized', 'missing_credentials', 'source_unavailable',
        'filtering_group_not_configured', 'filtering_group_rejected', 'filtering_rate_limited',
    ];

    /** An event key is bound to the current group, not to the sponsor. */
    public static function incidentId(object $delivery): ?int
    {
        $kind = match ($delivery->event_type) {
            'FilteringOpened' => 'open',
            'FilteringEscalated' => 'escalate',
            'FilteringRecovered' => 'recover',
            default => null,
        };
        $chat = self::chatId();
        if ($kind === null || $chat === null || $delivery->bot_key !== 'admin'
            || preg_match('/\\Aflt:([1-9][0-9]*):'.$kind.':group:'.preg_quote((string) $chat, '/').'\\z/D', (string) $delivery->event_key, $matches) !== 1) {
            return null;
        }
        $id = filter_var($matches[1], FILTER_VALIDATE_INT);

        return is_int($id) && $id > 0 ? $id : null;
    }

    /** A private Telegram group/supergroup must use a negative chat ID. */
    public static function chatId(): ?int
    {
        $configured = config('filtering.notification_group_chat_id');
        if (! is_string($configured) && ! is_int($configured)) {
            return null;
        }

        $value = (string) $configured;
        if (preg_match('/\A-[1-9][0-9]{1,18}\z/D', $value) !== 1) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($id) && $id < 0 ? $id : null;
    }

    public static function eventKey(int $incidentId, string $kind, int $chatId): string
    {
        return "flt:{$incidentId}:{$kind}:group:{$chatId}";
    }
}
