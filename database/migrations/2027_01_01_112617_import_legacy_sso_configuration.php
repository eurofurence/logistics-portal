<?php

use App\Models\Permission;
use Database\Seeders\SsoProviderSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (new SsoProviderSeeder)->run();
        Permission::findOrCreate('manage-sso-providers', 'web');
    }

    /** Preserve current provider settings, account connections and permission grants. */
    public function down(): void {}
};
