<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application;

use App\Modules\Identity\Application\ResolveSalesBuyer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Only reseller-scoped, active builder plans with a CURRENT published tariff
 * and at least one valid selectable price are discoverable. No money writes.
 */
final readonly class ListResellerBuilders
{
    public function __construct(
        private ResolveSalesBuyer $buyers,
        private CalculatePlanQuote $quotes,
    ) {}

    /** @return list<PlanSummary> */
    public function handle(int $buyerId): array
    {
        return array_map(
            static fn (array $entry): PlanSummary => $entry['plan'],
            $this->quotes->forCatalog($buyerId, 'builder'),
        );
    }

    public function find(int $buyerId, int $planId): PlanSummary
    {
        if (! $this->buyers->isReseller($buyerId)) {
            throw new AuthorizationException;
        }

        try {
            return $this->quotes->forPreview($buyerId, $planId, 'builder')['plan'];
        } catch (ValidationException) {
            throw ValidationException::withMessages(['plan' => 'Builder not available to this reseller.']);
        }
    }
}
