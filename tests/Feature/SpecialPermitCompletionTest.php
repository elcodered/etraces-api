<?php

namespace Tests\Feature;

use App\Models\FranchiseApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SpecialPermitCompletionTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function application(User $client): FranchiseApplication
    {
        $application = FranchiseApplication::factory()->create(['user_id' => $client->id, 'application_type' => 'special_permit', 'status' => 'in_review', 'processing_stage' => 'awaiting_receipt']);
        Storage::disk('local')->put('test/letter.pdf', "%PDF-1.4\n%%EOF");
        DB::table('franchise_documents')->insert([
            'uuid' => fake()->uuid(), 'user_id' => $client->id, 'franchise_application_id' => $application->id,
            'key' => 'applicationLetter', 'path' => 'test/letter.pdf', 'original_name' => 'letter.pdf', 'mime_type' => 'application/pdf',
            'size' => 14, 'review_status' => 'approved', 'reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $application;
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('document.pdf', "%PDF-1.4\n%%EOF");
    }

    public function test_receipt_verification_and_issued_permit_are_required_before_completion_and_download(): void
    {
        $client = User::factory()->approved()->create();
        $admin = User::factory()->admin()->create();
        $application = $this->application($client);
        $upload = '/api/franchise/applications/'.$application->reference.'/completion-files/';
        $stage = '/api/admin/applications/'.$application->id.'/processing-stage';
        $this->actingAs($admin)->patchJson($stage, ['processing_stage' => 'verified'])->assertUnprocessable();
        $this->patchJson('/api/admin/applications/'.$application->id, ['status' => 'approved'])->assertForbidden();
        $this->recordDepartmentApproval($application)->assertOk();
        $receipt = $this->actingAs($client)->post($upload.'receipt', ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $this->assertStringNotContainsString('special-permit-completion/', $receipt->getContent());
        $receiptUrl = $receipt->json('application.completion.receipt.url');
        $this->get($receiptUrl)->assertOk();
        $this->actingAs($admin)->get($receiptUrl)->assertOk();
        $this->patchJson($stage, ['processing_stage' => 'completed'])->assertUnprocessable();
        $this->patchJson($stage, ['processing_stage' => 'verified'])->assertOk()->assertJsonPath('application.status', 'in_review');
        $this->patchJson($stage, ['processing_stage' => 'completed'])->assertUnprocessable();
        $permit = $this->post($upload.'permit', ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $permitUrl = $permit->json('application.completion.permit.url');
        $this->actingAs($client)->getJson($permitUrl)->assertForbidden();
        $this->post($upload.'receipt', ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->actingAs($admin)->patchJson($stage, ['processing_stage' => 'completed'])->assertOk()
            ->assertJsonPath('application.status', 'approved')->assertJsonPath('application.processing.stage', 'completed');
        $this->assertNotNull($application->fresh()->completed_at);
        $this->actingAs($client)->get($permitUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'attachment; filename=document.pdf');
        $this->getJson('/api/franchise/applications/'.$application->reference)->assertOk()->assertJsonPath('application.completion.message', config('special_permit.completion_message'));
        $this->assertDatabaseCount('special_permit_completion_files', 2);
        $this->actingAs($admin)->patchJson($stage, ['processing_stage' => 'completed'])->assertOk();
        $this->assertDatabaseCount('franchise_events', 7);
    }

    public function test_completion_files_are_private_and_evaluators_cannot_verify_or_issue_permits(): void
    {
        $client = User::factory()->approved()->create();
        $application = $this->application($client);
        $upload = '/api/franchise/applications/'.$application->reference.'/completion-files/';
        $this->post($upload.'receipt', ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertUnauthorized();
        $this->actingAs(User::factory()->approved()->create())->post($upload.'receipt', ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertForbidden();
        $result = $this->actingAs($client)->post($upload.'receipt', ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $url = $result->json('application.completion.receipt.url');
        $this->post($upload.'permit', ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertForbidden();
        foreach (['client', 'evaluator', 'inspector', 'pacd'] as $role) {
            $this->actingAs(User::factory()->approved()->create(['role' => $role]))->getJson($url)->assertForbidden();
        }
        $this->actingAs(User::factory()->approved()->create(['role' => 'evaluator']))->patchJson('/api/admin/applications/'.$application->id.'/processing-stage', ['processing_stage' => 'verified'])->assertForbidden();
        $this->post($upload.'permit', ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_uploads_validate_file_types_sizes_and_current_stage_and_retain_receipt_versions(): void
    {
        $client = User::factory()->approved()->create();
        $application = $this->application($client);
        $upload = '/api/franchise/applications/'.$application->reference.'/completion-files/receipt';
        $this->actingAs($client)->post($upload, ['file' => UploadedFile::fake()->create('unsafe.html', 1, 'text/html')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post($upload, ['file' => UploadedFile::fake()->create('large.pdf', 5121, 'application/pdf')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post($upload, ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $this->post($upload, ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $this->assertDatabaseCount('special_permit_completion_files', 2);
        DB::table('franchise_applications')->where('id', $application->id)->update(['processing_stage' => 'department_approval']);
        $this->post($upload, ['file' => $this->pdf()], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('special_permit_completion_files', 2);
    }
}
