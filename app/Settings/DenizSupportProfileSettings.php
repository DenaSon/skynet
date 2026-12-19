<?php

declare(strict_types=1);

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/** Business-only preferences; empty values keep the approved defaults. */
final class DenizSupportProfileSettings extends Settings
{
    public string $model = '';

    public string $guidance = '';

    public static function group(): string
    {
        return 'deniz_support_profile';
    }
}
