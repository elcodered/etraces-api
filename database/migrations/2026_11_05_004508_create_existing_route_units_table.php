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
        Schema::create('existing_route_units', function (Blueprint $table) {
            $table->id();
            $table->string('route_code', 8);
            $table->foreign('route_code')->references('code')->on('franchise_routes')->restrictOnDelete();
            $table->string('plate', 100)->unique();
            $table->string('body', 100);
            $table->string('mv', 100)->unique();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('updated_by')->constrained('users')->restrictOnDelete();
            $table->unique(['route_code', 'body']);
            $table->timestamps();
        });
        Schema::create('existing_route_unit_events', function (Blueprint $table): void {
            $table->id();
            $table->string('route_code', 8);
            $table->foreign('route_code')->references('code')->on('franchise_routes')->restrictOnDelete();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 30);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamp('created_at');
            $table->index(['route_code', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('existing_route_unit_events');
        Schema::dropIfExists('existing_route_units');
    }
};
