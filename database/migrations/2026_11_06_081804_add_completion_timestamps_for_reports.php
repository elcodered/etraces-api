<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['franchise_applications', 'inspection_bookings'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->timestamp('completed_at')->nullable();
            });
        }
        DB::table('franchise_applications')->where('status', 'approved')->orderBy('id')->each(function (object $application): void {
            $completed = DB::table('franchise_events')->where('franchise_application_id', $application->id)
                ->where(fn ($query) => $query->where('processing_stage', 'complied')->orWhere('action', 'Status changed to approved'))->max('created_at');
            DB::table('franchise_applications')->where('id', $application->id)->update(['completed_at' => $completed ?? $application->reviewed_at]);
        });
    }

    public function down(): void
    {
        foreach (['franchise_applications', 'inspection_bookings'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('completed_at');
            });
        }
    }
};
