<?php

namespace App\Http\Resources;

use App\Services\PaymentOrderService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $documentUrl = '/api/payment-orders/'.$this->reference.'/documents/';
        $files = fn (array $file): array => collect($file)->except(['path'])->all();

        return [
            'reference' => $this->reference, 'application_id' => $this->franchise_application_id, 'application_reference' => $this->application_reference,
            'matrix_quantity' => $this->matrix_quantity, 'verification_quantity' => $this->verification_quantity,
            'quoted_fee_lines' => PaymentOrderService::feeLines($this->kind, $this->matrix_quantity, $this->verification_quantity),
            'verification_per_unit' => (bool) config('payment_orders.verification_per_unit'),
            'documents_approved_at' => $this->documents_approved_at?->toIso8601String(), 'documents_approved_by' => $this->documents_approved_by,
            'kind' => $this->kind, 'kind_label' => PaymentOrderService::KINDS[$this->kind],
            'cooperative_name' => $this->cooperative_name, 'representative_name' => $this->representative_name, 'official_email' => $this->official_email,
            'issuance_status' => $this->issuance_status, 'receipt_status' => $this->receipt_status, 'version' => $this->version,
            'request_notes' => $this->request_notes, 'correction_notes' => $this->correction_notes,
            'documents' => array_map(fn (array $file): array => [...$files($file), 'url' => $documentUrl.$file['id']], $this->supporting_documents ?? []),
            'receipts' => array_map(fn (array $file): array => [...$files($file), 'url' => $documentUrl.$file['id']], $this->receipt_versions ?? []),
            'order_number' => $this->order_number, 'fee_lines' => $this->fee_lines ?? [], 'total_cents' => $this->total_cents,
            'fee_basis' => $this->fee_basis, 'payment_instructions' => $this->payment_instructions,
            'issued_by' => $this->issuer_name, 'issued_at' => $this->issued_at?->toIso8601String(),
            'receipt_submitted_at' => $this->receipt_submitted_at?->toIso8601String(), 'verified_by' => $this->verifier_name, 'verified_at' => $this->verified_at?->toIso8601String(),
            'print_url' => $this->issued_at ? '/api/payment-orders/'.$this->reference.'/print' : null,
            'download_url' => $this->issued_at ? '/api/payment-orders/'.$this->reference.'/print?download=1' : null,
            'history' => $this->history ?? [], 'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
