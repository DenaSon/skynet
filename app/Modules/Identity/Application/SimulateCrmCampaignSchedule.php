<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

final class SimulateCrmCampaignSchedule
{
    /** @return array{state:'due'|'not_due'|'stopped',eligible:int,coolingDown:int} */
    public function sample(int $delayHours, int $cooldownDays, bool $stopped): array
    {
        return $this->evaluate($delayHours, $cooldownDays, $stopped, [null, 12, 48, 192]);
    }

    /**
     * Synthetic input only. Each row is the age in hours of a sample recipient's
     * last campaign at the simulation anchor, or null if they have no history.
     * Counts for a future run are projections at its proposed time, not now.
     *
     * @param  list<int|null>  $lastCampaignAgeHours
     * @return array{state:'due'|'not_due'|'stopped',eligible:int,coolingDown:int}
     */
    public function evaluate(int $delayHours, int $cooldownDays, bool $stopped, array $lastCampaignAgeHours): array
    {
        if ($stopped) {
            return ['state' => 'stopped', 'eligible' => 0, 'coolingDown' => 0];
        }

        $coolingDown = 0;
        foreach ($lastCampaignAgeHours as $age) {
            if ($age !== null && $age + $delayHours < $cooldownDays * 24) {
                $coolingDown++;
            }
        }

        return [
            'state' => $delayHours > 0 ? 'not_due' : 'due',
            'eligible' => count($lastCampaignAgeHours) - $coolingDown,
            'coolingDown' => $coolingDown,
        ];
    }
}
