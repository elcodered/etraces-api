<?php

namespace Tests\Feature;

use App\Models\FranchiseApplication;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Services\PaymentOrderService as Orders;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentOrderTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function client(): User
    {
        return User::factory()->approved()->create(['cooperative_name' => 'Test Transport Cooperative']);
    }

    private function payload(array $overrides = []): array
    {
        return ['submission_key' => (string) Str::uuid(), 'kind' => 'special_permit', 'application_reference' => 'PAPER-SP-2026-01', 'matrix_quantity' => 3, 'documents' => [UploadedFile::fake()->image('support.png')], ...$overrides];
    }

    private function createOrder(User $client, array $overrides = []): PaymentOrder
    {
        $reference = $this->actingAs($client)->postJson('/api/payment-orders', $this->payload($overrides))->assertCreated()->json('order.reference');

        return PaymentOrder::where('reference', $reference)->firstOrFail();
    }

    private function issue(PaymentOrder $order, User $issuer): void
    {
        $this->actingAs($issuer)->patchJson('/api/payment-orders/'.$order->reference, [
            'action' => 'approve_and_issue', 'version' => $order->fresh()->version, 'reason' => 'All supporting documents verified.',
            'approved_document_ids' => array_column($order->fresh()->supporting_documents, 'id'),
        ])->assertOk();
    }

    private function submitReceipt(PaymentOrder $order, User $client, string $number = 'OR-001'): void
    {
        $this->actingAs($client)->postJson('/api/payment-orders/'.$order->reference.'/receipt', [
            'version' => $order->fresh()->version, 'receipt_number' => $number, 'paid_on' => now('Asia/Manila')->toDateString(),
            'amount' => number_format($order->fresh()->total_cents / 100, 2, '.', ''), 'receipt' => UploadedFile::fake()->image('receipt.png'),
        ])->assertOk()->assertJsonPath('order.receipt_status', 'submitted');
    }

    public function test_bulk_fee_formula_charges_first_matrix_100_additional_50_and_verification_50(): void
    {
        $this->assertSame(10000, array_sum(array_column(Orders::feeLines('special_permit', 1), 'amount_cents')));
        $this->assertSame(20000, array_sum(array_column(Orders::feeLines('provisional_authority', 3), 'amount_cents')));
        $this->assertSame(15000, array_sum(array_column(Orders::feeLines('mtop_registration', 3), 'amount_cents')));
        $this->assertSame(15000, array_sum(array_column(Orders::feeLines('mtop_renewal', 1), 'amount_cents')));
        $this->assertSame(1025, Orders::cents('10.25'));
        $this->assertSame(1050, Orders::cents('10.5'));
    }

    public function test_request_document_approval_issuance_receipt_and_verification_are_separate_and_audited(): void
    {
        $client = $this->client();
        $issuer = User::factory()->approved()->create(['role' => 'evaluator', 'name' => 'Jenita Issuer']);
        $order = $this->createOrder($client);
        $this->assertNull($order->issued_at);
        $this->getJson('/api/payment-orders/'.$order->reference.'/print')->assertUnprocessable();
        $this->issue($order, $issuer);
        $fresh = $order->fresh();
        $this->assertSame('issued', $fresh->issuance_status);
        $this->assertSame('none', $fresh->receipt_status);
        $this->assertSame(20000, $fresh->total_cents);
        $this->assertNotNull($fresh->documents_approved_at);
        $this->assertSame('Jenita Issuer', $fresh->documents_approved_by);
        $this->assertMatchesRegularExpression('/^OP-\d{4}-\d{6}$/', $fresh->order_number);
        $this->actingAs($client)->get('/api/payment-orders/'.$order->reference.'/print')->assertOk()->assertSee($fresh->order_number)->assertSee('200.00')->assertSee('PAPER-SP-2026-01');
        $this->get('/api/payment-orders/'.$order->reference.'/print?download=1')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="'.$fresh->order_number.'.html"');
        $this->submitReceipt($order, $client);
        $this->assertNull($order->fresh()->verified_at);
        $this->actingAs($issuer)->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'verify_payment', 'version' => $order->fresh()->version, 'reason' => 'Official receipt reconciled with Treasury records.'])->assertOk()->assertJsonPath('order.receipt_status', 'verified');
        $this->assertSame(['requested', 'documents_approved', 'issued', 'receipt_submitted', 'verify_payment'], array_column($order->fresh()->history, 'action'));
        $this->assertSame($client->id, $order->fresh()->history[0]['actor_id']);
        $this->assertSame($issuer->id, $order->fresh()->history[1]['actor_id']);
        $this->assertNotEmpty($order->fresh()->history[4]['at']);
    }

    public function test_only_owner_and_authorized_staff_can_read_private_documents_or_print_orders(): void
    {
        $client = $this->client();
        $order = $this->createOrder($client);
        $resource = $this->getJson('/api/payment-orders/'.$order->reference)->assertJsonMissingPath('order.documents.0.path')->json('order');
        $this->get($resource['documents'][0]['url'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($this->client())->getJson('/api/payment-orders/'.$order->reference)->assertForbidden();
        $this->get($resource['documents'][0]['url'])->assertForbidden();
        $this->getJson('/api/payment-orders')->assertJsonCount(0, 'orders');
        foreach (['inspector', 'pacd'] as $role) {
            $this->actingAs(User::factory()->approved()->create(['role' => $role]))->getJson('/api/payment-orders')->assertForbidden();
        }
        $this->actingAs($client)->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'approve_and_issue'])->assertForbidden();
        $this->issue($order, User::factory()->admin()->create());
        $this->actingAs($this->client())->get('/api/payment-orders/'.$order->reference.'/print')->assertForbidden();
    }

    public function test_all_current_documents_must_be_approved_and_fee_tampering_is_rejected(): void
    {
        $order = $this->createOrder($this->client());
        $this->actingAs(User::factory()->admin()->create());
        $base = ['action' => 'approve_and_issue', 'version' => $order->version, 'reason' => 'Reviewed'];
        $this->patchJson('/api/payment-orders/'.$order->reference, [...$base, 'approved_document_ids' => []])->assertUnprocessable();
        $this->patchJson('/api/payment-orders/'.$order->reference, [...$base, 'approved_document_ids' => [(string) Str::uuid()]])->assertUnprocessable();
        $this->patchJson('/api/payment-orders/'.$order->reference, [...$base, 'approved_document_ids' => array_column($order->supporting_documents, 'id'), 'total_cents' => 1])->assertUnprocessable();
        $this->assertNull($order->fresh()->order_number);
        $this->assertSame(1, $order->fresh()->version);
    }

    public function test_issuance_is_once_only_and_stale_approval_cannot_overwrite_an_order(): void
    {
        $order = $this->createOrder($this->client());
        $issuer = User::factory()->admin()->create();
        $this->issue($order, $issuer);
        $number = $order->fresh()->order_number;
        $this->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'approve_and_issue', 'version' => 1, 'reason' => 'Again', 'approved_document_ids' => array_column($order->supporting_documents, 'id')])->assertConflict();
        $this->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'approve_and_issue', 'version' => $order->fresh()->version, 'reason' => 'Again', 'approved_document_ids' => array_column($order->supporting_documents, 'id')])->assertUnprocessable();
        $this->assertSame($number, $order->fresh()->order_number);
        $this->assertSame(20000, $order->fresh()->total_cents);
    }

    public function test_request_retries_are_idempotent_and_owning_the_application_is_required(): void
    {
        $client = $this->client();
        $payload = $this->payload();
        $first = $this->actingAs($client)->postJson('/api/payment-orders', $payload)->assertCreated();
        $this->postJson('/api/payment-orders', $payload)->assertCreated()->assertJsonPath('order.reference', $first->json('order.reference'));
        $this->assertDatabaseCount('payment_orders', 1);
        $this->postJson('/api/payment-orders', $this->payload())->assertConflict();
        $application = FranchiseApplication::factory()->create(['application_type' => 'special_permit']);
        $this->postJson('/api/payment-orders', $this->payload(['application_id' => $application->id]))->assertForbidden();
        $this->postJson('/api/payment-orders', $this->payload(['application_reference' => $application->reference]))->assertForbidden();
    }

    public function test_document_and_receipt_corrections_preserve_versions_and_require_review_again(): void
    {
        $client = $this->client();
        $order = $this->createOrder($client);
        $issuer = User::factory()->admin()->create();
        $firstDocument = $order->supporting_documents[0];
        $this->actingAs($issuer)->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'request_correction', 'version' => $order->version, 'reason' => 'Upload a readable application.'])->assertOk();
        $this->actingAs($client)->postJson('/api/payment-orders/'.$order->reference.'/documents', ['version' => $order->fresh()->version, 'reason' => 'Clearer copy attached.', 'documents' => [UploadedFile::fake()->image('clear.png')]])->assertOk();
        $this->assertCount(2, $order->fresh()->supporting_documents);
        $current = $order->fresh()->supporting_documents[1];
        $this->actingAs($issuer)->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'approve_and_issue', 'version' => $order->fresh()->version, 'reason' => 'Clear copy reviewed.', 'approved_document_ids' => [$current['id']]])->assertOk();
        Storage::disk('local')->assertExists($firstDocument['path']);
        $this->submitReceipt($order, $client);
        Storage::disk('local')->delete($order->fresh()->receipt_versions[0]['path']);
        $this->actingAs($issuer)->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'reject_receipt', 'version' => $order->fresh()->version, 'reason' => 'Please upload a readable receipt.'])->assertOk();
        $this->submitReceipt($order, $client, 'OR-002');
        $this->assertCount(2, $order->fresh()->receipt_versions);
        $this->assertSame('needs_correction', $order->fresh()->receipt_versions[0]['status']);
        $this->assertSame('submitted', $order->fresh()->receipt_versions[1]['status']);
    }

    public function test_receipt_submission_cannot_mark_paid_and_wrong_amounts_or_premature_uploads_fail(): void
    {
        $client = $this->client();
        $order = $this->createOrder($client);
        $receipt = ['version' => $order->version, 'receipt_number' => 'OR-X', 'paid_on' => now('Asia/Manila')->toDateString(), 'amount' => '200.00', 'receipt' => UploadedFile::fake()->image('receipt.png'), 'receipt_status' => 'verified'];
        $this->postJson('/api/payment-orders/'.$order->reference.'/receipt', $receipt)->assertUnprocessable();
        $this->issue($order, User::factory()->admin()->create());
        $this->actingAs($client)->postJson('/api/payment-orders/'.$order->reference.'/receipt', [...$receipt, 'version' => $order->fresh()->version, 'amount' => '199.99'])->assertUnprocessable();
        $this->submitReceipt($order, $client);
        $this->assertSame('submitted', $order->fresh()->receipt_status);
        $this->assertNull($order->fresh()->verified_at);
    }

    public function test_upload_validation_and_failed_saves_leave_no_orphan_files_or_partial_orders(): void
    {
        $client = $this->client();
        $this->actingAs($client)->postJson('/api/payment-orders', $this->payload(['documents' => []]))->assertUnprocessable();
        $this->postJson('/api/payment-orders', $this->payload(['documents' => [UploadedFile::fake()->create('bad.html', 1, 'text/html')]]))->assertUnprocessable();
        $this->postJson('/api/payment-orders', $this->payload(['matrix_quantity' => 0]))->assertUnprocessable();
        PaymentOrder::saving(function (PaymentOrder $order): void {
            if ($order->isDirty('reference')) {
                throw new \RuntimeException('Simulated failure.');
            }
        });
        try {
            $this->postJson('/api/payment-orders', $this->payload())->assertStatus(500);
            $this->assertDatabaseCount('payment_orders', 0);
            $this->assertSame([], Storage::disk('local')->allFiles());
        } finally {
            PaymentOrder::flushEventListeners();
        }
    }

    public function test_printable_order_escapes_submitted_text_and_contains_only_server_calculated_fees(): void
    {
        $client = $this->client();
        $order = $this->createOrder($client, ['kind' => 'mtop_registration', 'matrix_quantity' => 1]);
        $issuer = User::factory()->admin()->create();
        $this->actingAs($issuer)->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'approve_and_issue', 'version' => $order->version, 'reason' => 'Reviewed.', 'fee_basis' => '<script>alert(1)</script>', 'approved_document_ids' => array_column($order->supporting_documents, 'id')])->assertOk();
        $this->actingAs($client)->get('/api/payment-orders/'.$order->reference.'/print')->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)->assertSee('150.00');
    }

    public function test_failed_issuance_does_not_leave_documents_approved_or_expose_a_download(): void
    {
        $order = $this->createOrder($this->client());
        $issuer = User::factory()->approved()->create(['role' => 'evaluator']);
        PaymentOrder::saving(function (PaymentOrder $record): void {
            if ($record->isDirty('issued_at')) {
                throw new \RuntimeException('Simulated issuance failure.');
            }
        });
        try {
            $this->actingAs($issuer)->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'approve_and_issue', 'version' => $order->version, 'reason' => 'Checked.', 'approved_document_ids' => array_column($order->supporting_documents, 'id')])->assertStatus(500);
            $fresh = $order->fresh();
            $this->assertNull($fresh->documents_approved_at);
            $this->assertNull($fresh->order_number);
            $this->assertSame('requested', $fresh->issuance_status);
            $this->assertCount(1, $fresh->history);
            $this->getJson('/api/payment-orders/'.$order->reference)->assertJsonPath('order.download_url', null);
        } finally {
            PaymentOrder::flushEventListeners();
        }
    }

    public function test_mtop_is_individual_and_cannot_be_requested_again_even_after_payment(): void
    {
        $client = $this->client();
        foreach (['mtop_registration', 'mtop_renewal'] as $kind) {
            $this->actingAs($client)->postJson('/api/payment-orders', $this->payload(['kind' => $kind, 'matrix_quantity' => 2]))->assertUnprocessable()->assertJsonValidationErrors('matrix_quantity');
        }
        $order = $this->createOrder($client, ['kind' => 'mtop_registration', 'matrix_quantity' => 1]);
        $issuer = User::factory()->admin()->create();
        $this->actingAs($issuer)->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'request_correction', 'version' => $order->version, 'reason' => 'Replace document'])->assertOk();
        $this->actingAs($client)->postJson('/api/payment-orders/'.$order->reference.'/documents', [
            'version' => $order->fresh()->version, 'reason' => 'Replacement', 'matrix_quantity' => 2, 'documents' => [UploadedFile::fake()->image('replacement.png')],
        ])->assertUnprocessable()->assertJsonValidationErrors('matrix_quantity');
        $this->postJson('/api/payment-orders/'.$order->reference.'/documents', [
            'version' => $order->fresh()->version, 'reason' => 'Replacement', 'matrix_quantity' => 1, 'documents' => [UploadedFile::fake()->image('replacement.png')],
        ])->assertOk();
        $this->actingAs($issuer)->patchJson('/api/payment-orders/'.$order->reference, [
            'action' => 'approve_and_issue', 'version' => $order->fresh()->version, 'reason' => 'Verified replacement',
            'approved_document_ids' => [collect($order->fresh()->supporting_documents)->last()['id']],
        ])->assertOk()->assertJsonPath('order.total_cents', 15000);
        $this->submitReceipt($order, $client);
        $this->actingAs($issuer)->patchJson('/api/payment-orders/'.$order->reference, ['action' => 'verify_payment', 'version' => $order->fresh()->version, 'reason' => 'Treasury verified'])->assertOk();
        foreach (['mtop_registration', 'mtop_renewal'] as $kind) {
            $this->actingAs($client)->postJson('/api/payment-orders', $this->payload(['kind' => $kind, 'matrix_quantity' => 1]))->assertConflict();
        }
        $this->createOrder($client, ['kind' => 'mtop_renewal', 'matrix_quantity' => 1, 'application_reference' => 'DIFFERENT-APPLICATION']);
    }

    public function test_older_unissued_mtop_bulk_request_is_issued_as_an_individual_order(): void
    {
        $order = $this->createOrder($this->client(), ['kind' => 'mtop_renewal', 'matrix_quantity' => 1]);
        $order->matrix_quantity = 8;
        $order->save();
        $this->issue($order, User::factory()->admin()->create());
        $this->assertSame(1, $order->fresh()->matrix_quantity);
        $this->assertSame(15000, $order->fresh()->total_cents);
    }
}
