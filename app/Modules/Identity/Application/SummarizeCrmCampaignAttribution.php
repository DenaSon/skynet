<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

/**
 * @phpstan-type SampleRecipient array{state:'delivered'|'queued'|'failed'|'unknown',sentAt:int|null,clicks:list<int>,settlements:list<int>}
 * @phpstan-type SampleReport array{total:int,delivered:int,queued:int,failed:int,unknown:int,clicked:int,converted:int}
 */
final class SummarizeCrmCampaignAttribution
{
    public const WINDOW_DAYS = 7;

    /** @return SampleReport */
    public function sample(): array
    {
        return $this->summarize([
            ['state' => 'delivered', 'sentAt' => 100, 'clicks' => [120, 110], 'settlements' => [105, 150, 160]],
            ['state' => 'delivered', 'sentAt' => 100, 'clicks' => [130], 'settlements' => [100 + self::WINDOW_DAYS * 86400 + 1]],
            ['state' => 'delivered', 'sentAt' => 100, 'clicks' => [], 'settlements' => [150]],
            ['state' => 'failed', 'sentAt' => null, 'clicks' => [130], 'settlements' => [150]],
            ['state' => 'queued', 'sentAt' => null, 'clicks' => [], 'settlements' => []],
            ['state' => 'unknown', 'sentAt' => null, 'clicks' => [], 'settlements' => []],
        ]);
    }

    /**
     * Synthetic input only: one row per sample recipient for one sample campaign.
     * Times are integer seconds. Settlements represent already validated purchases.
     *
     * @param  list<SampleRecipient>  $recipients
     * @return SampleReport
     */
    public function summarize(array $recipients): array
    {
        $totals = ['total' => count($recipients), 'delivered' => 0, 'queued' => 0, 'failed' => 0, 'unknown' => 0, 'clicked' => 0, 'converted' => 0];

        foreach ($recipients as $recipient) {
            $totals[$recipient['state']]++;
            $sentAt = $recipient['sentAt'];
            if ($recipient['state'] !== 'delivered' || $sentAt === null) {
                continue;
            }

            $until = $sentAt + self::WINDOW_DAYS * 86400;
            $firstClick = null;
            foreach ($recipient['clicks'] as $timestamp) {
                if ($timestamp >= $sentAt && $timestamp <= $until && ($firstClick === null || $timestamp < $firstClick)) {
                    $firstClick = $timestamp;
                }
            }

            if ($firstClick === null) {
                continue;
            }
            $totals['clicked']++;

            foreach ($recipient['settlements'] as $timestamp) {
                if ($timestamp >= $firstClick && $timestamp <= $until) {
                    $totals['converted']++;

                    break;
                }
            }
        }

        return $totals;
    }
}
