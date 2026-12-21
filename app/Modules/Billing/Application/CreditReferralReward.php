<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Internal primitive: referral award actions supply their verified locked inputs. */
final class CreditReferralReward
{
    public const YALDA_AMOUNT_RIALS = 1_000_000;

    public static function yaldaKey(int $userId): string
    {
        return 'referral:yalda-2026:referrer:'.$userId;
    }

    public function handle(int $userId, int $invitedId, int $amountRials): int
    {
        if (DB::transactionLevel() < 1 || config('referral.rewards_enabled') !== true) {
            throw new AuthorizationException;
        }
        if ($userId < 1 || $invitedId < 1 || $userId === $invitedId
            || $amountRials < 1 || $amountRials > 1_000_000_000_000) {
            throw ValidationException::withMessages(['referral' => 'Invalid referral credit.']);
        }

        return $this->post($userId, $amountRials, 'referral:invitee:'.$invitedId);
    }

    /** Internal: the Yalda action has verified and locked the qualifying members. */
    public function yalda(int $userId): bool
    {
        if (DB::transactionLevel() < 1 || $userId < 1) {
            throw new AuthorizationException;
        }
        $key = self::yaldaKey($userId);
        if (DB::table('billing_journals')->where('idempotency_key', $key)->lockForUpdate()->first() !== null) {
            return false;
        }
        $this->post($userId, self::YALDA_AMOUNT_RIALS, $key);

        return true;
    }

    private function post(int $userId, int $amountRials, string $key): int
    {
        $walletId = app(WalletAccess::class)->customerWalletId($userId);
        DB::table('billing_wallets')->where('id', $walletId)->lockForUpdate()->first();
        // Unique journal key is the final defense; unexpected partial history fails closed.
        $journalId = (int) DB::table('billing_journals')->insertGetId([
            'wallet_id' => $walletId, 'kind' => 'referral_reward',
            'idempotency_key' => $key, 'created_at' => now(),
        ]);
        DB::table('billing_postings')->insert([
            ['journal_id' => $journalId, 'wallet_id' => null, 'account_code' => 'referral_expense',
                'side' => 'debit', 'amount_rials' => $amountRials],
            ['journal_id' => $journalId, 'wallet_id' => $walletId, 'account_code' => 'wallet_liability',
                'side' => 'credit', 'amount_rials' => $amountRials],
        ]);

        return $journalId;
    }
}
