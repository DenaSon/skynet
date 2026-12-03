<?php

declare(strict_types=1);

use App\Modules\Identity\Application\SummarizeCrmCampaignAttribution;

it('counts unique sample clickers and only valid post-click settlements in the delivery window', function (): void {
    $sent = 100;
    $until = $sent + SummarizeCrmCampaignAttribution::WINDOW_DAYS * 86400;

    expect((new SummarizeCrmCampaignAttribution)->summarize([
        ['state' => 'delivered', 'sentAt' => $sent, 'clicks' => [140, 110, 110], 'settlements' => [120, 120]],
        ['state' => 'delivered', 'sentAt' => $sent, 'clicks' => [$until], 'settlements' => [$until, $until]],
        ['state' => 'delivered', 'sentAt' => $sent, 'clicks' => [99, $until + 1], 'settlements' => [120]],
        ['state' => 'delivered', 'sentAt' => $sent, 'clicks' => [120], 'settlements' => [119, $until + 1]],
        ['state' => 'delivered', 'sentAt' => $sent, 'clicks' => [], 'settlements' => [200]],
        ['state' => 'failed', 'sentAt' => $sent, 'clicks' => [120], 'settlements' => [130]],
    ]))->toBe(['total' => 6, 'delivered' => 5, 'queued' => 0, 'failed' => 1, 'unknown' => 0, 'clicked' => 3, 'converted' => 2]);
});
