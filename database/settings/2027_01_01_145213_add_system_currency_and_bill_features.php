<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('general.system_currency', 'EUR');
        $this->migrator->add('features.foreign_currency_bills', true);
    }

    public function down(): void
    {
        $this->migrator->delete('features.foreign_currency_bills');
        $this->migrator->delete('general.system_currency');
    }
};
