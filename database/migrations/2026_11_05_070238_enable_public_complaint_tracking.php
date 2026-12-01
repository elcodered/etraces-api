<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('complaints', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->unique('submission_key');
        });
        Schema::create('complaint_actions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('complaint_id')->constrained()->restrictOnDelete();
            $table->string('status', 30);
            $table->text('notes');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');
        });
        DB::table('complaints')->orderBy('id')->each(function (object $complaint): void {
            DB::table('complaint_actions')->insert([
                'complaint_id' => $complaint->id, 'status' => 'pending',
                'notes' => 'Complaint received by CTTMD-PACD.', 'created_at' => $complaint->created_at,
            ]);
            if ($complaint->status !== 'pending' || $complaint->review_notes) {
                DB::table('complaint_actions')->insert([
                    'complaint_id' => $complaint->id, 'status' => $complaint->status,
                    'notes' => $complaint->review_notes ?: 'Complaint status updated.',
                    'recorded_by' => $complaint->reviewed_by, 'created_at' => $complaint->updated_at,
                ]);
            }
        });
    }

    public function down(): void
    {
        if (DB::table('complaints')->whereNull('user_id')->exists()) {
            throw new RuntimeException('Guest complaints exist. Preserve them before reverting public complaint tracking.');
        }
        Schema::dropIfExists('complaint_actions');
        Schema::table('complaints', function (Blueprint $table): void {
            $table->dropUnique(['submission_key']);
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};
