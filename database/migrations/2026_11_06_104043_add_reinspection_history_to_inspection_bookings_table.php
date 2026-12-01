<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inspection_bookings', function (Blueprint $table): void {
            $table->json('reinspection_history')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('inspection_bookings', function (Blueprint $table): void {
            $table->dropColumn('reinspection_history');
        });
    }
};
