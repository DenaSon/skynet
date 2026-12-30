<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application;

/** Read-only quote; not payable or a frozen provider mutation target. */
final readonly class TrafficAddonQuote
{
    public function __construct(
        public int $buyerUserId,
        public int $sourceOrderId,
        public int $planId,
        public int $planRevision,
        public int $pricingRevision,
        public int $trafficGb,
        public int $perGbRials,
        public int $publicPriceRials,
        public int $discountPercent,
        public int $discountRials,
        public int $totalPriceRials,
        public int $currentLimitBytes,
        public int $usedBytes,
        public string $expireAt,
    ) {}
}
