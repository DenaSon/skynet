<?php

declare(strict_types=1);

use App\Modules\Identity\Application\SimulateCrmCampaignSchedule;

it('projects sample eligibility at the proposed time, honors the cooldown boundary, and stops', function (): void {
    $simulation = new SimulateCrmCampaignSchedule;
    $history = [null, 0, 47, 48, 72];

    expect($simulation->evaluate(0, 3, false, $history))->toBe(['state' => 'due', 'eligible' => 2, 'coolingDown' => 3])
        ->and($simulation->evaluate(24, 3, false, $history))->toBe(['state' => 'not_due', 'eligible' => 3, 'coolingDown' => 2])
        ->and($simulation->evaluate(24, 3, true, $history))->toBe(['state' => 'stopped', 'eligible' => 0, 'coolingDown' => 0])
        ->and($simulation->evaluate(0, 1, false, []))->toBe(['state' => 'due', 'eligible' => 0, 'coolingDown' => 0]);
});
