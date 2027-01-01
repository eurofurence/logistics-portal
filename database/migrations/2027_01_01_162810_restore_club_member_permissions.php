<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach ([
            'view-any',
            'view',
            'create',
            'update',
            'delete',
            'restore',
            'send-email',
            'manage-files',
            'send-portal-invitation',
            'view-history',
        ] as $ability) {
            Permission::query()->firstOrCreate([
                'name' => $ability.'-ClubMember',
                'guard_name' => 'web',
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Preserve role and user grants on rollback.
     */
    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
