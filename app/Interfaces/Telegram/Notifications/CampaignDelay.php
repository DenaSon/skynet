<?php

declare(strict_types=1);

namespace App\Interfaces\Telegram\Notifications;

use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class CampaignDelay extends RuntimeException
{
    private const PAUSE = 'crm:campaigns:pause';

    public function __construct(public readonly int $seconds, public readonly bool $rejected = false)
    {
        parent::__construct('Campaign delivery deferred.');
    }

    // Shared rolling second across workers, including overdue and recovered jobs.
    public static function reserve(): void
    {
        $reserved = Cache::lock('crm:campaigns:gate', 5)->get(static function (): bool {
            $now = now()->getTimestampMs();
            $pause = (int) Cache::get(self::PAUSE, 0) - now()->timestamp;
            if ($pause > 0) {
                throw new self($pause);
            }
            $hits = array_filter(Cache::get('crm:campaigns:hits', []), static fn (int $at): bool => $at > $now - 1000);
            if (count($hits) >= CrmCampaign::RATE) {
                return false;
            }
            $hits[] = $now;

            return Cache::put('crm:campaigns:hits', array_values($hits), 3);
        });
        if (! $reserved) {
            throw new self(1);
        }
    }

    public static function pause(int $seconds): void
    {
        $seconds = max(1, $seconds) + 1;
        Cache::lock('crm:campaigns:gate', 5)->block(2, static function () use ($seconds): void {
            $until = max(now()->timestamp + $seconds, (int) Cache::get(self::PAUSE, 0));
            Cache::put(self::PAUSE, $until, $until - now()->timestamp);
        });

        throw new self($seconds, true);
    }
}
