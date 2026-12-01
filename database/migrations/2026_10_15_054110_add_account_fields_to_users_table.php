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
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('client')->index();
            $table->string('status', 20)->default('pending')->index();
            $table->string('cooperative_name')->nullable();
            $table->string('registration_number')->nullable();
            $table->string('contact_number', 40)->nullable();
            $table->string('representative_id_path')->nullable();
            $table->string('cooperative_document_path')->nullable();
            $table->text('review_notes')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['role', 'status', 'cooperative_name', 'registration_number', 'contact_number', 'representative_id_path', 'cooperative_document_path', 'review_notes', 'reviewed_at']);
        });
    }
};
