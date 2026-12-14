<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Billing\Application\ReverseDirectBankReceipt;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The correction journal is the durable intent. Reuse the provider lifecycle's
 * operation journal and GET-only reconciliation; never replay an uncertain PATCH.
 */
final readonly class SyncBankReceiptSubscription
{
    public function __construct(
        private ReverseDirectBankReceipt $receipts,
        private RemnawaveSubscriptionLifecycle $lifecycle,
    ) {}

    /** @return array{state:string,canSync:bool,order:int} */
    public function summary(int $actor, int $receipt, int $revision): array
    {
        $row = $this->receipt($actor, $receipt, $revision);
        if ($row === null) {
            return ['state' => 'unavailable', 'canSync' => false, 'order' => 0];
        }
        $order = (int) $row->order_id;
        $sub = $this->subscription($order);
        if ($sub === null) {
            return ['state' => 'manual', 'canSync' => false, 'order' => 0];
        }
        $mode = $row->status === 'voided' ? 'disable' : 'enable';
        $key = self::key($order, $revision, $mode);
        $op = DB::table('provisioning_operations')->where('idempotency_key', $key)->where('subscription_id', $sub->id)->first();
        if ($op !== null) {
            $state = $op->state === 'completed'
                ? ($sub->last_operation_key === $key ? 'completed' : 'changed')
                : 'review';

            return ['state' => $state, 'canSync' => false, 'order' => $order];
        }
        if ($sub->state !== 'active') {
            return ['state' => 'review', 'canSync' => false, 'order' => $order];
        }
        if (! $this->eligible($row, $sub, $revision)) {
            return ['state' => 'manual', 'canSync' => false, 'order' => $order];
        }
        $enabled = config('services.remnawave.writes_enabled') === true;

        return ['state' => $enabled ? 'not_recorded' : 'writes_off', 'canSync' => $enabled, 'order' => $order];
    }

    public function handle(int $actor, int $receipt, int $revision): void
    {
        $row = $this->receipt($actor, $receipt, $revision);
        if ($row === null || config('services.remnawave.writes_enabled') !== true) {
            return;
        }
        $order = (int) $row->order_id;
        $sub = $this->subscription($order);
        if ($sub === null || $sub->state !== 'active' || ! $this->eligible($row, $sub, $revision)) {
            return;
        }
        $mode = $row->status === 'voided' ? 'disable' : 'enable';
        $key = self::key($order, $revision, $mode);
        if (DB::table('provisioning_operations')->where('idempotency_key', $key)->exists()) {
            return;
        }

        $reference = (string) $sub->reference;
        $before = $this->lifecycle->subscription($reference);
        if ($before->id !== (int) $sub->remote_user_id) {
            throw new RuntimeException('Bank receipt subscription identity changed.');
        }
        $expected = $mode === 'disable' ? 'ACTIVE' : 'DISABLED';
        if ($before->status !== $expected || new DateTimeImmutable($before->expireAt) <= new DateTimeImmutable('now')
            || ($mode === 'enable' && $before->trafficLimitBytes > 0 && $before->usedTrafficBytes >= $before->trafficLimitBytes)) {
            // Already disabled, expired, exhausted or manually changed: do not
            // manufacture a provider operation or re-enable someone else's work.
            return;
        }

        $guard = function (object $locked) use ($actor, $receipt, $revision, $sub, $row): void {
            $fresh = $this->receipt($actor, $receipt, $revision, true);
            if ($fresh === null || $fresh->status !== $row->status
                || (int) $locked->id !== (int) $sub->id
                || (int) $locked->remote_user_id !== (int) $sub->remote_user_id
                || $locked->last_operation_key !== $sub->last_operation_key
                || ! $this->eligible($fresh, $locked, $revision, true)) {
                throw new RuntimeException('Bank receipt or subscription changed before reservation.');
            }
        };
        if ($mode === 'disable') {
            $this->lifecycle->disable($reference, $key, $actor, 'bank_receipt', $expected, $guard, $order);
        } else {
            $this->lifecycle->enable($reference, $key, $actor, 'bank_receipt', $expected, $guard, $order);
        }
    }

    private function receipt(int $actor, int $receipt, int $revision, bool $lock = false): ?object
    {
        $query = $this->receipts->receipts($actor)->where('c.id', $receipt);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($row === null || $revision === (int) $row->journal
            || $this->receipts->revision($actor, (int) $row->order_id, (int) $row->journal, $lock) !== $revision) {
            return null;
        }

        return $row;
    }

    private function subscription(int $order): ?object
    {
        return DB::table('sales_orders as o')
            ->join('sales_fulfillment_outbox as intent', 'intent.sales_order_id', '=', 'o.id')
            ->join('provisioning_order_links as link', 'link.sales_order_id', '=', 'o.id')
            ->join('provisioning_subscriptions as sub', 'sub.id', '=', 'link.provisioning_subscription_id')
            ->where('o.id', $order)->where('o.status', 'fulfilled')->whereNotNull('o.plan_id')
            ->where('intent.state', 'completed')->where('sub.reference', 'sales-order:'.$order)
            ->whereNotNull('sub.remote_user_id')->first(['sub.*']);
    }

    private function eligible(object $row, object $sub, int $revision, bool $lock = false): bool
    {
        $order = (int) $row->order_id;
        // A renewal receipt is not a standalone service. Also protect every
        // paid/fulfilled renewal of the original service, conservatively.
        $renewals = DB::table('sales_renewal_orders as r')
            ->join('sales_orders as o', 'o.id', '=', 'r.sales_order_id')
            ->where('r.provisioning_subscription_id', $sub->id)
            ->whereIn('o.status', ['paid', 'fulfilled']);
        if (($lock ? $renewals->lockForUpdate() : $renewals)->first(['r.sales_order_id']) !== null) {
            return false;
        }
        $correction = DB::table('billing_journals')->where('id', $revision)->first();
        if ($correction === null) {
            return false;
        }
        if ($row->status === 'voided') {
            return $correction->kind === 'direct_bank_sale_reversal';
        }
        $prefix = 'restore:direct-bank:order:'.$order.':after:';
        if ($correction->kind !== 'direct_bank_sale_restore'
            || ! str_starts_with((string) $correction->idempotency_key, $prefix)) {
            return false;
        }
        $prior = (int) substr((string) $correction->idempotency_key, strlen($prefix));
        $key = self::key($order, $prior, 'disable');

        // Only undo a completed disable caused by this exact reversal, and
        // only if no intervening local provider operation superseded it.
        return $sub->last_operation_key === $key
            && DB::table('provisioning_operations')->where('subscription_id', $sub->id)
                ->where('idempotency_key', $key)->where('kind', 'disable')
                ->where('state', 'completed')->where('reason_code', 'bank_receipt')
                ->where('preflight_status', 'ACTIVE')->exists();
    }

    private static function key(int $order, int $revision, string $mode): string
    {
        return 'bank-status:'.$order.':'.$revision.':'.$mode;
    }
}
