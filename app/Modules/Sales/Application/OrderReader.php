<?php

namespace App\Modules\Sales\Application;

use App\Modules\Identity\Application\ResolveSalesBuyer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OrderReader
{
    /**
     * @return list<OrderDetails>
     */
    public function recent(int $buyerId): array
    {
        app(ResolveSalesBuyer::class)->isReseller($buyerId);

        return DB::table('sales_orders')->where('buyer_user_id', $buyerId)
            ->orderByDesc('id')->limit(10)->get()
            ->map(fn (object $row): OrderDetails => $this->map($row))
            ->all();
    }

    /** @return list<OrderDetails> */
    public function recentPlans(int $buyerId): array
    {
        app(ResolveSalesBuyer::class)->isReseller($buyerId);

        return $this->purchaseHistoryQuery($buyerId)->orderByDesc('sales_orders.id')->limit(10)->get()
            ->map(fn (object $row): OrderDetails => $this->map($row))->all();
    }

    /**
     * Sales Bot purchase history includes both new purchases and renewals.
     * Filtering uses the same latest owned receipt as the displayed status.
     */
    public function pagePlanHistory(int $buyerId, int $limit = 10, ?int $beforeOrderId = null, string $filter = 'all'): OrderCursorPage
    {
        $this->assertActiveBuyer($buyerId);

        if ($limit < 1 || $limit > 50 || ($beforeOrderId !== null && $beforeOrderId < 1)
            || ! in_array($filter, ['all', 'unpaid', 'review', 'paid', 'done', 'other'], true)) {
            throw ValidationException::withMessages(['page' => 'Invalid order history pagination.']);
        }

        $query = $this->purchaseHistoryQuery($buyerId);
        if (in_array($filter, ['unpaid', 'review'], true)) {
            $query->where('sales_orders.status', 'pending_payment');
            $latestProtected = static function (Builder $claims): void {
                $claims->selectRaw('1')->from('sales_bank_payment_claims as current_claim')
                    ->whereColumn('current_claim.sales_order_id', 'sales_orders.id')
                    ->whereColumn('current_claim.buyer_user_id', 'sales_orders.buyer_user_id')
                    ->whereIn('current_claim.status', ['submitted', 'approved'])
                    ->where('current_claim.id', '=', static function (Builder $latest): void {
                        $latest->select('claims.id')->from('sales_bank_payment_claims as claims')
                            ->whereColumn('claims.sales_order_id', 'sales_orders.id')
                            ->whereColumn('claims.buyer_user_id', 'sales_orders.buyer_user_id')
                            ->orderByDesc('claims.id')->limit(1);
                    });
            };
            if ($filter === 'review') {
                $query->whereExists($latestProtected);
            } else {
                $query->whereNotExists($latestProtected);
            }
        } elseif ($filter === 'paid') {
            $query->where('sales_orders.status', 'paid');
        } elseif ($filter === 'done') {
            $query->where('sales_orders.status', 'fulfilled');
        } elseif ($filter === 'other') {
            $query->whereNotIn('sales_orders.status', ['pending_payment', 'paid', 'fulfilled']);
        }

        $previous = null;
        if ($beforeOrderId !== null) {
            // Same filtered, owner-scoped keyset as the forward page.
            $boundary = (clone $query)->where('sales_orders.id', '>=', $beforeOrderId)
                ->select('sales_orders.id')->orderBy('sales_orders.id')->offset($limit)->limit(1)->value('sales_orders.id');
            $previous = (int) ($boundary ?? 0);
            $query->where('sales_orders.id', '<', $beforeOrderId);
        }

        $rows = $query->orderByDesc('sales_orders.id')->limit($limit + 1)->get();
        $orders = $rows->take($limit)->map(fn (object $row): OrderDetails => $this->map($row))->all();

        return new OrderCursorPage(
            orders: array_values($orders),
            nextBeforeOrderId: $rows->count() > $limit ? $orders[array_key_last($orders)]->id : null,
            previousBeforeOrderId: $previous,
        );
    }

    private function purchaseHistoryQuery(int $buyerId): Builder
    {
        return $this->visibleInPurchaseLists(
            DB::table('sales_orders')->where('buyer_user_id', $buyerId)->whereNotNull('plan_id'),
            'sales_orders',
        )->select('sales_orders.*')->addSelect([
            'latest_receipt_status' => DB::table('sales_bank_payment_claims as claims')
                ->select('claims.status')
                ->whereColumn('claims.sales_order_id', 'sales_orders.id')
                ->whereColumn('claims.buyer_user_id', 'sales_orders.buyer_user_id')
                ->orderByDesc('claims.id')->limit(1),
        ]);
    }

    /** @return list<OrderDetails> */
    public function recentNewPlans(int $buyerId): array
    {
        return $this->pageNewPlans($buyerId, 10)->orders;
    }

    /**
     * Owner-scoped, newest-first keyset pagination for NEW plan purchases only.
     * Renewals remain in their separate flow; no provider requests are made.
     */
    public function pageNewPlans(int $buyerId, int $limit = 9, ?int $beforeOrderId = null): OrderCursorPage
    {
        app(ResolveSalesBuyer::class)->isReseller($buyerId);

        if ($limit < 1 || $limit > 50 || ($beforeOrderId !== null && $beforeOrderId < 1)) {
            throw ValidationException::withMessages(['page' => 'Invalid order pagination.']);
        }

        $query = DB::table('sales_orders as orders')
            ->where('orders.buyer_user_id', $buyerId)
            ->whereNotNull('orders.plan_id')
            ->whereNotExists(static function (Builder $query): void {
                $query->selectRaw('1')->from('sales_renewal_orders as renewals')
                    ->whereColumn('renewals.sales_order_id', 'orders.id');
            });

        if ($beforeOrderId !== null) {
            $query->where('orders.id', '<', $beforeOrderId);
        }

        $rows = $this->visibleInPurchaseLists($query, 'orders')
            ->orderByDesc('orders.id')->limit($limit + 1)->get(['orders.*']);
        $orders = $rows->take($limit)->map(fn (object $row): OrderDetails => $this->map($row))->all();

        return new OrderCursorPage(
            orders: array_values($orders),
            nextBeforeOrderId: $rows->count() > $limit ? $orders[count($orders) - 1]->id : null,
        );
    }

    /** Reject renewals even when a caller supplies a valid owned order ID. */
    public function findNewPlan(int $buyerId, int $orderId): OrderDetails
    {
        $order = $this->findPlan($buyerId, $orderId);

        if (DB::table('sales_renewal_orders')->where('sales_order_id', $order->id)->exists()) {
            throw ValidationException::withMessages(['order' => 'Order is not available here.']);
        }

        return $order;
    }

    /**
     * Latest renewal of this exact owned source order. No unrelated renewal/order
     * can be selected through browser-supplied identifiers.
     */
    public function latestRenewalForSource(int $buyerId, int $sourceOrderId): ?OrderDetails
    {
        app(ResolveSalesBuyer::class)->isReseller($buyerId);

        if ($sourceOrderId < 1) {
            throw ValidationException::withMessages(['order' => 'Source order not found.']);
        }

        $row = DB::table('sales_renewal_orders as renewal')
            ->join('sales_orders as orders', 'orders.id', '=', 'renewal.sales_order_id')
            ->join('sales_orders as source', 'source.id', '=', 'renewal.source_order_id')
            ->where('renewal.source_order_id', $sourceOrderId)
            ->where('source.buyer_user_id', $buyerId)
            ->where('orders.buyer_user_id', $buyerId)
            ->orderByDesc('orders.id')
            ->select('orders.*')
            ->first();

        return $row === null ? null : $this->map($row);
    }

    /**
     * Reuse an already payable snapshot when the same selection is tapped again.
     * The explicit new-purchase route bypasses this lookup.
     */
    public function pendingForQuote(int $buyerId, PlanPriceQuote $quote): ?OrderDetails
    {
        app(ResolveSalesBuyer::class)->isReseller($buyerId);

        $row = DB::table('sales_orders')
            ->where('buyer_user_id', $buyerId)
            ->where('status', 'pending_payment')
            ->where('plan_id', $quote->planId)
            ->where('plan_revision', $quote->planRevision)
            ->where('pricing_revision', $quote->pricingRevision)
            ->where('duration_days', $quote->durationDays)
            ->where('traffic_gb', $quote->trafficGb)
            ->where('total_price_rials', $quote->totalPriceRials)
            ->orderByDesc('id')->first();

        return $row === null ? null : $this->map($row);
    }

    public function findPlan(int $buyerId, int $orderId): OrderDetails
    {
        $order = $this->find($buyerId, $orderId);
        if ($order->planId === null) {
            throw ValidationException::withMessages(['order' => 'Order not found.']);
        }

        return $order;
    }

    /**
     * Bounded, owner-scoped keyset pagination for future shared presenters.
     * Zero provider lookups; no cross-tenant rows are ever returned.
     */
    public function page(int $buyerId, int $limit = 20, ?int $beforeOrderId = null): OrderCursorPage
    {
        app(ResolveSalesBuyer::class)->isReseller($buyerId);

        if ($limit < 1 || $limit > 50 || ($beforeOrderId !== null && $beforeOrderId < 1)) {
            throw ValidationException::withMessages(['page' => 'Invalid order pagination.']);
        }

        $query = DB::table('sales_orders')->where('buyer_user_id', $buyerId);

        if ($beforeOrderId !== null) {
            $query->where('id', '<', $beforeOrderId);
        }

        $rows = $query->orderByDesc('id')->limit($limit + 1)->get();
        $hasNext = $rows->count() > $limit;
        $orders = $rows->take($limit)->map(fn (object $row): OrderDetails => $this->map($row))->all();

        return new OrderCursorPage(
            orders: array_values($orders),
            nextBeforeOrderId: $hasNext ? $orders[array_key_last($orders)]->id : null,
        );
    }

    /**
     * Purchase lists only: leave payment, direct order access and history intact.
     * Protect pending/approved bank receipts and renewals at any age.
     */
    private function visibleInPurchaseLists(Builder $query, string $orders): Builder
    {
        $cutoff = now()->subHours(48);

        return $query->where(static function (Builder $visible) use ($orders, $cutoff): void {
            $visible->where($orders.'.status', '!=', 'pending_payment')
                ->orWhere($orders.'.created_at', '>', $cutoff)
                ->orWhereExists(static function (Builder $claims) use ($orders): void {
                    $claims->selectRaw('1')->from('sales_bank_payment_claims as claims')
                        ->whereColumn('claims.sales_order_id', $orders.'.id')
                        ->whereIn('claims.status', ['submitted', 'approved']);
                })
                ->orWhereExists(static function (Builder $renewals) use ($orders): void {
                    $renewals->selectRaw('1')->from('sales_renewal_orders as renewals')
                        ->whereColumn('renewals.sales_order_id', $orders.'.id');
                });
        });
    }

    /**
     * Recheck the existing active-buyer gate without fetching an order row.
     * The return value of isReseller is intentionally not used: this reader
     * also serves active members, while inactive/missing accounts are denied.
     */
    public function assertActiveBuyer(int $buyerId): void
    {
        app(ResolveSalesBuyer::class)->isReseller($buyerId);
    }

    /**
     * Read a bounded set of orders owned by one active buyer in a single query.
     * Results preserve the requested ID order; missing/foreign IDs fail closed.
     *
     * @param  array<int, mixed>  $orderIds
     * @return list<OrderDetails>
     */
    public function findMany(int $buyerId, array $orderIds): array
    {
        $this->assertActiveBuyer($buyerId);

        if (! array_is_list($orderIds) || count($orderIds) > 50) {
            throw ValidationException::withMessages(['orders' => 'Invalid order lookup.']);
        }

        $seen = [];
        $validatedIds = [];
        foreach ($orderIds as $orderId) {
            if (! is_int($orderId) || $orderId < 1 || isset($seen[$orderId])) {
                throw ValidationException::withMessages(['orders' => 'Invalid order lookup.']);
            }

            $seen[$orderId] = true;
            $validatedIds[] = $orderId;
        }

        if ($validatedIds === []) {
            return [];
        }

        $rows = DB::table('sales_orders')
            ->where('buyer_user_id', $buyerId)
            ->whereIn('id', $validatedIds)
            ->get();

        $ordersById = [];
        foreach ($rows as $row) {
            $order = $this->map($row);
            $ordersById[$order->id] = $order;
        }

        $orders = [];
        foreach ($validatedIds as $orderId) {
            if (! isset($ordersById[$orderId])) {
                throw ValidationException::withMessages(['orders' => 'Order not found.']);
            }

            $orders[] = $ordersById[$orderId];
        }

        return $orders;
    }

    public function find(int $buyerId, int $orderId): OrderDetails
    {
        app(ResolveSalesBuyer::class)->isReseller($buyerId);

        $row = DB::table('sales_orders')->where('buyer_user_id', $buyerId)
            ->where('id', $orderId)->first();

        if ($row === null) {
            throw ValidationException::withMessages(['order' => 'Order not found.']);
        }

        return $this->map($row);
    }

    public function byKey(int $buyerId, string $idempotencyKey): ?OrderDetails
    {
        app(ResolveSalesBuyer::class)->isReseller($buyerId);

        $row = DB::table('sales_orders')->where('buyer_user_id', $buyerId)
            ->where('idempotency_key', $idempotencyKey)->first();

        return $row === null ? null : $this->map($row);
    }

    private function map(object $row): OrderDetails
    {
        return new OrderDetails(
            id: (int) $row->id,
            buyerUserId: (int) $row->buyer_user_id,
            productSlug: (string) $row->product_slug,
            productName: (string) $row->product_name,
            durationDays: (int) $row->duration_days,
            trafficGb: $row->traffic_gb === null ? null : (int) $row->traffic_gb,
            publicPriceRials: (int) $row->public_price_rials,
            discountPercent: (int) $row->discount_percent,
            discountRials: (int) $row->discount_rials,
            totalPriceRials: (int) $row->total_price_rials,
            status: (string) $row->status,
            createdAt: (string) $row->created_at,
            planId: $row->plan_id === null ? null : (int) $row->plan_id,
            planSlug: ($row->plan_slug ?? null) === null ? null : (string) $row->plan_slug,
            planKind: ($row->plan_kind ?? null) === null ? null : (string) $row->plan_kind,
            planRevision: ($row->plan_revision ?? null) === null ? null : (int) $row->plan_revision,
            pricingRevision: ($row->pricing_revision ?? null) === null ? null : (int) $row->pricing_revision,
            internalSquadUuid: ($row->internal_squad_uuid ?? null) === null ? null : (string) $row->internal_squad_uuid,
            buyerCategory: ($row->buyer_category ?? null) === null ? null : (string) $row->buyer_category,
            latestReceiptStatus: ($row->latest_receipt_status ?? null) === null ? null : (string) $row->latest_receipt_status,
        );
    }
}
