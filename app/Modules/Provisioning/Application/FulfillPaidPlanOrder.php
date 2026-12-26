<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Interfaces\Telegram\Notifications\PaymentNotificationOutbox;
use App\Modules\Billing\Application\VerifyWalletOrderDebit;
use App\Modules\Sales\Application\ReferralRewardOutbox;
use App\Support\CriticalOperationLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * SB-05: internal, explicitly invoked consumer of the EXISTING paid-order outbox.
 * Never dispatched by a webhook, payment callback, cron or Telegram handler.
 * A single uncertain remote write permanently blocks automatic replay.
 */
final readonly class FulfillPaidPlanOrder
{
    public function __construct(
        private CheckPlanSquadReadiness $squads,
        private VerifyWalletOrderDebit $wallet,
        private RemnawaveSubscriptionLifecycle $lifecycle,
        private PaymentNotificationOutbox $notifications,
        private ManageResellerWhiteLabel $branding,
    ) {}

    public function handle(int $orderId): int
    {
        if (DB::table('sales_renewal_orders')->where('sales_order_id', $orderId)->exists()) {
            throw new RuntimeException('Renewal order cannot create a second provider user.');
        }
        if (config('services.remnawave.writes_enabled') !== true
            || config('services.remnawave.squad_bindings_live_verified') !== true) {
            throw new RuntimeException('Paid-order provisioning is disabled.');
        }

        $order = $this->claim($orderId);
        if ($order === null) {
            throw new RuntimeException('Managed-plan snapshot or verified Squad binding is not ready; operator review required.');
        }
        $reference = self::reference($orderId);

        $stage = 'provider_create';
        try {
            $remoteId = $this->lifecycle->create(
                $reference,
                self::operationKey($orderId),
                now()->utc()->addDays((int) $order->duration_days)->format('Y-m-d\TH:i:s\Z'),
                $order->traffic_gb === null ? 0 : (int) $order->traffic_gb * 1073741824,
                [(string) $order->internal_squad_uuid],
                $this->branding->externalSquadForPaidOrder($order),
            );

            $stage = 'local_completion';

            return $this->complete($orderId, $remoteId);
        } catch (Throwable $error) {
            $this->needsReview($orderId);
            CriticalOperationLog::failure('activation', $stage, ['order_id' => $orderId], $error);

            throw new RuntimeException('Provisioning outcome requires operator reconciliation; do not retry CREATE.', 0, $error);
        }
    }

    /**
     * Explicit operator-only recovery: remote GET, never another provider POST.
     * The existing lifecycle validates both remote username AND ownership marker
     * and matches quota, expiry, status and Squad before accepting the result.
     */
    public function reconcile(int $orderId): int
    {
        if (DB::table('sales_renewal_orders')->where('sales_order_id', $orderId)->exists()) {
            throw new RuntimeException('Renewal needs the separate read-only reconciliation path.');
        }
        $this->assertOrderId($orderId);
        $decision = DB::transaction(function () use ($orderId): array {
            $order = DB::table('sales_orders')->where('id', $orderId)->lockForUpdate()->first();
            $outbox = DB::table('sales_fulfillment_outbox')->where('sales_order_id', $orderId)->lockForUpdate()->first();

            if ($order === null || $outbox === null || $order->status !== 'paid'
                || ! in_array($outbox->state, ['processing', 'needs_review'], true)
                || $outbox->event_key !== self::operationKey($orderId)) {
                throw new RuntimeException('Order is not eligible for explicit provisioning reconciliation.');
            }

            $this->assertSettlement($order);

            $local = DB::table('provisioning_subscriptions')->where('reference', self::reference($orderId))->first();
            $key = $local?->last_operation_key;
            if (! in_array($key, [self::operationKey($orderId), self::recoveryKey($orderId)], true)) {
                throw new RuntimeException('Unexpected create operation during reconciliation.');
            }
            $op = DB::table('provisioning_operations')->where('idempotency_key', $key)->first();

            if ($op === null || (int) $op->subscription_id !== (int) $local->id
                || $op->kind !== 'create'
                || ! in_array($op->state, ['reserved', 'needs_review', 'completed'], true)) {
                throw new RuntimeException('No recorded create operation to reconcile; operator investigation required.');
            }

            $expected = json_decode((string) $op->expected_payload, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($expected)) {
                throw new RuntimeException('Invalid persisted create intent.');
            }

            return ['state' => (string) $op->state, 'key' => $key, 'externalSquadUuid' => $expected['externalSquadUuid'] ?? null];
        });

        if ($decision['state'] === 'completed') {
            $remote = $this->lifecycle->subscription(self::reference($orderId));
            if ($decision['externalSquadUuid'] !== null && (! $remote->externalSquadKnown
                || $remote->externalSquadUuid !== $decision['externalSquadUuid'])) {
                throw new RuntimeException('External squad membership requires operator review.');
            }
            $remoteId = $remote->id;
        } else {
            $remoteId = $this->lifecycle->reconcileCreate(self::reference($orderId), $decision['key']);
        }

        return $this->complete($orderId, $remoteId);
    }

    private function claim(int $orderId): ?object
    {
        $this->assertOrderId($orderId);

        return DB::transaction(function () use ($orderId): ?object {
            $order = DB::table('sales_orders')->where('id', $orderId)->lockForUpdate()->first();
            $outbox = DB::table('sales_fulfillment_outbox')->where('sales_order_id', $orderId)->lockForUpdate()->first();

            if ($order === null || $order->status !== 'paid' || $outbox === null
                || $outbox->state !== 'pending' || $outbox->event_key !== self::operationKey($orderId)) {
                $exception = new RuntimeException('Order is unpaid, already claimed, or lacks its immutable fulfillment intent.');
                // A stale/replayed job is routine; a paid order missing its immutable intent is not.
                if ($order !== null && $order->status === 'paid'
                    && ($outbox === null || $outbox->event_key !== self::operationKey($orderId))) {
                    CriticalOperationLog::failure('activation', 'preflight', ['order_id' => $orderId], $exception);
                }

                throw $exception;
            }

            $this->assertSettlement($order);

            if (DB::table('provisioning_order_links')->where('sales_order_id', $orderId)->exists()
                || DB::table('provisioning_subscriptions')->where('reference', self::reference($orderId))->exists()
                || DB::table('provisioning_operations')->where('idempotency_key', self::operationKey($orderId))->exists()) {
                throw new RuntimeException('Provisioning already reserved; manual reconciliation required.');
            }

            try {
                if ($order->plan_id === null || $order->plan_revision === null || $order->pricing_revision === null
                    || ! in_array($order->plan_kind, ['volume', 'hybrid', 'time'], true)
                    || (int) $order->duration_days < 1 || (int) $order->duration_days > 3650
                    || (int) $order->total_price_rials < 1
                    || ($order->traffic_gb === null && $order->plan_kind !== 'time')
                    || ($order->traffic_gb !== null && (int) $order->traffic_gb < 1)
                    || ! is_string($order->internal_squad_uuid)) {
                    throw ValidationException::withMessages(['plan' => 'Invalid managed-plan snapshot.']);
                }
                $this->squads->assertOrderReady(
                    (int) $order->plan_id, (int) $order->plan_revision, $order->internal_squad_uuid,
                );
            } catch (ValidationException) {
                // Keep the readiness decision and hold under the same locks.
                // Throw only AFTER this transaction commits the review state.
                DB::table('sales_fulfillment_outbox')->where('id', $outbox->id)->update([
                    'state' => 'needs_review', 'updated_at' => now(),
                ]);
                $this->notifications->planBlocked($orderId);

                return null;
            }

            DB::table('sales_fulfillment_outbox')->where('id', $outbox->id)->update([
                'state' => 'processing',
                'attempts' => (int) $outbox->attempts + 1,
                'updated_at' => now(),
            ]);

            return $order;
        });
    }

    /** Verify an actual, settled Billing journal, never the Sales status alone. */
    public function assertSettlement(object $order): void
    {
        $orderId = (int) $order->id;
        $amount = (int) $order->total_price_rials;
        $wallet = DB::table('sales_order_settlements')->where('sales_order_id', $orderId)->first();
        $bank = DB::table('sales_bank_settlements')->where('sales_order_id', $orderId)->first();

        if (($wallet === null) === ($bank === null)) {
            throw new RuntimeException('Order has no unique verified settlement.');
        }

        if ($wallet !== null) {
            if (! in_array($wallet->method, ['reseller_wallet', 'customer_wallet'], true)
                || (int) $wallet->amount_rials !== $amount
                || ! $this->wallet->handle((int) $order->buyer_user_id, $orderId, (int) $wallet->billing_journal_id, $amount)) {
                throw new RuntimeException('Wallet settlement integrity check failed.');
            }

            return;
        }

        if ($bank === null) {
            throw new RuntimeException('Bank settlement is missing.');
        }

        $journal = DB::table('billing_journals')->where('id', $bank->billing_journal_id)
            ->where('kind', 'direct_bank_sale')
            ->where('idempotency_key', 'direct-bank:order:'.$orderId)->first();
        $claim = DB::table('sales_bank_payment_claims')->where('id', $bank->payment_claim_id)
            ->where('sales_order_id', $orderId)->where('buyer_user_id', $order->buyer_user_id)
            ->where('status', 'approved')->first();
        $verified = DB::table('billing_bank_reference_claims')
            ->where('source_type', 'sales_order')->where('source_id', $orderId)
            ->where('payment_reference', $bank->payment_reference)->exists();
        $postings = DB::table('billing_postings')->where('journal_id', $bank->billing_journal_id)->get();

        if ($journal === null || $claim === null || ! $verified
            || (int) $bank->amount_rials !== $amount || $postings->count() !== 2
            || ! $postings->contains(fn (object $p): bool => $p->account_code === 'cash_clearing'
                && $p->side === 'debit' && $p->wallet_id === null && (int) $p->amount_rials === $amount)
            || ! $postings->contains(fn (object $p): bool => $p->account_code === 'order_liability'
                && $p->side === 'credit' && $p->wallet_id === null && (int) $p->amount_rials === $amount)) {
            throw new RuntimeException('Bank settlement integrity check failed.');
        }
    }

    /** Reuse existing atomic completion after a separately audited recovery. */
    public function completeRecovered(int $orderId, int $remoteId): int
    {
        $reference = self::reference($orderId);
        if (DB::table('provisioning_subscriptions')->where('reference', $reference)
            ->value('last_operation_key') !== self::recoveryKey($orderId)) {
            throw new RuntimeException('Recovery operation is not the current subscription intent.');
        }

        return $this->complete($orderId, $remoteId);
    }

    private function complete(int $orderId, int $remoteId): int
    {
        return DB::transaction(function () use ($orderId, $remoteId): int {
            $order = DB::table('sales_orders')->where('id', $orderId)->lockForUpdate()->first();
            $outbox = DB::table('sales_fulfillment_outbox')->where('sales_order_id', $orderId)->lockForUpdate()->first();
            $local = DB::table('provisioning_subscriptions')->where('reference', self::reference($orderId))->lockForUpdate()->first();
            $key = $local?->last_operation_key;
            $op = in_array($key, [self::operationKey($orderId), self::recoveryKey($orderId)], true)
                ? DB::table('provisioning_operations')->where('idempotency_key', $key)->first()
                : null;

            if ($order === null || $order->status !== 'paid' || $outbox === null
                || ! in_array($outbox->state, ['processing', 'needs_review'], true)
                || $local === null || $local->state !== 'active' || (int) $local->remote_user_id !== $remoteId
                || $op === null || $op->kind !== 'create'
                || (int) $op->subscription_id !== (int) $local->id || $op->state !== 'completed') {
                throw new RuntimeException('Fulfillment mapping requires operator review.');
            }

            $this->assertSettlement($order);
            $existing = DB::table('provisioning_order_links')->where('sales_order_id', $orderId)->first();
            if ($existing !== null && (int) $existing->provisioning_subscription_id !== (int) $local->id) {
                throw new RuntimeException('Order already links to another provider subscription.');
            }

            if ($existing === null) {
                DB::table('provisioning_order_links')->insert([
                    'sales_order_id' => $orderId,
                    'provisioning_subscription_id' => $local->id,
                    'created_at' => now(),
                ]);
            }

            DB::table('sales_orders')->where('id', $orderId)->update(['status' => 'fulfilled', 'updated_at' => now()]);
            $referrals = app(ReferralRewardOutbox::class);
            $rewardFields = $referrals->captureFields();
            DB::table('sales_fulfillment_outbox')->where('id', $outbox->id)->update([
                'state' => 'completed', 'updated_at' => now(), ...$rewardFields,
            ]);
            if (($rewardFields['referral_state'] ?? null) === 'pending') {
                DB::afterCommit(static fn () => $referrals->enqueue($orderId));
            }

            // No success intent until both the verified provider response AND
            // the order-to-owned-subscription linkage are committed.
            $this->notifications->activated($orderId, (int) $order->buyer_user_id);

            return $remoteId;
        });
    }

    private function needsReview(int $orderId): void
    {
        DB::table('sales_fulfillment_outbox')->where('sales_order_id', $orderId)
            ->where('state', 'processing')->update(['state' => 'needs_review', 'updated_at' => now()]);
    }

    private function assertOrderId(int $orderId): void
    {
        if ($orderId < 1) {
            throw new RuntimeException('Invalid paid order identifier.');
        }
    }

    private static function reference(int $orderId): string
    {
        return 'sales-order:'.$orderId;
    }

    private static function operationKey(int $orderId): string
    {
        return self::reference($orderId).':create';
    }

    private static function recoveryKey(int $orderId): string
    {
        return self::reference($orderId).':recovery:create:1';
    }
}
