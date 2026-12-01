<?php

namespace App\Modules\Billing\Application;

use App\Modules\Identity\Application\AssertBillingAccess;
use App\Modules\Identity\Infrastructure\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

final class WalletAccess
{
    public function walletId(int $userId): int
    {
        app(AssertBillingAccess::class)->reseller($userId);

        return $this->createWallet($userId);
    }

    /** Customer-facing wallet read only: no reseller top-up or debit permission. */
    public function customerWalletId(int $userId): int
    {
        $this->assertCustomer($userId);

        return $this->createWallet($userId);
    }

    /** Read path: initialize a missing wallet, but never insert for an existing one. */
    public function customerWalletIdForRead(int $userId): int
    {
        $this->assertCustomer($userId);

        $existing = DB::table('billing_wallets')->where('user_id', $userId)->value('id');

        return $existing === null ? $this->createWallet($userId) : (int) $existing;
    }

    private function assertCustomer(int $userId): void
    {
        $user = User::query()->find($userId);
        if ($user === null || ! $user->is_active || ! $user->hasAnyRole(['member', 'reseller'])) {
            throw new AuthorizationException;
        }
    }

    private function createWallet(int $userId): int
    {
        // Unique user_id makes concurrent, first-time wallet creation safe.
        DB::table('billing_wallets')->insertOrIgnore([
            'user_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) DB::table('billing_wallets')->where('user_id', $userId)->value('id');
    }
}
