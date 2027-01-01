<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('sso_identities', function (Blueprint $table): void {
            $table->text('profile')->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->text('profile_image_url')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('profile_image_url');
        });

        Schema::table('sso_identities', function (Blueprint $table): void {
            $table->dropColumn('profile');
        });
    }
};
