<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Creates a numeric reference for an Admin receipt review.
 * It is a tracking value, not evidence that a bank transfer occurred.
 */
final readonly class GeneratePaymentReference
{
    public function handle(): string
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $reference = (string) random_int(1, 9);
            for ($digit = 1; $digit < 20; $digit++) {
                $reference .= (string) random_int(0, 9);
            }

            if (! $this->exists($reference)) {
                return $reference;
            }
        }

        throw new RuntimeException('Unable to generate a unique payment reference.');
    }

    private function exists(string $reference): bool
    {
        return DB::table('billing_bank_reference_claims')->where('payment_reference', $reference)->exists()
            || DB::table('billing_verified_receipts')->where('payment_reference', $reference)->exists()
            || DB::table('billing_topups')->where('payment_reference', $reference)->exists()
            || DB::table('sales_bank_settlements')->where('payment_reference', $reference)->exists();
    }
}
