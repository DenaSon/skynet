<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

final class TrafficAddonSettings extends Settings
{
    public const MAX_RATE_TOMAN = 100_000_000;

    // Null means the settings migration has not run; zero disables quotations.
    public ?int $per_gb_toman = null;

    public static function group(): string
    {
        return 'traffic_addon';
    }

    public static function validRate(int $rate): bool
    {
        return $rate >= 0 && $rate <= self::MAX_RATE_TOMAN;
    }

    public static function current(): self
    {
        $settings = app(self::class);
        $settings->refresh();

        return $settings;
    }
}
