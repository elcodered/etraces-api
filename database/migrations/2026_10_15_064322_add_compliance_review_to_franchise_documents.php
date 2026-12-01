<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('franchise_documents', function (Blueprint $table): void {
            $table->string('review_status', 20)->default('pending');
            $table->text('notice')->nullable();
            $table->text('client_response')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->json('response_history')->nullable();
        });
        DB::table('franchise_documents')->whereNotNull('reviewed_at')->update(['review_status' => 'reviewed']);
    }

    public function down(): void
    {
        Schema::table('franchise_documents', function (Blueprint $table): void {
            $table->dropColumn(['review_status', 'notice', 'client_response', 'responded_at', 'response_history']);
        });
    }
};
