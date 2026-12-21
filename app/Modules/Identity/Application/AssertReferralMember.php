<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Caller locks both participants in ascending ID order inside its transaction. */
final class AssertReferralMember
{
    /** Read-only prefilter; award decisions still require the locking assertion below. */
    public function eligibleIds(): Builder
    {
        return User::query()->where('is_active', true)->whereHas('telegramAccount')
            ->whereHas('roles', static fn ($query) => $query->where('name', 'member'))
            ->whereDoesntHave('roles', static fn ($query) => $query->where('name', '!=', 'member'))
            ->whereDoesntHave('permissions')->select('users.id')->toBase();
    }

    public function handle(int $userId): void
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Referral membership requires a transaction.');
        }
        $user = User::query()->lockForUpdate()->find($userId);
        if ($user === null || ! $user->is_active || $user->roles()->sharedLock()->pluck('name')->all() !== ['member']
            || $user->permissions()->sharedLock()->first() !== null || ! $user->telegramAccount()->exists()) {
            throw new AuthorizationException;
        }
    }
}
