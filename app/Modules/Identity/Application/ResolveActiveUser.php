<?php

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

final class ResolveActiveUser
{
    public function handle(int $userId, bool $lock = false): int
    {
        $query = User::query();

        if ($lock) {
            $query->lockForUpdate();
        }

        $user = $query->find($userId);

        if ($user === null || ! $user->is_active) {
            throw new AuthorizationException;
        }

        return (int) $user->getKey();
    }

    /** Resolve a linked active identity without loading roles or Admin grants. */
    public function forTelegram(int $telegramUserId): int
    {
        if ($telegramUserId < 1) {
            throw new AuthorizationException;
        }

        $id = User::query()->where('is_active', true)
            ->whereHas('telegramAccount', static fn ($query) => $query->where('telegram_user_id', $telegramUserId))
            ->value('id');

        if ($id === null) {
            throw new AuthorizationException;
        }

        return (int) $id;
    }
}
