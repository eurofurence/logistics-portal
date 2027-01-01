<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('security.failed_login_lockout_threshold', 4);
    }

    public function down(): void
    {
        $this->migrator->delete('security.failed_login_lockout_threshold');
    }
};
