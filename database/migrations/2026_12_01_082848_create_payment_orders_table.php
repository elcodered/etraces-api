<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('reference')->nullable()->unique();
            $table->uuid('submission_key');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('franchise_application_id')->nullable()->constrained()->nullOnDelete();
            $table->string('application_reference', 120);
            $table->string('kind', 40);
            $table->unsignedInteger('matrix_quantity');
            $table->unsignedInteger('verification_quantity')->default(1);
            $table->string('cooperative_name');
            $table->string('representative_name');
            $table->string('official_email');
            $table->string('issuance_status', 30)->default('requested');
            $table->string('receipt_status', 30)->default('none');
            $table->json('supporting_documents');
            $table->json('receipt_versions')->nullable();
            $table->json('history');
            $table->unsignedInteger('version')->default(0);
            $table->text('request_notes')->nullable();
            $table->text('correction_notes')->nullable();
            $table->string('order_number')->nullable()->unique();
            $table->json('fee_lines')->nullable();
            $table->unsignedBigInteger('total_cents')->nullable();
            $table->text('fee_basis')->nullable();
            $table->text('payment_instructions')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('issuer_name')->nullable();
            $table->timestamp('documents_approved_at')->nullable();
            $table->string('documents_approved_by')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('receipt_submitted_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('verifier_name')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'submission_key']);
            $table->index(['issuance_status', 'receipt_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_orders');
    }
};
