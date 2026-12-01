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
        Schema::table('inspection_bookings', function (Blueprint $table) {
            $table->string('body_number', 50)->nullable();
            $table->string('operator', 255)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('contact_email')->nullable();
            $table->string('confirmation_code', 8)->nullable()->unique();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inspection_bookings', function (Blueprint $table) {
            $table->dropUnique(['confirmation_code']);
            $table->dropColumn(['body_number', 'operator', 'address', 'contact_email', 'confirmation_code']);
        });
    }
};
