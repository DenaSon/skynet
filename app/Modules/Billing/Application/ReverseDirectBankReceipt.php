<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application;

use App\Modules\Identity\Application\AssertBillingAccess;
use App\Modules\Provisioning\Application\FulfillPaidPlanOrder;
use App\Support\CriticalOperationLog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ReverseDirectBankReceipt
{
    public function __construct(private AssertBillingAccess $access) {}

    public function receipts(int $operator): Builder
    {
        $this->access->reviewer($operator);

        return DB::table('sales_bank_settlements as s')
            ->join('sales_bank_payment_claims as c', 'c.id', '=', 's.payment_claim_id')
            ->join('sales_orders as o', 'o.id', '=', 's.sales_order_id')
            ->whereColumn('c.sales_order_id', 'o.id')->whereColumn('c.buyer_user_id', 'o.buyer_user_id')
            ->where('o.status', 'fulfilled')->whereIn('c.status', ['approved', 'voided'])
            ->select('s.payment_claim_id as receipt', 's.sales_order_id as order_id', 's.billing_journal_id as journal',
                's.amount_rials as amount', 'c.status', 'o.buyer_user_id as buyer');
    }

    public function revision(int $operator, int $orderId, int $journal, bool $lock = false): int
    {
        $this->access->reviewer($operator);

        return (int) ($this->latestCorrection($orderId, $journal, $lock)->id ?? $journal);
    }

    public function handle(int $operator, int $receipt, int $orderId, int $journal, int $amount, ?int $revision = null): int
    {
        return $this->correct($operator, $receipt, $orderId, $journal, $amount, $revision ?? $journal, false);
    }

    public function restore(int $operator, int $receipt, int $orderId, int $journal, int $amount, int $revision): int
    {
        return $this->correct($operator, $receipt, $orderId, $journal, $amount, $revision, true);
    }

    private function correct(int $operator, int $receipt, int $orderId, int $journal, int $amount, int $revision, bool $restore): int
    {
        return CriticalOperationLog::financial(
            'bank_reversal', 'reversal', ['claim_id' => $receipt, 'order_id' => $orderId],
            fn (): int => DB::transaction(function () use ($operator, $receipt, $orderId, $journal, $amount, $revision, $restore): int {
                $this->access->reviewer($operator);
                $order = DB::table('sales_orders')->where('id', $orderId)->lockForUpdate()->first();
                $row = $this->receipts($operator)->where('c.id', $receipt)->lockForUpdate()->first();
                if ($order === null || $row === null || $row->status !== ($restore ? 'voided' : 'approved')
                    || (int) $row->order_id !== $orderId || (int) $row->journal !== $journal
                    || (int) $row->amount !== $amount || $amount <= 0) {
                    throw ValidationException::withMessages(['receipt' => 'Receipt changed or unavailable.']);
                }

                // Do not race a confirmed or uncertain bank-driven provider write.
                // A not-yet-started job is fenced by the correction revision instead.
                $subscription = DB::table('provisioning_subscriptions')->where('reference', 'sales-order:'.$orderId)->lockForUpdate()->first();
                if ($subscription !== null && in_array($subscription->state, ['reserved', 'needs_review'], true)
                    && str_starts_with((string) $subscription->last_operation_key, 'bank-status:')) {
                    throw ValidationException::withMessages(['receipt' => 'Verify the previous service status change first.']);
                }

                $previous = $this->latestCorrection($orderId, $journal, true);
                if ((int) ($previous->id ?? $journal) !== $revision
                    || ($restore && ($previous === null || $previous->kind !== 'direct_bank_sale_reversal'))
                    || (! $restore && $previous !== null && $previous->kind !== 'direct_bank_sale_restore')) {
                    throw ValidationException::withMessages(['receipt' => 'Receipt correction history changed.']);
                }

                if ($previous !== null) {
                    $this->assertCorrection($previous, $amount, ! $restore);
                }

                // Restore the claim inside the same transaction so the existing
                // settlement integrity proof can be reused. Any failure rolls back.
                if ($restore) {
                    DB::table('sales_bank_payment_claims')->where('id', $receipt)->update(['status' => 'approved', 'updated_at' => now()]);
                }
                app(FulfillPaidPlanOrder::class)->assertSettlement($order);

                $key = $previous === null
                    ? 'reverse:direct-bank:journal:'.$journal
                    : ($restore ? 'restore' : 'reverse').':direct-bank:order:'.$orderId.':after:'.$revision;
                $id = (int) DB::table('billing_journals')->insertGetId([
                    'wallet_id' => null, 'kind' => $restore ? 'direct_bank_sale_restore' : 'direct_bank_sale_reversal',
                    'idempotency_key' => $key, 'created_at' => now(),
                ]);
                foreach (['cash_clearing' => ($restore ? 'debit' : 'credit'), 'order_liability' => ($restore ? 'credit' : 'debit')] as $account => $side) {
                    DB::table('billing_postings')->insert([
                        'journal_id' => $id, 'wallet_id' => null, 'account_code' => $account,
                        'side' => $side, 'amount_rials' => $amount,
                    ]);
                }
                DB::table('sales_payment_review_audits')->insert([
                    'payment_claim_id' => $receipt, 'reviewer_user_id' => $operator,
                    'decision' => $restore ? 'bank_restored' : 'no_bank_deposit', 'created_at' => now(),
                ]);
                if (! $restore) {
                    DB::table('sales_bank_payment_claims')->where('id', $receipt)->update(['status' => 'voided', 'updated_at' => now()]);
                }

                return $id;
            }, 3),
        );
    }

    private function latestCorrection(int $orderId, int $journal, bool $lock = false): ?object
    {
        $query = DB::table('billing_journals')
            ->where(function (Builder $query) use ($orderId, $journal): void {
                $query->where('idempotency_key', 'reverse:direct-bank:journal:'.$journal)
                    ->orWhere('idempotency_key', 'like', 'restore:direct-bank:order:'.$orderId.':after:%')
                    ->orWhere('idempotency_key', 'like', 'reverse:direct-bank:order:'.$orderId.':after:%');
            })->orderByDesc('id');

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    private function assertCorrection(object $journal, int $amount, bool $restored): void
    {
        $postings = DB::table('billing_postings')->where('journal_id', $journal->id)->get();
        if ($journal->wallet_id !== null || $postings->count() !== 2
            || ! $postings->contains(fn (object $p): bool => $p->account_code === 'cash_clearing'
                && $p->side === ($restored ? 'debit' : 'credit') && $p->wallet_id === null && (int) $p->amount_rials === $amount)
            || ! $postings->contains(fn (object $p): bool => $p->account_code === 'order_liability'
                && $p->side === ($restored ? 'credit' : 'debit') && $p->wallet_id === null && (int) $p->amount_rials === $amount)) {
            throw ValidationException::withMessages(['receipt' => 'Correction journal integrity check failed.']);
        }
    }
}
