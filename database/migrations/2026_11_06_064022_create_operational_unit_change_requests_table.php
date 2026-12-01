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
        Schema::create('operational_unit_change_requests', function (Blueprint $table) {
            $table->id();
            $table->string('route_code', 8);
            $table->foreign('route_code')->references('code')->on('franchise_routes')->restrictOnDelete();
            $table->unsignedBigInteger('unit_id');
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->string('action', 20);
            $table->json('before');
            $table->json('after')->nullable();
            $table->text('reason');
            $table->string('status', 20)->default('pending');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('review_notes')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->index(['unit_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('operational_unit_change_requests');
    }
};
