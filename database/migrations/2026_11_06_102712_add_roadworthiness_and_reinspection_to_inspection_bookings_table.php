<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inspection_bookings', function (Blueprint $table): void {
            $table->json('roadworthiness_certificate')->nullable();
            $table->foreignId('reinspection_of')->nullable()->unique()->constrained('inspection_bookings')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('inspection_bookings', function (Blueprint $table): void {
            $table->dropForeign(['reinspection_of']);
            $table->dropColumn(['roadworthiness_certificate', 'reinspection_of']);
        });
    }
};
