<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Application;

use App\Modules\Identity\Application\AssertCatalogManagementAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

final readonly class ReadCrmLocalServices
{
    public function __construct(private AssertCatalogManagementAccess $access) {}

    /** @return LengthAwarePaginator<int, \stdClass> */
    public function page(int $actorId, int $subjectId, int $page): LengthAwarePaginator
    {
        $this->access->handle($actorId);

        return $this->paidServices()
            ->where('orders.buyer_user_id', $subjectId)
            ->select('orders.id', 'orders.product_name', 'subscriptions.state', 'orders.created_at')
            ->orderByDesc('orders.id')->paginate(50, page: $page);
    }

    /** Local evidence only; neither state nor counts establish current provider availability. */
    public function evidence(int $actorId, bool $resellerOnly = false): Builder
    {
        $this->access->handle($actorId);

        return $this->paidServices()
            ->when($resellerOnly, static fn (Builder $query) => $query->where('orders.buyer_category', 'reseller'))
            ->select('orders.buyer_user_id')
            ->selectRaw('COUNT(*) as service_count')
            ->selectRaw("SUM(CASE WHEN subscriptions.state = 'active' THEN 1 ELSE 0 END) as service_active_count")
            ->selectRaw("SUM(CASE WHEN subscriptions.state = 'needs_review' THEN 1 ELSE 0 END) as service_review_count")
            ->groupBy('orders.buyer_user_id');
    }

    /** @param list<int> $remoteIds */
    public function providerBindings(int $actorId, array $remoteIds, bool $resellerOnly = false): Builder
    {
        $this->access->handle($actorId);

        return $this->paidServices()
            ->when($resellerOnly, static fn (Builder $query) => $query->where('orders.buyer_category', 'reseller'))
            ->where('subscriptions.state', 'active')
            ->whereIntegerInRaw('subscriptions.remote_user_id', $remoteIds)
            ->select('orders.id as order_id', 'orders.buyer_user_id', 'subscriptions.reference', 'subscriptions.remote_user_id', 'subscriptions.remote_username');
    }

    /**
     * Initial paid orders, including incomplete bindings. Renewals do not
     * create another subscription and must not inflate counts or mark it unknown.
     */
    public function providerAccountBindings(int $actorId): Builder
    {
        $this->access->handle($actorId);

        return DB::table('sales_orders as orders')
            ->leftJoin('provisioning_order_links as links', 'links.sales_order_id', '=', 'orders.id')
            ->leftJoin('provisioning_subscriptions as subscriptions', 'subscriptions.id', '=', 'links.provisioning_subscription_id')
            ->whereIn('orders.status', ['paid', 'fulfilled'])
            ->whereNotExists(static fn (Builder $renewal) => $renewal->selectRaw('1')
                ->from('sales_renewal_orders')->whereColumn('sales_renewal_orders.sales_order_id', 'orders.id'))
            ->select('orders.id as order_id', 'orders.buyer_user_id', 'subscriptions.reference', 'subscriptions.remote_user_id', 'subscriptions.remote_username', 'subscriptions.state');
    }

    private function paidServices(): Builder
    {
        // Match the existing support profile's local ownership rule.
        // Never return credentials, remote identifiers or a live provider state.
        return DB::table('sales_orders as orders')
            ->join('provisioning_order_links as links', 'links.sales_order_id', '=', 'orders.id')
            ->join('provisioning_subscriptions as subscriptions', 'subscriptions.id', '=', 'links.provisioning_subscription_id')
            ->whereIn('orders.status', ['paid', 'fulfilled']);
    }
}
