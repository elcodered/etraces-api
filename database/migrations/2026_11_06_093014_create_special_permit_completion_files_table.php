<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('special_permit_completion_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('franchise_application_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type', 50);
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        $ids = DB::table('franchise_applications')->where('application_type', 'special_permit')->select('id');
        DB::table('franchise_events')->whereIn('franchise_application_id', $ids)->where('processing_stage', 'complied')->update(['processing_stage' => 'completed', 'action' => 'Completed', 'note' => config('special_permit.completion_message')]);
        DB::table('franchise_applications')->where('application_type', 'special_permit')->where('processing_stage', 'complied')->update(['processing_stage' => 'completed']);
    }

    public function down(): void
    {
        $ids = DB::table('franchise_applications')->where('application_type', 'special_permit')->select('id');
        DB::table('franchise_events')->whereIn('franchise_application_id', $ids)->where('processing_stage', 'completed')->update(['processing_stage' => 'complied', 'action' => 'Complied']);
        DB::table('franchise_applications')->where('application_type', 'special_permit')->where('processing_stage', 'completed')->update(['processing_stage' => 'complied']);
        Schema::dropIfExists('special_permit_completion_files');
    }
};
