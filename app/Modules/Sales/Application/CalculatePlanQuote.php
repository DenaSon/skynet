<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application;

use App\Modules\Identity\Application\ResolveSalesBuyer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Canonical buyer-authorized, read-only quote engine for managed plans.
 * No order/ledger writes, payment transitions or Remnawave activity.
 */
final readonly class CalculatePlanQuote
{
    public function __construct(private ListVisiblePlans $plans, private ResolveSalesBuyer $buyers) {}

    public function handle(int $buyerId, int $planId, int $durationDays, ?int $trafficGb): PlanPriceQuote
    {
        // Fresh Identity/role/status and product + plan availability on each
        // attempt; never trust a Nutgram callback or previously returned DTO.
        $plan = $this->plans->find($buyerId, $planId);

        return $this->quoteForPlan($buyerId, $plan, $durationDays, $trafficGb);
    }

    /**
     * Fresh single-plan discovery. The preview and its plan use the same
     * authorized record; builders must still have a valid maximum selection.
     * Never accept a caller-supplied plan or replace checkout revalidation.
     *
     * @return array{plan:PlanSummary,quote:PlanPriceQuote}
     */
    public function forPreview(int $buyerId, int $planId, string $mode): array
    {
        $plan = $this->plans->find($buyerId, $planId);
        if ($mode === 'preset' && $plan->mode === 'preset' && $plan->durationDays !== null) {
            $days = $plan->durationDays;
            $gb = $plan->trafficGb;
        } elseif ($mode === 'builder' && $plan->mode === 'builder' && $plan->audience === 'reseller') {
            $days = $plan->maxDays;
            $gb = $plan->maxGb;
        } else {
            throw ValidationException::withMessages(['plan' => 'Plan not available for preview.']);
        }

        return ['plan' => $plan, 'quote' => $this->quoteForPlan($buyerId, $plan, $days, $gb)];
    }

    private function quoteForPlan(int $buyerId, PlanSummary $plan, int $durationDays, ?int $trafficGb): PlanPriceQuote
    {
        $this->validateSelection($plan, $durationDays, $trafficGb);

        $price = DB::table('sales_plan_prices')->where('plan_id', $plan->id)
            ->where('status', 'active')->first();

        return $this->quoteFromPrice($buyerId, $plan, $durationDays, $trafficGb, $price);
    }

    /**
     * Fresh, buyer-authorized catalog discovery only. No caller-supplied plan or
     * price records; checkout must still use handle() to revalidate its selection.
     *
     * @return list<array{plan:PlanSummary,quote:PlanPriceQuote}>
     */
    public function forCatalog(int $buyerId, string $mode): array
    {
        $reseller = $this->buyers->isReseller($buyerId);
        if (! in_array($mode, ['preset', 'builder'], true)) {
            throw ValidationException::withMessages(['mode' => 'Invalid catalog mode.']);
        }
        if ($mode === 'builder' && ! $reseller) {
            throw new AuthorizationException;
        }

        $plans = array_values(array_filter(
            $this->plans->handle($buyerId),
            static fn (PlanSummary $plan): bool => $mode === 'preset'
                ? $plan->mode === 'preset' && $plan->durationDays !== null
                : $plan->mode === 'builder' && $plan->audience === 'reseller',
        ));

        if ($plans === []) {
            return [];
        }

        $prices = DB::table('sales_plan_prices')
            ->whereIn('plan_id', array_map(static fn (PlanSummary $plan): int => $plan->id, $plans))
            ->where('status', 'active')->get()->keyBy('plan_id');

        $results = [];
        foreach ($plans as $plan) {
            $days = $mode === 'preset' ? $plan->durationDays : $plan->maxDays;
            if ($days === null) {
                continue;
            }

            $gb = $mode === 'preset' ? $plan->trafficGb : $plan->maxGb;

            try {
                $this->validateSelection($plan, $days, $gb);
                $quote = $this->quoteFromPrice(
                    $buyerId, $plan, $days, $gb, $prices->get($plan->id), $reseller,
                );
                $results[] = ['plan' => $plan, 'quote' => $quote];
            } catch (ValidationException) {
                // Inactive, stale or below-floor prices are not catalog offers.
                continue;
            }
        }

        return $results;
    }

    private function validateSelection(PlanSummary $plan, int $durationDays, ?int $trafficGb): void
    {
        if ($durationDays < $plan->minDays || $durationDays > $plan->maxDays
            || ($plan->mode === 'preset' && $durationDays !== $plan->durationDays)) {
            throw ValidationException::withMessages(['duration' => 'Duration is not available for this plan.']);
        }

        if ($plan->kind === 'time') {
            if ($trafficGb !== null) {
                throw ValidationException::withMessages(['traffic' => 'Unlimited plans have no GB selection.']);
            }
        } elseif ($trafficGb === null || $trafficGb < (int) $plan->minGb
            || $trafficGb > (int) $plan->maxGb
            || ($plan->mode === 'preset' && $trafficGb !== $plan->trafficGb)) {
            throw ValidationException::withMessages(['traffic' => 'Traffic is not available for this plan.']);
        }
    }

    private function quoteFromPrice(
        int $buyerId,
        PlanSummary $plan,
        int $durationDays,
        ?int $trafficGb,
        ?object $price,
        ?bool $reseller = null,
    ): PlanPriceQuote {
        if ($price === null || (int) $price->configured_plan_revision !== $plan->revision) {
            throw ValidationException::withMessages(['pricing' => 'This plan has no current published price.']);
        }

        $discountPercent = ($reseller ?? $this->buyers->isReseller($buyerId)) ? (int) $price->reseller_discount_percent : 0;
        $amounts = PublishedPlanPriceAmounts::calculate(
            method: (string) $price->method,
            fixedRials: $price->fixed_price_rials === null ? null : (int) $price->fixed_price_rials,
            baseRials: (int) $price->base_price_rials,
            perGbRials: (int) $price->per_gb_rials,
            perDayRials: (int) $price->per_day_rials,
            durationDays: $durationDays,
            trafficGb: $trafficGb,
            discountPercent: $discountPercent,
            minimumTotalRials: (int) $price->minimum_total_rials,
        );

        return new PlanPriceQuote(
            buyerUserId: $buyerId,
            planId: $plan->id,
            planRevision: $plan->revision,
            pricingRevision: (int) $price->revision,
            planSlug: $plan->slug,
            planName: $plan->name,
            kind: $plan->kind,
            mode: $plan->mode,
            durationDays: $durationDays,
            trafficGb: $trafficGb,
            pricingMethod: (string) $price->method,
            publicPriceRials: $amounts['public'],
            discountPercent: $discountPercent,
            discountRials: $amounts['discount'],
            totalPriceRials: $amounts['total'],
        );
    }
}
