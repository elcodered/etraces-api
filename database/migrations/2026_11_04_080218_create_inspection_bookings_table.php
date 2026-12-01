<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inspection_appointment_slots', function (Blueprint $table): void {
            $table->id();
            $table->date('date');
            $table->string('time', 5);
            $table->unique(['date', 'time']);
        });
        Schema::create('inspection_bookings', function (Blueprint $table): void {
            $table->id();
            $table->uuid('reference')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('submission_key');
            $table->string('purpose', 30);
            $table->string('route_code', 160);
            $table->string('route_name', 500);
            $table->string('requesting_party', 160);
            $table->string('registered_owner', 160);
            $table->string('driver_name', 160);
            $table->string('contact_number', 40);
            $table->string('plate_number', 50)->nullable();
            $table->string('engine_number', 100)->nullable();
            $table->string('chassis_number', 100)->nullable();
            $table->date('requested_date');
            $table->string('appointment_time', 5)->nullable();
            $table->string('status', 20)->default('requested');
            $table->json('documents');
            $table->timestamp('consented_at');
            $table->string('consent_version', 50);
            $table->text('review_notes')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'submission_key']);
            $table->index(['requested_date', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inspection_bookings');
        Schema::dropIfExists('inspection_appointment_slots');
    }
};
