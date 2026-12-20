<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

final class OfficialChannelSettings extends Settings
{
    public array $channel = [];

    public static function group(): string
    {
        return 'official_channel';
    }
}
