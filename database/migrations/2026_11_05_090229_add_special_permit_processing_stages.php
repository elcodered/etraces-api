<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('franchise_applications', function (Blueprint $table): void {
            $table->string('processing_stage', 40)->default('submitted');
            $table->foreignId('evaluator_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('processing_updated_at')->nullable();
        });
        Schema::table('franchise_events', function (Blueprint $table): void {
            $table->string('processing_stage', 40)->nullable();
        });
        DB::table('franchise_applications')->where('application_type', 'special_permit')->orderBy('id')->each(function (object $application): void {
            $stage = match ($application->status) {
                'approved' => 'complied', 'in_review', 'revision' => 'evaluating', default => 'submitted',
            };
            DB::table('franchise_applications')->where('id', $application->id)->update([
                'processing_stage' => $stage, 'processing_updated_at' => $stage === 'submitted' ? $application->created_at : $application->updated_at,
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('franchise_events', function (Blueprint $table): void {
            $table->dropColumn('processing_stage');
        });
        Schema::table('franchise_applications', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('evaluator_id');
            $table->dropColumn(['processing_stage', 'processing_updated_at']);
        });
    }
};
