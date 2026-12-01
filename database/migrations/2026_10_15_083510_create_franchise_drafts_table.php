<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('franchise_drafts', function (Blueprint $table): void {
            $table->uuid('uuid')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('application_type', 30);
            $table->json('payload');
            $table->timestamps();
            $table->unique(['user_id', 'application_type']);
        });
        Schema::table('franchise_documents', function (Blueprint $table): void {
            $table->foreignUuid('draft_uuid')->nullable()->constrained('franchise_drafts', 'uuid')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('franchise_documents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('draft_uuid');
        });
        Schema::dropIfExists('franchise_drafts');
    }
};
