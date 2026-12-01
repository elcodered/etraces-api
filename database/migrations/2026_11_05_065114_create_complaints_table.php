<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('complaints', function (Blueprint $table): void {
            $table->id();
            $table->string('reference', 50)->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('submission_key');
            $table->string('first_name', 100);
            $table->string('middle_name', 100)->nullable();
            $table->string('last_name', 100);
            $table->string('address', 1000);
            $table->date('date_of_birth');
            $table->string('sex', 30);
            $table->string('contact_number', 40);
            $table->string('email');
            $table->string('respondent_details', 1000);
            $table->date('incident_date');
            $table->string('incident_time', 100);
            $table->string('incident_location', 1000);
            $table->text('narrative');
            $table->text('relief_prayed');
            $table->text('evidence_link')->nullable();
            $table->json('photos');
            $table->timestamp('consented_at');
            $table->string('consent_version', 50);
            $table->string('status', 30)->default('pending');
            $table->text('review_notes')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'submission_key']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('complaints');
    }
};
