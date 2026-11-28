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
    public function evidence(int $actorId): Builder
    {
        $this->access->handle($actorId);

        return $this->paidServices()
            ->select('orders.buyer_user_id')
            ->selectRaw('COUNT(*) as service_count')
            ->selectRaw("SUM(CASE WHEN subscriptions.state = 'active' THEN 1 ELSE 0 END) as service_active_count")
            ->selectRaw("SUM(CASE WHEN subscriptions.state = 'needs_review' THEN 1 ELSE 0 END) as service_review_count")
            ->groupBy('orders.buyer_user_id');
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
