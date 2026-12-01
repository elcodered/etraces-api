<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('account_audit_trail')->nullable();
            $table->json('account_document_reviews')->nullable();
        });

        DB::table('users')->whereNotNull('reviewed_at')->orderBy('id')->chunkById(100, function ($users): void {
            $reviewers = DB::table('users')->whereIn('id', $users->pluck('reviewed_by')->filter())->pluck('name', 'id');
            foreach ($users as $user) {
                DB::table('users')->where('id', $user->id)->update(['account_audit_trail' => json_encode([[
                    'id' => (string) Str::uuid(), 'action' => 'legacy_review',
                    'actor_id' => $user->reviewed_by, 'actor' => $reviewers[$user->reviewed_by] ?? 'Reviewer not recorded',
                    'at' => Carbon::parse($user->reviewed_at)->toIso8601String(),
                    'previous_status' => null, 'new_status' => $user->status,
                    'reason' => $user->review_notes ?: 'No reason was recorded for this earlier review.',
                ]], JSON_THROW_ON_ERROR)]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['account_audit_trail', 'account_document_reviews']);
        });
    }
};
