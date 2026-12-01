<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ComplaintTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function payload(): array
    {
        return [
            'submission_key' => (string) Str::uuid(), 'consent' => '1',
            'identity_document' => UploadedFile::fake()->createWithContent('identity.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF"),
            'first_name' => 'Maria', 'middle_name' => null, 'last_name' => 'Santos',
            'address' => 'Butuan City', 'date_of_birth' => '1990-01-15', 'sex' => 'Female',
            'contact_number' => '09123456789', 'email' => 'maria@example.test',
            'respondent_details' => 'Tricycle body number 1234',
            'incident_date' => now('Asia/Manila')->subDay()->toDateString(),
            'incident_time' => 'Approximately 8:30 AM', 'incident_location' => 'Doongan, Butuan City',
            'narrative' => "The driver refused the agreed destination.\nThe incident happened near the terminal.",
            'relief_prayed' => 'Please investigate and address this concern.',
            'evidence_link' => 'https://drive.google.com/drive/folders/example',
        ];
    }

    private function submit(array $data): TestResponse
    {
        return $this->post('/api/public/complaints', $data, ['Accept' => 'application/json']);
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('evidence.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII='));
    }

    public function test_submission_stores_consent_and_private_evidence_and_retries_do_not_duplicate(): void
    {
        $data = [...$this->payload(), 'photos' => [$this->photo()]];
        $response = $this->submit($data)->assertCreated()
            ->assertJsonPath('complaint.status', 'pending')
            ->assertJsonCount(1, 'complaint.actions');
        $this->assertArrayNotHasKey('first_name', $response->json('complaint'));
        $this->assertArrayNotHasKey('photos', $response->json('complaint'));
        $this->assertStringNotContainsString('complaint-evidence/', $response->getContent());
        $this->submit($data)->assertCreated()->assertJsonPath('complaint.reference', $response->json('complaint.reference'));
        $this->assertDatabaseCount('complaints', 1);
        $this->assertCount(2, Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('complaints', ['user_id' => null, 'consent_version' => 'e-sumbong-v2']);
    }

    public function test_all_six_steps_are_validated_and_optional_evidence_can_be_omitted(): void
    {
        foreach (['first_name', 'last_name', 'address', 'date_of_birth', 'sex', 'contact_number', 'email', 'respondent_details', 'incident_date', 'incident_time', 'incident_location', 'narrative', 'relief_prayed'] as $field) {
            $this->submit([...$this->payload(), $field => ''])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        foreach ([['consent' => '0'], ['email' => 'invalid'], ['sex' => 'invalid'], ['incident_date' => now('Asia/Manila')->addDay()->toDateString()], ['date_of_birth' => now('Asia/Manila')->addDay()->toDateString()], ['narrative' => str_repeat('x', 20001)], ['evidence_link' => 'javascript:alert(1)'], ['evidence_link' => 'https://drive.google.com.example.test/file'], ['evidence_link' => 'http://drive.google.com/file']] as $invalid) {
            $this->submit([...$this->payload(), ...$invalid])->assertUnprocessable();
        }
        $this->assertDatabaseCount('complaints', 0);
        $data = $this->payload();
        unset($data['evidence_link']);
        $this->submit($data)->assertCreated()->assertJsonPath('complaint.status', 'pending');
    }

    public function test_unsafe_large_and_excess_photos_are_rejected_without_storing_files(): void
    {
        foreach ([
            [UploadedFile::fake()->create('script.svg', 1, 'image/svg+xml')],
            [UploadedFile::fake()->create('large.png', 5121, 'image/png')],
            [$this->photo(), $this->photo(), $this->photo(), $this->photo(), $this->photo(), $this->photo()],
            [UploadedFile::fake()->create('a.png', 4000, 'image/png'), UploadedFile::fake()->create('b.png', 4000, 'image/png'), UploadedFile::fake()->create('c.png', 4000, 'image/png')],
        ] as $photos) {
            $this->submit([...$this->payload(), 'photos' => $photos])->assertUnprocessable();
        }
        $this->assertDatabaseCount('complaints', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_public_tracking_exposes_only_status_and_action_history_and_admin_keeps_evidence_private(): void
    {
        $complaint = $this->submit([...$this->payload(), 'photos' => [$this->photo()]])->assertCreated()->json('complaint');
        $tracking = $this->postJson('/api/public/complaints/track', ['reference' => strtolower($complaint['reference'])])->assertOk()
            ->assertJsonPath('complaint.status', 'pending')->assertJsonCount(1, 'complaint.actions');
        $this->assertSame(['reference', 'status', 'created_at', 'updated_at', 'resolution_documents', 'details', 'actions'], array_keys($tracking->json('complaint')));
        $this->assertSame(['status', 'notes', 'created_at'], array_keys($tracking->json('complaint.actions.0')));
        $this->getJson('/api/admin/complaints')->assertUnauthorized();
        $this->getJson('/api/admin/complaints/'.$complaint['reference'].'/photos/0')->assertUnauthorized();
        $this->getJson('/api/complaints')->assertNotFound();
        $this->postJson('/api/public/complaints/track', ['reference' => 'CMP-UNKNOWN'])->assertNotFound();
        $this->postJson('/api/public/complaints/track', [])->assertUnprocessable();
        $this->actingAs(User::factory()->approved()->create());
        $this->getJson('/api/admin/complaints')->assertForbidden();
        $this->getJson('/api/admin/complaints/'.$complaint['reference'].'/photos/0')->assertForbidden();
        $this->patchJson('/api/admin/complaints/'.$complaint['reference'], ['status' => 'resolved', 'review_notes' => 'Done'])->assertForbidden();
        $this->actingAs(User::factory()->admin()->create());
        $admin = $this->getJson('/api/admin/complaints')->assertOk()->assertJsonCount(1, 'complaints')->assertJsonPath('complaints.0.first_name', 'Maria')->assertJsonCount(1, 'complaints.0.photos');
        $this->get($admin->json('complaints.0.photos.0.url'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->getJson('/api/admin/complaints/'.$complaint['reference'].'/photos/99')->assertNotFound();
    }

    public function test_processing_stages_need_no_free_text_and_repeated_saves_do_not_duplicate_history(): void
    {
        $payload = $this->payload();
        $complaint = $this->submit([...$payload, 'status' => 'done', 'user_id' => 999])->assertCreated()->assertJsonPath('complaint.status', 'pending')->json('complaint');
        $this->assertDatabaseHas('complaints', ['reference' => $complaint['reference'], 'user_id' => null]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $path = '/api/admin/complaints/'.$complaint['reference'];
        foreach (['unknown', 'in_review', 'referred', 'resolved'] as $invalid) {
            $this->patchJson($path, ['status' => $invalid])->assertUnprocessable()->assertJsonValidationErrors('status');
        }
        $this->patchJson($path, ['status' => 'evaluating', 'review_notes' => 'This text should be ignored.'])->assertOk();
        $this->patchJson($path, ['status' => 'evaluating'])->assertOk()->assertJsonCount(2, 'complaint.actions');
        $this->patchJson($path, ['status' => 'investigating'])->assertOk()->assertJsonPath('complaint.reviewed_by', $admin->id);
        $this->patchJson($path, ['status' => 'report_preparation'])->assertOk();
        $this->post($path, ['_method' => 'PATCH', 'status' => 'done', 'upload_key' => (string) Str::uuid(), 'resolution_report' => UploadedFile::fake()->createWithContent('resolution.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(5, 'complaint.actions');
        $this->app['auth']->forgetGuards();
        $tracking = $this->postJson('/api/public/complaints/track', ['reference' => $complaint['reference']])->assertOk()
            ->assertJsonPath('complaint.status', 'done')->assertJsonCount(5, 'complaint.actions')
            ->assertJsonPath('complaint.actions.1.status', 'evaluating')
            ->assertJsonPath('complaint.actions.2.status', 'investigating')
            ->assertJsonPath('complaint.actions.3.status', 'report_preparation')
            ->assertJsonPath('complaint.actions.4.status', 'done')
            ->assertJsonPath('complaint.details.narrative', $payload['narrative'])
            ->assertJsonPath('complaint.details.incident_location', $payload['incident_location']);
        $this->assertStringNotContainsString('recorded_by', $tracking->getContent());
        $this->assertStringNotContainsString('This text should be ignored.', $tracking->getContent());
        $this->assertArrayNotHasKey('email', $tracking->json('complaint.details'));
        $this->assertArrayNotHasKey('identity_document', $tracking->json('complaint'));
        $this->postJson('/api/public/complaints/track', ['reference' => $complaint['reference']])->assertOk()->assertExactJson($tracking->json());
        $this->assertSame('done', DB::table('complaints')->value('status'));
        $this->assertDatabaseCount('complaint_actions', 5);
    }

    public function test_existing_complaint_stages_are_mapped_without_losing_references_or_previous_notes(): void
    {
        $complaint = $this->submit($this->payload())->assertCreated()->json('complaint');
        DB::table('complaints')->where('reference', $complaint['reference'])->update(['status' => 'resolved']);
        DB::table('complaint_actions')->where('complaint_id', DB::table('complaints')->value('id'))->update(['status' => 'resolved', 'notes' => 'Existing notes retained.']);
        $migration = require database_path('migrations/2026_11_05_075639_update_complaint_processing_stages.php');
        $migration->up();
        $this->postJson('/api/public/complaints/track', ['reference' => $complaint['reference']])->assertOk()
            ->assertJsonPath('complaint.status', 'done')->assertJsonPath('complaint.actions.0.status', 'done')
            ->assertJsonPath('complaint.actions.0.notes', 'Existing notes retained.');
    }

    public function test_reference_and_submission_key_are_separate_and_tracking_is_rate_limited(): void
    {
        $data = $this->payload();
        $complaint = $this->submit($data)->assertCreated()->json('complaint');
        $this->assertNotSame($data['submission_key'], $complaint['reference']);
        $this->postJson('/api/public/complaints/track', ['reference' => $data['submission_key']])->assertNotFound();
        $this->withMiddleware(ThrottleRequests::class);
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->postJson('/api/public/complaints/track', ['reference' => 'CMP-UNKNOWN'])->assertNotFound();
        }
        $this->postJson('/api/public/complaints/track', ['reference' => 'CMP-UNKNOWN'])->assertStatus(429);
    }

    public function test_identity_upload_is_required_validated_and_not_exposed_in_public_tracking(): void
    {
        $data = $this->payload();
        unset($data['identity_document']);
        $this->submit($data)->assertUnprocessable()->assertJsonValidationErrors('identity_document');
        foreach ([UploadedFile::fake()->create('script.html', 1, 'text/html'), UploadedFile::fake()->create('identity.pdf', 5121, 'application/pdf')] as $file) {
            $this->submit([...$this->payload(), 'identity_document' => $file])->assertUnprocessable()->assertJsonValidationErrors('identity_document');
        }
        $this->assertDatabaseCount('complaints', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $response = $this->submit([...$this->payload(), 'identity_verification_status' => 'verified', 'identity_document_path' => '/spoofed/path'])->assertCreated();
        $reference = $response->json('complaint.reference');
        $this->assertArrayNotHasKey('identity_document', $response->json('complaint'));
        $tracking = $this->postJson('/api/public/complaints/track', ['reference' => $reference])->assertOk();
        $this->assertStringNotContainsString('identity.pdf', $tracking->getContent());
        $this->assertArrayNotHasKey('identity_verification_status', $tracking->json('complaint'));
        $this->actingAs(User::factory()->admin()->create());
        $admin = $this->getJson('/api/admin/complaints')->assertOk()
            ->assertJsonPath('complaints.0.identity_verification_status', 'pending')
            ->assertJsonPath('complaints.0.identity_document.name', 'identity.pdf')
            ->assertJsonMissingPath('complaints.0.identity_document_path');
        $this->get($admin->json('complaints.0.identity_document.url'))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_combined_id_and_photo_upload_limit_is_enforced(): void
    {
        $this->submit([...$this->payload(),
            'identity_document' => UploadedFile::fake()->create('identity.pdf', 5000, 'application/pdf'),
            'photos' => [UploadedFile::fake()->image('one.jpg')->size(3000), UploadedFile::fake()->image('two.jpg')->size(3000)],
        ])->assertUnprocessable()->assertJsonValidationErrors('photos');
        $this->assertDatabaseCount('complaints', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles());
    }

    public function test_legacy_complaints_without_id_remain_readable_but_cannot_be_verified(): void
    {
        $complaint = $this->submit($this->payload())->assertCreated()->json('complaint');
        DB::table('complaints')->where('reference', $complaint['reference'])->update(['identity_document_path' => null, 'identity_document_name' => null]);
        $this->actingAs(User::factory()->admin()->create());
        $this->getJson('/api/admin/complaints')->assertOk()
            ->assertJsonPath('complaints.0.identity_document', null)->assertJsonPath('complaints.0.identity_verification_status', 'not_provided');
        $path = '/api/admin/complaints/'.$complaint['reference'];
        $this->getJson($path.'/identity-document')->assertNotFound();
        $this->patchJson($path.'/identity-verification', ['status' => 'verified'])->assertUnprocessable();
        $this->assertDatabaseCount('complaint_identity_reviews', 0);
    }
}
