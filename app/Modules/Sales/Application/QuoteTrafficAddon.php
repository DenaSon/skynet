<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application;

use App\Modules\Identity\Application\AuthorizeSubscriptionViewer;
use App\Modules\Identity\Application\ResolveSalesBuyer;
use App\Modules\Identity\Application\SubscriptionViewer;
use App\Modules\Provisioning\Application\ReadTrafficAddonSubscription;
use App\Settings\TrafficAddonSettings;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Phase 1: non-payable quote for extra traffic on the same service. */
final readonly class QuoteTrafficAddon
{
    public const MAX_GB = 500;

    public function __construct(
        private AuthorizeSubscriptionViewer $authorize,
        private ResolveSalesBuyer $buyers,
        private OrderReader $orders,
        private ListVisiblePlans $plans,
        private ReadTrafficAddonSubscription $subscriptions,
    ) {}

    public function handle(SubscriptionViewer $viewer, int $sourceOrderId, int $trafficGb): TrafficAddonQuote
    {
        if ($trafficGb < 1 || $trafficGb > self::MAX_GB) {
            throw ValidationException::withMessages(['traffic' => 'Invalid extra traffic amount.']);
        }

        $buyerId = $this->authorize->userId($viewer);
        $this->assertBuyer($buyerId);
        $source = $this->orders->find($buyerId, $sourceOrderId);
        $this->assertSource($source);
        $this->rateRials();

        // The existing access boundary verifies the immutable remote identity,
        // owner and binding before and after the GET.
        $usage = $this->subscriptions->handle(
            $viewer, $sourceOrderId, (string) $source->internalSquadUuid, $trafficGb * 1073741824,
        );
        if ($usage === null) {
            throw ValidationException::withMessages(['traffic' => 'Service is not eligible for extra traffic.']);
        }

        if ($this->authorize->userId($viewer) !== $buyerId) {
            throw new AuthorizationException;
        }
        $reseller = $this->assertBuyer($buyerId);
        $fresh = $this->orders->find($buyerId, $sourceOrderId);
        $this->assertSource($fresh);
        if ($fresh->planId !== $source->planId || $fresh->internalSquadUuid !== $source->internalSquadUuid
            || $fresh->trafficGb !== $source->trafficGb) {
            throw ValidationException::withMessages(['traffic' => 'Service changed during quotation.']);
        }

        // Reuse the current published tariff's discount, not the historic
        // order's discount or the legacy catalog's fixed configuration.
        $plan = $this->plans->find($buyerId, (int) $fresh->planId);
        $price = DB::table('sales_plan_prices')->where('plan_id', $plan->id)
            ->where('status', 'active')->first();
        if ($plan->kind === 'time' || $price === null || (int) $price->configured_plan_revision !== $plan->revision) {
            throw ValidationException::withMessages(['pricing' => 'No current published volume tariff.']);
        }

        $rate = $this->rateRials();
        $discount = $reseller ? (int) $price->reseller_discount_percent : 0;
        $amounts = PublishedPlanPriceAmounts::calculate(
            method: 'formula',
            fixedRials: null,
            baseRials: 0,
            perGbRials: $rate,
            perDayRials: 0,
            durationDays: 0,
            trafficGb: $trafficGb,
            discountPercent: $discount,
            minimumTotalRials: 1,
        );

        return new TrafficAddonQuote(
            buyerUserId: $buyerId,
            sourceOrderId: $sourceOrderId,
            planId: $plan->id,
            planRevision: $plan->revision,
            pricingRevision: (int) $price->revision,
            trafficGb: $trafficGb,
            perGbRials: $rate,
            publicPriceRials: $amounts['public'],
            discountPercent: $discount,
            discountRials: $amounts['discount'],
            totalPriceRials: $amounts['total'],
            currentLimitBytes: $usage->limitBytes,
            usedBytes: $usage->usedBytes,
            expireAt: $usage->expireAt,
        );
    }

    private function assertBuyer(int $buyerId): bool
    {
        $reseller = $this->buyers->isReseller($buyerId);
        if (! $reseller && ! $this->buyers->isMember($buyerId)) {
            throw new AuthorizationException;
        }

        return $reseller;
    }

    private function assertSource(OrderDetails $source): void
    {
        if ($source->status !== 'fulfilled' || $source->planId === null
            || $source->internalSquadUuid === null || $source->trafficGb === null || $source->trafficGb < 1
            || ! in_array($source->planKind, ['volume', 'hybrid'], true)) {
            throw ValidationException::withMessages(['traffic' => 'Service is not eligible for extra traffic.']);
        }
    }

    private function rateRials(): int
    {
        $rate = TrafficAddonSettings::current()->per_gb_toman;
        if ($rate === null || $rate === 0 || ! TrafficAddonSettings::validRate($rate)) {
            throw ValidationException::withMessages(['pricing' => 'Extra traffic rate is not available.']);
        }

        return $rate * 10;
    }
}
