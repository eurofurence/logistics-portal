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
        Schema::table('order_calculation_entries', function (Blueprint $table): void {
            $table->char('currency', 3)->default('EUR');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('order_calculation_entries', function (Blueprint $table): void {
            $table->dropColumn('currency');
        });
    }
};
