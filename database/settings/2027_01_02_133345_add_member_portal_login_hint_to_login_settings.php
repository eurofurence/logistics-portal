<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('login.member_portal_login_hint', true);
    }

    public function down(): void
    {
        $this->migrator->delete('login.member_portal_login_hint');
    }
};
