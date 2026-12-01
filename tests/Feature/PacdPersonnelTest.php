<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PacdPersonnelTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function submitComplaint(): array
    {
        Storage::fake('local');

        return $this->post('/api/public/complaints', [
            'submission_key' => (string) Str::uuid(), 'consent' => '1',
            'identity_document' => UploadedFile::fake()->createWithContent('identity.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF"),
            'first_name' => 'Maria', 'last_name' => 'Santos', 'address' => 'Butuan City',
            'date_of_birth' => '1990-01-15', 'sex' => 'Female',
            'contact_number' => '09123456789', 'email' => 'complainant@example.test',
            'respondent_details' => 'Tricycle body number 1234',
            'incident_date' => now('Asia/Manila')->subDay()->toDateString(),
            'incident_time' => 'Approximately 8:30 AM', 'incident_location' => 'Butuan City',
            'narrative' => 'The driver refused the agreed destination.', 'relief_prayed' => 'Please investigate.',
            'photos' => [UploadedFile::fake()->createWithContent('evidence.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII='))],
        ], ['Accept' => 'application/json'])->assertCreated()->json('complaint');
    }

    public function test_approved_pacd_personnel_can_login_and_password_is_hidden(): void
    {
        $personnel = User::factory()->pacd()->create();
        $this->postJson('/api/auth/login', ['email' => $personnel->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('user.role', 'pacd')->assertJsonMissingPath('user.password');
        $this->assertAuthenticatedAs($personnel);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.id', $personnel->id);
        $this->getJson('/api/pacd/complaints')->assertOk()->assertJsonCount(0, 'complaints');
    }

    public function test_pacd_login_still_requires_correct_password_and_approved_status(): void
    {
        $personnel = User::factory()->pacd()->create();
        $this->postJson('/api/auth/login', ['email' => $personnel->email, 'password' => 'incorrect'])->assertUnprocessable();
        $personnel->status = 'pending';
        $personnel->save();
        $this->postJson('/api/auth/login', ['email' => $personnel->email, 'password' => 'password'])->assertForbidden();
        $this->assertGuest();
        $this->actingAs($personnel)->getJson('/api/pacd/complaints')->assertForbidden();
    }

    public function test_pacd_can_review_evidence_and_record_actions_visible_in_reference_tracking(): void
    {
        $complaint = $this->submitComplaint();
        $personnel = User::factory()->pacd()->create();
        $this->actingAs($personnel);
        $list = $this->getJson('/api/pacd/complaints')->assertOk()->assertJsonCount(1, 'complaints')
            ->assertJsonPath('complaints.0.status', 'pending')->assertJsonPath('complaints.0.first_name', 'Maria');
        $photoUrl = $list->json('complaints.0.photos.0.url');
        $this->assertStringStartsWith('/api/pacd/complaints/', $photoUrl);
        $this->get($photoUrl)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $path = '/api/pacd/complaints/'.$complaint['reference'];
        foreach (['evaluating', 'investigating', 'report_preparation'] as $status) {
            $this->patchJson($path, ['status' => $status])->assertOk()
                ->assertJsonPath('complaint.status', $status)->assertJsonPath('complaint.reviewed_by', $personnel->id);
        }
        $this->post($path, ['_method' => 'PATCH', 'status' => 'done', 'upload_key' => (string) Str::uuid(), 'resolution_report' => UploadedFile::fake()->createWithContent('resolution.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])->assertOk();
        $this->assertDatabaseHas('complaint_actions', ['status' => 'done', 'recorded_by' => $personnel->id]);
        $this->assertDatabaseCount('complaint_actions', 5);
        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/public/complaints/track', ['reference' => $complaint['reference']])->assertOk()
            ->assertJsonPath('complaint.status', 'done')->assertJsonCount(5, 'complaint.actions')
            ->assertJsonPath('complaint.actions.4.notes', 'Complaint stage: Done.')
            ->assertJsonMissingPath('complaint.first_name');
        $this->getJson('/api/pacd/complaints')->assertUnauthorized();
    }

    public function test_guest_and_clients_cannot_access_pacd_complaints_or_evidence(): void
    {
        $complaint = $this->submitComplaint();
        $path = '/api/pacd/complaints/'.$complaint['reference'];
        $this->getJson('/api/pacd/complaints')->assertUnauthorized();
        $this->getJson($path.'/photos/0')->assertUnauthorized();
        $this->patchJson($path, ['status' => 'resolved', 'review_notes' => 'Done.'])->assertUnauthorized();
        $this->actingAs(User::factory()->approved()->create());
        $this->getJson('/api/pacd/complaints')->assertForbidden();
        $this->getJson($path.'/photos/0')->assertForbidden();
        $this->patchJson($path, ['status' => 'resolved', 'review_notes' => 'Done.'])->assertForbidden();
        $this->assertSame('pending', DB::table('complaints')->value('status'));
    }

    public function test_pacd_cannot_access_other_administration_or_client_services(): void
    {
        $personnel = User::factory()->pacd()->create();
        $client = User::factory()->create();
        $this->actingAs($personnel);
        foreach (['/api/admin/accounts', '/api/admin/complaints', '/api/admin/gis/routes', '/api/admin/planning/scenarios', '/api/franchise/applications', '/api/inspection/bookings', '/api/inspection/options', '/api/client/account'] as $path) {
            $this->getJson($path)->assertForbidden();
        }
        $this->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'approved'])->assertForbidden();
        $this->patchJson('/api/admin/password', [])->assertForbidden();
        $this->postJson('/api/franchise/applications', [])->assertForbidden();
        $this->postJson('/api/inspection/bookings', [])->assertForbidden();
    }

    public function test_pacd_can_change_only_their_own_password_and_must_sign_in_again(): void
    {
        $personnel = User::factory()->pacd()->create();
        $other = User::factory()->admin()->create();
        $this->actingAs($personnel)->patchJson('/api/pacd/password', [
            'current_password' => 'password', 'password' => 'New-personnel-123',
            'password_confirmation' => 'New-personnel-123', 'user_id' => $other->id,
        ])->assertOk();
        $this->assertGuest();
        $this->assertTrue(Hash::check('New-personnel-123', $personnel->fresh()->password));
        $this->assertTrue(Hash::check('password', $other->fresh()->password));
        $this->getJson('/api/pacd/complaints')->assertUnauthorized();
        $this->postJson('/api/auth/login', ['email' => $personnel->email, 'password' => 'New-personnel-123'])->assertOk()->assertJsonPath('user.role', 'pacd');
    }

    public function test_account_command_supports_pacd_and_does_not_overwrite_existing_accounts(): void
    {
        $this->artisan('etraces:create-account', ['email' => 'personnel@example.test', '--role' => 'pacd'])->assertSuccessful();
        $user = User::where('email', 'personnel@example.test')->firstOrFail();
        $this->assertSame('pacd', $user->role);
        $this->assertSame('approved', $user->status);
        $this->assertNull($user->cooperative_name);
        $this->assertSame('PACD Personnel', $user->name);
        $originalHash = $user->password;
        $this->artisan('etraces:create-account', ['email' => $user->email, '--role' => 'admin'])->assertFailed();
        $this->assertSame('pacd', $user->fresh()->role);
        $this->assertSame($originalHash, $user->fresh()->password);
    }

    public function test_id_documents_and_verification_are_private_and_reviews_keep_an_audit_history(): void
    {
        $complaint = $this->submitComplaint();
        $path = '/api/pacd/complaints/'.$complaint['reference'];
        $this->getJson($path.'/identity-document')->assertUnauthorized();
        $this->patchJson($path.'/identity-verification', ['status' => 'verified'])->assertUnauthorized();
        $this->actingAs(User::factory()->approved()->create());
        $this->getJson($path.'/identity-document')->assertForbidden();
        $this->patchJson($path.'/identity-verification', ['status' => 'verified'])->assertForbidden();
        $personnel = User::factory()->pacd()->create();
        $this->actingAs($personnel);
        $list = $this->getJson('/api/pacd/complaints')->assertOk()->assertJsonPath('complaints.0.identity_verification_status', 'pending');
        $this->get($list->json('complaints.0.identity_document.url'))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->patchJson($path.'/identity-verification', ['status' => 'invalid'])->assertUnprocessable();
        $this->patchJson($path.'/identity-verification', ['status' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('notes');
        $this->patchJson($path.'/identity-verification', ['status' => 'rejected', 'notes' => 'Photo is unclear.'])->assertOk()
            ->assertJsonPath('complaint.identity_verification_status', 'rejected')->assertJsonCount(1, 'complaint.identity_reviews');
        $verified = $this->patchJson($path.'/identity-verification', ['status' => 'verified', 'notes' => 'Name and photo checked.'])->assertOk()
            ->assertJsonPath('complaint.identity_verification_status', 'verified')
            ->assertJsonPath('complaint.identity_reviews.0.reviewed_by', $personnel->id)
            ->assertJsonPath('complaint.identity_reviews.1.notes', 'Photo is unclear.')
            ->assertJsonPath('complaint.status', 'pending')->assertJsonCount(2, 'complaint.identity_reviews');
        $this->assertStringNotContainsString('complaint-identities/', $verified->getContent());
        $this->postJson('/api/auth/logout')->assertOk();
        $tracking = $this->postJson('/api/public/complaints/track', ['reference' => $complaint['reference']])->assertOk()->assertJsonCount(1, 'complaint.actions');
        $this->assertStringNotContainsString('Name and photo checked.', $tracking->getContent());
        $this->assertStringNotContainsString('identity_document', $tracking->getContent());
        $this->assertDatabaseCount('complaint_identity_reviews', 2);
    }

    public function test_resolving_requires_report_and_publishes_viewable_documents_without_duplicate_uploads(): void
    {
        $complaint = $this->submitComplaint();
        $personnel = User::factory()->pacd()->create();
        $this->actingAs($personnel);
        $path = '/api/pacd/complaints/'.$complaint['reference'];
        $this->patchJson($path, ['status' => 'done'])->assertUnprocessable()->assertJsonValidationErrors('resolution_report');
        $this->assertDatabaseHas('complaints', ['reference' => $complaint['reference'], 'status' => 'pending']);
        $data = ['_method' => 'PATCH', 'status' => 'done', 'upload_key' => (string) Str::uuid(),
            'resolution_report' => UploadedFile::fake()->createWithContent('report.pdf', "%PDF-1.4\n%%EOF"),
            'attachments' => [UploadedFile::fake()->image('attachment.png')],
        ];
        $saved = $this->post($path, $data, ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('complaint.status', 'done')->assertJsonCount(2, 'complaint.resolution_documents');
        $this->assertStringNotContainsString('complaint-resolutions/', $saved->getContent());
        $this->post($path, $data, ['Accept' => 'application/json'])->assertOk()->assertJsonCount(2, 'complaint.resolution_documents');
        $this->assertDatabaseCount('complaint_resolution_documents', 2);
        $this->assertDatabaseCount('complaint_actions', 2);
        $this->postJson('/api/auth/logout')->assertOk();
        $tracking = $this->postJson('/api/public/complaints/track', ['reference' => $complaint['reference']])->assertOk()
            ->assertJsonPath('complaint.status', 'done')->assertJsonCount(2, 'complaint.resolution_documents')
            ->assertJsonMissingPath('complaint.identity_document');
        $url = $tracking->json('complaint.resolution_documents.0.url');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename=report.pdf');
        $this->get($tracking->json('complaint.resolution_documents.1.url'))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(str_replace($complaint['reference'], 'CMP-UNKNOWN', $url))->assertNotFound();
        $this->actingAs($personnel)->patchJson($path, ['status' => 'investigating'])->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();
        $this->get($url)->assertNotFound();
        $this->postJson('/api/public/complaints/track', ['reference' => $complaint['reference']])->assertOk()->assertJsonCount(0, 'complaint.resolution_documents');
    }

    public function test_resolution_upload_validation_rejects_unsafe_files_and_uploads_for_other_stages(): void
    {
        $complaint = $this->submitComplaint();
        $this->actingAs(User::factory()->pacd()->create());
        $path = '/api/pacd/complaints/'.$complaint['reference'];
        foreach ([UploadedFile::fake()->create('unsafe.html', 1, 'text/html'), UploadedFile::fake()->create('large.pdf', 5121, 'application/pdf')] as $file) {
            $this->post($path, ['_method' => 'PATCH', 'status' => 'done', 'upload_key' => (string) Str::uuid(), 'resolution_report' => $file], ['Accept' => 'application/json'])
                ->assertUnprocessable()->assertJsonValidationErrors('resolution_report');
        }
        $this->post($path, ['_method' => 'PATCH', 'status' => 'investigating', 'upload_key' => (string) Str::uuid(), 'resolution_report' => UploadedFile::fake()->createWithContent('report.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('resolution_report');
        $this->assertDatabaseCount('complaint_resolution_documents', 0);
        $this->assertDatabaseHas('complaints', ['reference' => $complaint['reference'], 'status' => 'pending']);
    }
}
