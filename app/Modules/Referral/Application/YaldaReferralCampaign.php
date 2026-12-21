<?php

declare(strict_types=1);

namespace App\Modules\Referral\Application;

use App\Modules\Billing\Application\CreditReferralReward;
use App\Modules\Identity\Application\AssertReferralMember;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/** Immutable signup attribution and existing balanced referral ledger only. */
final class YaldaReferralCampaign
{
    /** @return array{count:int,paid:bool}|null */
    public function progress(int $userId): ?array
    {
        $window = YaldaReferralWindow::configured();
        if ($window === null || ! $window->started() || ! $this->members()->whereKey($userId)->exists()) {
            return null;
        }

        return [
            'count' => $this->invites($window)->where('referrer_user_id', $userId)->count(),
            'paid' => DB::table('billing_journals')->where('idempotency_key', CreditReferralReward::yaldaKey($userId))->exists(),
        ];
    }

    /** @return array<int,int> Referrer ID => eligible registrations, excluding already credited winners. */
    public function candidates(YaldaReferralWindow $window): array
    {
        if (! $window->started()) {
            return [];
        }

        $rows = $this->invites($window)
            ->whereIn('referrer_user_id', $this->members()->select('users.id'))
            ->selectRaw('referrer_user_id, COUNT(*) AS invited_count')
            ->groupBy('referrer_user_id')->havingRaw('COUNT(*) >= ?', [YaldaReferralWindow::REQUIRED_INVITES])
            ->orderBy('referrer_user_id')->get();
        $result = [];
        foreach ($rows as $row) {
            $id = (int) $row->referrer_user_id;
            if (! DB::table('billing_journals')->where('idempotency_key', CreditReferralReward::yaldaKey($id))->exists()) {
                $result[$id] = (int) $row->invited_count;
            }
        }

        return $result;
    }

    public function credit(int $userId): bool
    {
        $window = YaldaReferralWindow::configured();
        if ($window === null || ! $window->started()) {
            return false;
        }

        return DB::transaction(function () use ($window, $userId): bool {
            $ids = $this->invites($window)->where('referrer_user_id', $userId)
                ->orderBy('invited_user_id')->pluck('invited_user_id')->map(static fn ($id): int => (int) $id)->all();
            if (count($ids) < YaldaReferralWindow::REQUIRED_INVITES) {
                return false;
            }
            // Use existing ordinary-member lock order, and recheck all qualifying registrations.
            $participants = array_values(array_unique([...$ids, $userId]));
            sort($participants);
            $members = [];
            foreach ($participants as $id) {
                try {
                    app(AssertReferralMember::class)->handle($id);
                } catch (AuthorizationException) {
                    if ($id === $userId) {
                        return false;
                    }

                    continue;
                }
                $members[] = $id;
            }
            $eligible = 0;
            foreach ($members as $id) {
                if ($id === $userId) {
                    continue;
                }
                // A current locking read, not a stale MySQL transaction snapshot.
                $referral = DB::table('referrals')->where('referrer_user_id', $userId)
                    ->where('invited_user_id', $id)->lockForUpdate()->first();
                if ($referral !== null && $window->contains((string) $referral->created_at)
                    && DB::table('referral_rewards')->where('invited_user_id', $id)->lockForUpdate()->first() === null) {
                    $eligible++;
                }
            }

            return $eligible >= YaldaReferralWindow::REQUIRED_INVITES && app(CreditReferralReward::class)->yalda($userId);
        }, 3);
    }

    private function invites(YaldaReferralWindow $window): QueryBuilder
    {
        return DB::table('referrals')->where('created_at', '>=', $window->start)->where('created_at', '<', $window->end)
            ->where('created_at', '<=', now()->utc()->format('Y-m-d H:i:s'))
            ->whereColumn('referrer_user_id', '!=', 'invited_user_id')
            ->whereIn('invited_user_id', $this->members()->select('users.id'))
            ->whereNotIn('invited_user_id', DB::table('referral_rewards')->select('invited_user_id'));
    }

    /** @return Builder<User> */
    private function members(): Builder
    {
        return User::query()->where('is_active', true)->whereHas('telegramAccount')
            ->whereHas('roles', static fn ($query) => $query->where('name', 'member'))
            ->whereDoesntHave('roles', static fn ($query) => $query->where('name', '!=', 'member'))
            ->whereDoesntHave('permissions');
    }
}
