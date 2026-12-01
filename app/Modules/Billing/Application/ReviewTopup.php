<?php

namespace App\Modules\Billing\Application;

use App\Modules\Identity\Application\AssertBillingAccess;
use App\Support\CriticalOperationLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class ReviewTopup
{
    public function __construct(private readonly ClaimVerifiedBankReference $bankReferences) {}

    public function handle(int $operatorId, int $topupId, bool $approve, string $expectedReference, ?int $verifiedAmountRials = null): bool
    {
        return CriticalOperationLog::financial(
            'wallet_topup', 'credit', ['topup_id' => $topupId],
            fn (): bool => DB::transaction(function () use ($operatorId, $topupId, $approve, $expectedReference, $verifiedAmountRials): bool {
                app(AssertBillingAccess::class)->topupReviewer($operatorId);

                $topup = DB::table('billing_topups')->where('id', $topupId)->lockForUpdate()->first();

                // A photo-only request has no payer-declared reference. The reviewer
                // supplies a unique review reference; bank receipt and amount are verified separately.
                $photoOnly = $topup !== null && $topup->payment_reference === null
                    && Schema::hasTable('billing_topup_photos')
                    && DB::table('billing_topup_photos')->where('topup_id', $topupId)->exists();

                if ($topup === null || $topup->status !== 'submitted'
                    || (! $photoOnly && $topup->payment_reference !== $expectedReference)) {
                    throw ValidationException::withMessages(['topup' => 'Review request is stale or missing.']);
                }

                if ($approve) {
                    // Require an independently entered bank amount for every approval path.
                    // Old callbacks or callers without this attestation must fail closed.
                    if ($verifiedAmountRials === null || $verifiedAmountRials < 1
                        || $verifiedAmountRials !== (int) $topup->amount_rials) {
                        throw ValidationException::withMessages(['amount' => 'Verified bank amount must exactly match the requested top-up.']);
                    }

                    $this->bankReferences->handle($operatorId, 'wallet_topup', $topupId, $expectedReference);

                    DB::table('billing_verified_receipts')->insert([
                        'payment_reference' => $expectedReference,
                        'topup_id' => $topupId,
                        'verified_at' => now(),
                    ]);

                    $journalId = (int) DB::table('billing_journals')->insertGetId([
                        'wallet_id' => $topup->wallet_id,
                        'kind' => ($topup->origin ?? 'customer') === 'admin_verified_bank' ? 'admin_verified_topup' : 'topup',
                        'idempotency_key' => 'topup:'.$topupId,
                        'created_at' => now(),
                    ]);

                    // Balanced double-entry: incoming cash debit, customer liability credit.
                    DB::table('billing_postings')->insert([
                        [
                            'journal_id' => $journalId,
                            'wallet_id' => null,
                            'account_code' => 'cash_clearing',
                            'side' => 'debit',
                            'amount_rials' => $topup->amount_rials,
                        ],
                        [
                            'journal_id' => $journalId,
                            'wallet_id' => $topup->wallet_id,
                            'account_code' => 'wallet_liability',
                            'side' => 'credit',
                            'amount_rials' => $topup->amount_rials,
                        ],
                    ]);
                }

                DB::table('billing_topups')->where('id', $topupId)->update([
                    'payment_reference' => $approve && $photoOnly ? $expectedReference : $topup->payment_reference,
                    'status' => $approve ? 'approved' : 'rejected',
                    'reviewed_by' => $operatorId,
                    'reviewed_at' => now(),
                    'updated_at' => now(),
                ]);

                return true;
            }),
        );
    }
}
