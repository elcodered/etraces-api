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
        Schema::table('route_planning_scenarios', function (Blueprint $table) {
            $table->json('public_snapshot')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('route_planning_scenarios', function (Blueprint $table) {
            $table->dropColumn('public_snapshot');
        });
    }
};
