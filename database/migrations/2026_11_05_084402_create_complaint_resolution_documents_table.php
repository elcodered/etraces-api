<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('complaint_resolution_documents', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('complaint_id')->constrained()->restrictOnDelete();
            $table->uuid('upload_key');
            $table->unsignedTinyInteger('position');
            $table->string('kind', 20);
            $table->string('name');
            $table->string('path');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
            $table->unique(['complaint_id', 'upload_key', 'position'], 'complaint_resolution_upload_position_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('complaint_resolution_documents');
    }
};
