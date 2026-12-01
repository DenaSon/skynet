<?php

namespace App\Modules\Billing\Application;

use Illuminate\Support\Facades\DB;

final class ViewWallet
{
    /** Current locking read for a decision concurrent with wallet settlement. */
    public function hasAtLeast(int $userId, int $minimumRials, bool $lockForUpdate = false): bool
    {
        if (! $lockForUpdate) {
            return $this->balanceRials($userId) >= $minimumRials;
        }
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('A locked wallet balance check requires a transaction.');
        }

        $walletId = app(WalletAccess::class)->customerWalletId($userId);
        if (DB::table('billing_wallets')->where('id', $walletId)->lockForUpdate()->first() === null) {
            return false;
        }

        // A locking read avoids a stale MySQL REPEATABLE READ snapshot after
        // another transaction has spent wallet credit on an order.
        $postings = DB::table('billing_postings')
            ->where('wallet_id', $walletId)->where('account_code', 'wallet_liability')
            ->orderBy('id')->lockForUpdate()->get(['side', 'amount_rials']);

        $balance = 0;
        foreach ($postings as $posting) {
            $balance += $posting->side === 'credit'
                ? (int) $posting->amount_rials
                : -((int) $posting->amount_rials);
        }

        return $balance >= $minimumRials;
    }

    /** Fresh balance only; do not load top-up history for display or preview. */
    public function balanceRials(int $userId): int
    {
        return $this->balanceForWallet(app(WalletAccess::class)->customerWalletIdForRead($userId));
    }

    public function handle(int $userId): WalletSnapshot
    {
        $walletId = app(WalletAccess::class)->customerWalletIdForRead($userId);
        $balance = $this->balanceForWallet($walletId);

        $topups = DB::table('billing_topups')->where('wallet_id', $walletId)
            ->orderByDesc('id')->limit(10)->get(['id', 'amount_rials', 'status', 'created_at'])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'amount_rials' => (int) $row->amount_rials,
                'status' => (string) $row->status,
                'created_at' => (string) $row->created_at,
            ])->all();

        return new WalletSnapshot($balance, array_values($topups));
    }

    private function balanceForWallet(int $walletId): int
    {
        // Keep the ledger authoritative. Sum both sides in one statement, then
        // subtract as integers in PHP (amount_rials is unsigned in MySQL).
        $totals = DB::table('billing_postings')
            ->where('wallet_id', $walletId)->where('account_code', 'wallet_liability')
            ->selectRaw("COALESCE(SUM(CASE WHEN side = 'credit' THEN amount_rials ELSE 0 END), 0) as credits")
            ->selectRaw("COALESCE(SUM(CASE WHEN side = 'debit' THEN amount_rials ELSE 0 END), 0) as debits")
            ->first();

        return (int) ($totals->credits ?? 0) - (int) ($totals->debits ?? 0);
    }
}
