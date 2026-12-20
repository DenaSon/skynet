<?php

declare(strict_types=1);

use App\Settings\OfficialChannelSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('official_channel.channel', []);
    }

    public function down(): void
    {
        $settings = app(OfficialChannelSettings::class);
        $settings->refresh();

        if ($settings->channel !== []) {
            throw new RuntimeException('Disconnect the official channel before rolling back its settings.');
        }

        $this->migrator->delete('official_channel.channel');
    }
};
