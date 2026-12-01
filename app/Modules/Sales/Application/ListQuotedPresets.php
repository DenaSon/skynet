<?php

declare(strict_types=1);

namespace App\Modules\Sales\Application;

use Illuminate\Validation\ValidationException;

/**
 * Buyer-authorized read-only preset discovery using canonical Sales pricing.
 *
 * In particular, active catalog status alone does not imply a published and
 * currently usable tariff. Builders are reserved for the separate B1.6 flow.
 */
final readonly class ListQuotedPresets
{
    public function __construct(private CalculatePlanQuote $quotes) {}

    /** @return list<QuotedPreset> */
    public function handle(int $buyerId): array
    {
        $results = array_map(
            static fn (array $entry): QuotedPreset => new QuotedPreset($entry['plan'], $entry['quote']),
            $this->quotes->forCatalog($buyerId, 'preset'),
        );

        // Sort actual buyer prices before either presenter paginates. Equal
        // prices keep the existing catalog priority through PHP's stable sort.
        usort($results, static fn (QuotedPreset $a, QuotedPreset $b): int => $a->quote->totalPriceRials <=> $b->quote->totalPriceRials);

        return $results;
    }

    public function find(int $buyerId, int $planId): QuotedPreset
    {
        try {
            $entry = $this->quotes->forPreview($buyerId, $planId, 'preset');

            return new QuotedPreset($entry['plan'], $entry['quote']);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['plan' => 'This plan is unavailable for preview.']);
        }
    }
}
