<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('franchise_applications', function (Blueprint $table): void {
            $table->string('application_type')->default('new');
            $table->string('operation', 20)->nullable();
            $table->string('franchise_number', 100)->nullable();
            $table->text('reason')->nullable();
        });
        Schema::table('franchise_units', function (Blueprint $table): void {
            $table->json('replacement')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('franchise_units', function (Blueprint $table): void {
            $table->dropColumn('replacement');
        });
        Schema::table('franchise_applications', function (Blueprint $table): void {
            $table->dropColumn(['application_type', 'operation', 'franchise_number', 'reason']);
        });
    }
};
