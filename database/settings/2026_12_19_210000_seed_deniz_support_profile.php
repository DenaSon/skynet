<?php

declare(strict_types=1);

use App\Settings\DenizSupportProfileSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('deniz_support_profile.model', '');
        $this->migrator->add('deniz_support_profile.guidance', '');
    }

    public function down(): void
    {
        $settings = app(DenizSupportProfileSettings::class);
        $settings->refresh();
        if ($settings->model !== '' || $settings->guidance !== '') {
            throw new RuntimeException('Restore Deniz support defaults before rolling back its settings.');
        }

        $this->migrator->delete('deniz_support_profile.model');
        $this->migrator->delete('deniz_support_profile.guidance');
    }
};
