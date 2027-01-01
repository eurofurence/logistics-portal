<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        if (! $this->migrator->exists('general.system_currency')) {
            $this->migrator->add('general.system_currency', 'EUR');
        }

        if (! $this->migrator->exists('features.foreign_currency_bills')) {
            $this->migrator->add('features.foreign_currency_bills', true);
        }
    }

    public function down(): void
    {
        $this->migrator->delete('features.foreign_currency_bills');
        $this->migrator->delete('general.system_currency');
    }
};
