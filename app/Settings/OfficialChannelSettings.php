<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

final class OfficialChannelSettings extends Settings
{
    /** @var array{id:int,username:string}|array{} */
    public array $channel = [];

    public static function group(): string
    {
        return 'official_channel';
    }
}
