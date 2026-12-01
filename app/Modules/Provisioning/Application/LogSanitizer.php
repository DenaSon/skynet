<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

/** Never export raw context, payloads, SQL or stack arguments to Telegram. */
final class LogSanitizer
{
    public static function message(string $message): string
    {
        $message = mb_scrub($message, 'UTF-8');
        // Drop structured context rather than attempting to enumerate its keys.
        $message = preg_split('/[{\[]/', $message, 2)[0] ?? '';
        if (preg_match('/\b(?:password|passwd|secret|token|authorization|cookie|credential|api[_ -]?key|private[_ -]?key|subscription[_ -]?(?:url|link)|connection[_ -]?string|bearer|basic|sqlstate|bindings|payload|request[_ -]?body|response[_ -]?body)\b/i', $message) !== 0) {
            return '[sensitive message omitted]';
        }

        $message = preg_replace('~[a-z][a-z0-9+.-]*://[^\s<>"\x27]+~i', '[url omitted]', $message) ?? '';
        $message = preg_replace('/\b(?:\d{5,}:[A-Za-z0-9_-]{20,}|[A-Za-z0-9_-]{24,}|[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,})\b/', '[value omitted]', $message) ?? '';
        $message = preg_replace('/[[:cntrl:]]/u', ' ', $message) ?? '';

        return mb_substr(trim($message), 0, 900);
    }

    /** Keep only ordinary PHP stack frame names, never arguments or raw continuation lines. */
    public static function frames(string $record): string
    {
        preg_match_all('/^#\d+ (?:[A-Za-z0-9_\/.\\\\-]+(?:\(\d+\))?: )?([A-Za-z0-9_\\\\:>\-]+)\(/m', $record, $matches);

        return implode("\n", array_slice($matches[1], 0, 12));
    }
}
