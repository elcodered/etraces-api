<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('complaints', function (Blueprint $table): void {
            $table->string('identity_document_path')->nullable();
            $table->string('identity_document_name')->nullable();
        });
        Schema::create('complaint_identity_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('complaint_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->text('notes')->nullable();
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('complaint_identity_reviews');
        Schema::table('complaints', function (Blueprint $table): void {
            $table->dropColumn(['identity_document_path', 'identity_document_name']);
        });
    }
};
