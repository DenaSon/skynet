<?php

declare(strict_types=1);

use App\Settings\TrafficAddonSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('traffic_addon.per_gb_toman', 0);
    }

    public function down(): void
    {
        if (TrafficAddonSettings::current()->per_gb_toman !== 0) {
            throw new RuntimeException('Do not discard the configured traffic add-on rate.');
        }

        $this->migrator->delete('traffic_addon.per_gb_toman');
    }
};
