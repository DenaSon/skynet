<?php

namespace App\Interfaces\Telegram\Support;

use App\Interfaces\Telegram\Processing\TelegramBotContext;
use Illuminate\Support\Facades\Cache;

final class PendingBuilderSelection
{
    public function remember(int $buyerId, int $planId, int $page, string $step = 'volume', ?int $volumeGb = null, ?int $durationDays = null): void
    {
        Cache::put($this->key($buyerId), [
            'plan_id' => $planId,
            'page' => $page,
            'step' => $step,
            'volume_gb' => $volumeGb,
            'duration_days' => $durationDays,
        ], now()->addMinutes(10));
    }

    /** @return array{plan_id:int,page:int,step:'volume'|'days'|'legacy'|'edit_volume'|'edit_days',volume_gb:int|null,duration_days:int|null}|null */
    public function peek(int $buyerId): ?array
    {
        $value = Cache::get($this->key($buyerId));

        if (! is_array($value) || ! is_int($value['plan_id'] ?? null)
            || ! is_int($value['page'] ?? null)) {
            return null;
        }

        // Accept pre-deploy drafts for their remaining TTL (old "GB | days" input).
        $step = $value['step'] ?? 'legacy';
        $volume = $value['volume_gb'] ?? null;
        $duration = $value['duration_days'] ?? null;
        if (! in_array($step, ['volume', 'days', 'legacy', 'edit_volume', 'edit_days'], true)
            || ($volume !== null && ! is_int($volume))
            || ($duration !== null && ! is_int($duration))
            || (in_array($step, ['edit_volume', 'edit_days'], true) && ($duration === null || $duration <= 0))) {
            return null;
        }

        return [
            'plan_id' => $value['plan_id'],
            'page' => $value['page'],
            'step' => $step,
            'volume_gb' => $volume,
            'duration_days' => $duration,
        ];
    }

    public function forget(int $buyerId): void
    {
        Cache::forget($this->key($buyerId));
    }

    private function key(int $buyerId): string
    {
        return TelegramBotContext::current()->cacheKey('telegram:builder:selection:'.$buyerId);
    }
}
