<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('route_planning_scenarios', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->text('notes')->nullable();
            $table->json('routes');
            $table->unsignedTinyInteger('tolerance_m')->default(15);
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('route_planning_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('scenario_id')->constrained('route_planning_scenarios')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 30);
            $table->json('snapshot');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('route_planning_events');
        Schema::dropIfExists('route_planning_scenarios');
    }
};
