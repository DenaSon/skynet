<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

/**
 * Fresh Identity resolution on EVERY subscription action, not merely
 * when a Telegram keyboard/session was first rendered.
 */
final readonly class AuthorizeSubscriptionViewer
{
    public function __construct(private ResolveActiveUser $users) {}

    public function userId(SubscriptionViewer $viewer): int
    {
        if ($viewer->channel === 'telegram' && $viewer->telegramUserId !== null
            && $viewer->telegramUserId > 0) {
            return $this->users->forTelegram($viewer->telegramUserId);
        } elseif ($viewer->channel === 'web' && $viewer->telegramUserId === null) {
            $id = Auth::id();
        } else {
            throw new AuthorizationException;
        }

        if (! is_int($id) || $id < 1) {
            throw new AuthorizationException;
        }

        // This is identity only. Action-specific roles and order ownership
        // are checked independently by their existing authorization boundaries.
        return $this->users->handle($id);
    }
}
