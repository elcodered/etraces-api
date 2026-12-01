<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (['in_review' => 'evaluating', 'referred' => 'investigating', 'resolved' => 'done'] as $old => $new) {
                foreach (['complaints', 'complaint_actions'] as $table) {
                    DB::table($table)->where('status', $old)->update(['status' => $new]);
                }
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            foreach (['evaluating' => 'in_review', 'investigating' => 'referred', 'report_preparation' => 'in_review', 'done' => 'resolved'] as $old => $new) {
                foreach (['complaints', 'complaint_actions'] as $table) {
                    DB::table($table)->where('status', $old)->update(['status' => $new]);
                }
            }
        });
    }
};
