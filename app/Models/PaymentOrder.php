<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PaymentOrder extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return ['supporting_documents' => 'array', 'receipt_versions' => 'array', 'fee_lines' => 'array', 'history' => 'array',
            'documents_approved_at' => 'datetime', 'matrix_quantity' => 'integer', 'verification_quantity' => 'integer', 'issued_at' => 'datetime', 'verified_at' => 'datetime', 'receipt_submitted_at' => 'datetime', 'version' => 'integer', 'total_cents' => 'integer'];
    }
}
