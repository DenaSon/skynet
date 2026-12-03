<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

use RuntimeException;

/** An explicit Telegram rejection; no message was accepted. */
final class FilteringNotificationRateLimited extends RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct('Filtering notification rate limited.');
    }
}
