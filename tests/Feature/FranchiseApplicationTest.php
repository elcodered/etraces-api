<?php

namespace Tests\Feature;

use App\Models\FranchiseApplication;
use App\Models\FranchiseDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class FranchiseApplicationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('franchise_routes')->whereIn('code', ['B6', 'B8'])->update(['status' => 'inactive']);
    }

    private function document(User $user, string $key): string
    {
        $uuid = (string) Str::uuid();
        $path = 'franchise-documents/'.$user->id.'/'.$uuid.'.pdf';
        Storage::disk('local')->put($path, "%PDF-1.4\n%%EOF");

        return FranchiseDocument::create(['uuid' => $uuid, 'user_id' => $user->id, 'key' => $key, 'path' => $path, 'original_name' => $key.'.pdf', 'mime_type' => 'application/pdf', 'size' => 14])->uuid;
    }

    private function payload(User $user, int $count = 1): array
    {
        $documents = [];
        foreach (['operationalList', 'servicePlan', 'terminal', 'garage', 'safetyOfficer', 'vehicleInspection', 'financial', 'insurance', 'equipage', 'dep', 'employment'] as $key) {
            $documents[$key] = [$this->document($user, $key)];
        }
        if ($count < 5) {
            $documents['undertaking'] = [$this->document($user, 'undertaking')];
        }
        $units = [];
        for ($i = 1; $i <= $count; $i++) {
            $units[] = ['mv' => 'MV-'.$i, 'body' => 'BODY-'.$i, 'plate' => 'PLATE-'.$i, 'orcr' => $this->document($user, 'orcr')];
        }

        return ['submission_key' => Str::uuid()->toString(), 'route_code' => 'B6', 'unit_count' => $count, 'documents' => $documents, 'units' => $units];
    }

    private function substitutionPayload(User $user): array
    {
        return [
            'submission_key' => (string) Str::uuid(), 'application_type' => 'dropping_substitution',
            'franchise_number' => 'CTTMD-2025-123',
            'route_code' => 'B6', 'unit_count' => 1,
            'documents' => ['approvedFranchise' => [$this->document($user, 'approvedFranchise')]],
            'units' => [array_merge([
                'mv' => 'OLD-MV', 'body' => 'OLD-BODY', 'plate' => 'OLD-PLATE',
                'orcr' => $this->document($user, 'orcr'), 'insurance' => $this->document($user, 'insurance'), 'vehicleInspection' => $this->document($user, 'vehicleInspection'),
            ], ['replacement' => ['mv' => 'NEW-MV', 'body' => 'NEW-BODY', 'plate' => 'NEW-PLATE']])],
        ];
    }

    public function test_unit_numbers_are_assigned_from_the_route_without_manual_body_numbers(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client, 3);
        $payload['route_code'] = 'B8';
        unset($payload['units'][0]['body']);
        $payload['units'][1]['body'] = null;
        $payload['units'][2]['body'] = 'MANUAL-999';

        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $payload)
            ->assertCreated()
            ->assertJsonPath('application.units.0.body', 'B8-001')
            ->assertJsonPath('application.units.1.body', 'B8-002')
            ->assertJsonPath('application.units.2.body', 'B8-003');

        $this->assertDatabaseHas('franchise_units', ['franchise_application_id' => $created->json('application.id'), 'mv' => 'MV-3', 'body' => 'B8-003']);
        $this->postJson('/api/franchise/applications', $payload)
            ->assertOk()
            ->assertJsonPath('application.units.2.body', 'B8-003');
        $this->assertDatabaseCount('franchise_units', 3);
    }

    public function test_substitution_saves_annexes_and_old_and_replacement_units_and_supports_review(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->substitutionPayload($client);
        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertCreated()
            ->assertJsonPath('application.type', 'Dropping and Substitution')
            ->assertJsonPath('application.operation', 'combined')
            ->assertJsonPath('application.reference', 'DS-'.now()->format('Y').'-000001')
            ->assertJsonPath('application.franchise_number', 'CTTMD-2025-123')
            ->assertJsonPath('application.units.0.mv', 'OLD-MV')
            ->assertJsonPath('application.units.0.body', 'OLD-BODY')
            ->assertJsonPath('application.units.0.replacement.body', 'NEW-BODY')
            ->assertJsonPath('application.units.0.replacement.mv', 'NEW-MV')
            ->assertJsonCount(4, 'application.documents');
        $application = FranchiseApplication::findOrFail($created->json('application.id'));
        $this->assertDatabaseHas('franchise_applications', ['id' => $application->id, 'application_type' => 'dropping_substitution', 'status' => 'pending', 'reason' => null]);
        $this->assertSame(3, $application->documents()->whereNotNull('franchise_unit_id')->count());
        $this->postJson('/api/franchise/applications', $payload)->assertOk()->assertJsonPath('application.id', $application->id);
        $this->assertDatabaseCount('franchise_applications', 1);
        $this->getJson('/api/franchise/applications/'.$application->reference)->assertOk()->assertJsonPath('application.documents.0.label', 'Annex E — Original copy of franchise ordinance');
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/franchise/applications')->assertJsonPath('applications.0.type', 'Dropping and Substitution');
        foreach ($application->documents as $document) {
            $this->patchJson('/api/admin/franchise-documents/'.$document->uuid, ['status' => 'approved'])->assertOk();
        }
        $this->approveThroughReview($application)->assertOk()->assertJsonPath('application.status', 'approved');
    }

    public function test_combined_application_rejects_separate_request_types_and_requires_substitute_units(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->substitutionPayload($client);
        $payload['operation'] = 'dropping';
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('operation');
        unset($payload['operation'], $payload['units'][0]['replacement']);
        $this->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('units.0.replacement');
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    public function test_substitution_requires_each_annex_and_replacement_and_franchise_details(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->substitutionPayload($client);
        unset($payload['franchise_number'], $payload['documents']['approvedFranchise'], $payload['units'][0]['orcr'], $payload['units'][0]['insurance'], $payload['units'][0]['vehicleInspection'], $payload['units'][0]['replacement']);
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors(['franchise_number', 'documents.approvedFranchise', 'units.0.orcr', 'units.0.insurance', 'units.0.vehicleInspection', 'units.0.replacement']);
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    public function test_substitution_rejects_wrong_annex_uploads_and_unknown_application_types(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->substitutionPayload($client);
        $payload['documents']['approvedFranchise'] = [$this->document($client, 'insurance')];
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('documents');
        $payload['application_type'] = 'unsupported';
        $this->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('application_type');
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    public function test_reference_prefixes_distinguish_all_four_application_types(): void
    {
        $this->freezeTime();
        foreach (['new' => 'NF', 'dropping_substitution' => 'DS', 'renewal' => 'RF', 'completion_nau' => 'NAU'] as $type => $prefix) {
            $application = FranchiseApplication::factory()->create(['application_type' => $type]);
            $expected = $prefix.'-'.now()->format('Y').'-'.str_pad((string) $application->id, 6, '0', STR_PAD_LEFT);
            $this->assertSame($expected, $application->submissionReference());
        }
    }

    public function test_renewal_saves_standard_and_additional_requirements_with_rf_reference(): void
    {
        Storage::fake('local');
        $this->freezeTime();
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $payload['application_type'] = 'renewal';
        unset($payload['units'][0]['body']);
        foreach (['previousFranchise', 'topMop', 'applicationFeeReceipt', 'performanceRating'] as $key) {
            $payload['documents'][$key] = [$this->document($client, $key)];
        }
        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertCreated()
            ->assertJsonPath('application.type', 'Renewal of Franchise')
            ->assertJsonPath('application.units.0.body', 'B6-001')
            ->assertJsonPath('application.reference', 'RF-'.now()->format('Y').'-000001')
            ->assertJsonCount(17, 'application.documents');
        $application = FranchiseApplication::findOrFail($created->json('application.id'));
        $this->assertDatabaseHas('franchise_applications', ['id' => $application->id, 'application_type' => 'renewal', 'status' => 'pending']);
        $this->postJson('/api/franchise/applications', $payload)->assertOk()->assertJsonPath('application.reference', $created->json('application.reference'));
        $this->getJson('/api/franchise/applications/'.$application->reference)->assertOk()->assertJsonPath('application.type', 'Renewal of Franchise');
        $document = $application->documents()->where('key', 'previousFranchise')->firstOrFail();
        $this->getJson('/api/franchise/documents/'.$document->uuid)->assertOk();
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/franchise/applications')->assertJsonPath('applications.0.type', 'Renewal of Franchise');
        $this->patchJson('/api/admin/applications/'.$application->id, ['status' => 'approved'])->assertUnprocessable();
        $this->patchJson('/api/admin/franchise-documents/'.$document->uuid, ['status' => 'nc', 'notice' => 'The previous franchise copy is unreadable.'])->assertOk();
        $this->actingAs($client)->postJson('/api/franchise/documents/'.$document->uuid.'/respond', ['explanation' => 'Please check page two.'])->assertOk();
        $this->assertDatabaseHas('franchise_documents', ['id' => $document->id, 'review_status' => 'resubmitted']);
        $this->actingAs($admin);
        foreach ($application->documents as $attachment) {
            $this->patchJson('/api/admin/franchise-documents/'.$attachment->uuid, ['status' => 'approved'])->assertOk();
        }
        $this->approveThroughReview($application)->assertOk()->assertJsonPath('application.status', 'approved');
    }

    public function test_renewal_requires_all_four_additional_documents_and_standard_requirements(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $payload['application_type'] = 'renewal';
        unset($payload['documents']['insurance']);
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertUnprocessable()
            ->assertJsonValidationErrors(['documents.previousFranchise', 'documents.topMop', 'documents.applicationFeeReceipt', 'documents.performanceRating', 'documents.insurance']);
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    public function test_renewal_rejects_a_foreign_or_mismatched_additional_upload(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $other = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $payload['application_type'] = 'renewal';
        foreach (['previousFranchise', 'topMop', 'applicationFeeReceipt', 'performanceRating'] as $key) {
            $payload['documents'][$key] = [$this->document($client, $key)];
        }
        $payload['documents']['previousFranchise'] = [$this->document($other, 'previousFranchise')];
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('documents');
        $payload['documents']['previousFranchise'] = [$this->document($client, 'insurance')];
        $this->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('documents');
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    public function test_uploads_do_not_consume_the_final_application_submission_limit(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $this->actingAs($client);
        for ($index = 0; $index < 18; $index++) {
            $this->call('POST', '/api/franchise/uploads?key=insurance', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_DOCUMENT_NAME' => 'insurance.pdf'], "%PDF-1.4\n%%EOF")->assertCreated();
        }
        $this->postJson('/api/franchise/applications', $payload)->assertCreated();
        $this->assertDatabaseCount('franchise_applications', 1);
    }

    public function test_submission_limit_still_applies_and_does_not_block_uploads_or_other_clients(): void
    {
        Storage::fake('local');
        $this->freezeTime();
        $client = User::factory()->approved()->create();
        $this->actingAs($client);
        for ($index = 0; $index < 15; $index++) {
            $this->postJson('/api/franchise/applications', [])->assertUnprocessable();
        }
        $this->postJson('/api/franchise/applications', [])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->call('POST', '/api/franchise/uploads?key=insurance', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_DOCUMENT_NAME' => 'insurance.pdf'], "%PDF-1.4\n%%EOF")->assertCreated();
        $this->actingAs(User::factory()->approved()->create())->postJson('/api/franchise/applications', [])->assertUnprocessable();
        $this->travel(61)->seconds();
        $this->actingAs($client)->postJson('/api/franchise/applications', [])->assertUnprocessable();
    }

    public function test_route_reference_contains_all_sixty_routes_and_959_units(): void
    {
        $client = User::factory()->approved()->create();
        $response = $this->actingAs($client)->getJson('/api/franchise/routes')->assertOk()->assertJsonCount(60, 'routes');
        $this->assertSame(959, array_sum(array_column($response->json('routes'), 'authorizedUnits')));
    }

    public function test_only_approved_clients_can_upload_and_submit(): void
    {
        $this->postJson('/api/franchise/applications', [])->assertUnauthorized();
        $this->actingAs(User::factory()->admin()->create())->postJson('/api/franchise/applications', [])->assertForbidden();
        $this->actingAs(User::factory()->create())->postJson('/api/franchise/uploads?key=insurance', [])->assertForbidden();
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    public function test_complete_submission_saves_units_documents_reference_and_history(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $payload['status'] = 'approved';
        $payload['user_id'] = 999;
        $payload['authorized_units'] = 999;
        $response = $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertCreated()->assertJsonPath('application.status', 'pending')->assertJsonPath('application.authorized_units', 5)->assertJsonCount(13, 'application.documents')->assertJsonCount(1, 'application.units');
        $application = FranchiseApplication::firstOrFail();
        $this->assertStringStartsWith('NF-', $response->json('application.reference'));
        $this->assertDatabaseHas('franchise_applications', ['id' => $application->id, 'user_id' => $client->id, 'route_code' => 'B6', 'unit_count' => 1]);
        $this->assertDatabaseHas('franchise_units', ['franchise_application_id' => $application->id, 'mv' => 'MV-1', 'body' => 'B6-001', 'plate' => 'PLATE-1']);
        $this->assertDatabaseCount('franchise_events', 1);
        $this->assertSame(13, $application->documents()->count());
        $this->assertArrayNotHasKey('path', $response->json('application.documents.0'));
        Storage::disk('local')->assertExists($application->documents->pluck('path')->all());
    }

    public function test_retries_with_the_same_submission_key_do_not_duplicate_records(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $first = $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertCreated();
        $this->postJson('/api/franchise/applications', $payload)->assertOk()->assertJsonPath('application.reference', $first->json('application.reference'));
        $this->assertDatabaseCount('franchise_applications', 1);
        $this->assertDatabaseCount('franchise_units', 1);
        $this->assertDatabaseCount('franchise_events', 1);
    }

    public function test_missing_insurance_or_nau_undertaking_prevents_submission(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        unset($payload['documents']['insurance'], $payload['documents']['undertaking']);
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors(['documents.insurance', 'documents.undertaking']);
        $this->assertDatabaseCount('franchise_applications', 0);
        $this->assertDatabaseCount('franchise_units', 0);
    }

    public function test_full_route_allocation_does_not_require_an_undertaking(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client, 5))->assertCreated()->assertJsonCount(5, 'application.units')->assertJsonCount(16, 'application.documents');
    }

    public function test_over_allocation_incorrect_unit_count_and_duplicates_are_rejected(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client, 2);
        $payload['unit_count'] = 6;
        $payload['units'][1]['plate'] = strtolower($payload['units'][0]['plate']);
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors(['unit_count', 'units', 'units.0.plate']);
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    public function test_another_clients_staged_document_cannot_be_claimed(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $other = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $payload['documents']['insurance'] = [$this->document($other, 'insurance')];
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('documents');
        $this->assertDatabaseCount('franchise_applications', 0);
        $this->assertSame(0, FranchiseDocument::whereNotNull('franchise_application_id')->count());
    }

    public function test_documents_cannot_be_reused_for_multiple_requirements(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $payload['documents']['dep'] = $payload['documents']['insurance'];
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    public function test_raw_pdf_upload_above_two_megabytes_is_stored_privately(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $content = "%PDF-1.4\n".str_repeat(' ', 3 * 1024 * 1024)."\n%%EOF";
        $response = $this->actingAs($client)->call('POST', '/api/franchise/uploads?key=insurance', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_DOCUMENT_NAME' => 'vehicle-insurance.pdf'], $content);
        $response->assertCreated();
        $document = FranchiseDocument::where('uuid', $response->json('document.id'))->firstOrFail();
        $this->assertSame($client->id, $document->user_id);
        $this->assertSame('application/pdf', $document->mime_type);
        $this->assertNull($document->franchise_application_id);
        Storage::disk('local')->assertExists($document->path);
    }

    public function test_unsafe_or_oversized_upload_is_rejected_without_storing_a_record(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $this->actingAs($client)->call('POST', '/api/franchise/uploads?key=insurance', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], '<html><script>alert(1)</script></html>')->assertUnprocessable();
        $this->call('POST', '/api/franchise/uploads?key=insurance', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'], str_repeat('x', 5 * 1024 * 1024 + 1))->assertStatus(413);
        $this->assertDatabaseCount('franchise_documents', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_clients_only_see_their_applications_and_admin_sees_all(): void
    {
        $client = User::factory()->approved()->create();
        $other = User::factory()->approved()->create();
        $own = FranchiseApplication::factory()->for($client, 'user')->create();
        FranchiseApplication::factory()->for($other, 'user')->create();
        $this->actingAs($client)->getJson('/api/franchise/applications')->assertOk()->assertJsonCount(1, 'applications')->assertJsonPath('applications.0.id', $own->id);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/franchise/applications')->assertOk()->assertJsonCount(2, 'applications');
    }

    public function test_document_preview_is_available_only_to_owner_or_admin(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $response = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated();
        $url = $response->json('application.documents.0.url');
        $this->getJson($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs(User::factory()->approved()->create())->getJson($url)->assertNotFound();
        $this->actingAs(User::factory()->admin()->create())->getJson($url)->assertOk();
    }

    public function test_missing_document_returns_a_clear_error_without_exposing_it_to_other_clients(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $response = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated();
        $url = $response->json('application.documents.0.url');
        $document = FranchiseDocument::where('uuid', $response->json('application.documents.0.id'))->firstOrFail();
        Storage::disk('local')->delete($document->path);

        $message = 'The stored document file is missing. Please contact CTTMD to restore the original upload or arrange a replacement.';
        $this->getJson($url)->assertNotFound()->assertJsonPath('message', $message);
        $this->actingAs(User::factory()->admin()->create())->getJson($url)->assertNotFound()->assertJsonPath('message', $message);
        $this->actingAs(User::factory()->approved()->create())->getJson($url)->assertNotFound()->assertJsonMissing(['message' => $message]);
        $this->assertDatabaseHas('franchise_documents', ['id' => $document->id]);
    }

    public function test_admin_document_checks_and_application_decisions_are_persisted(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $response = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated();
        $application = FranchiseApplication::findOrFail($response->json('application.id'));
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->patchJson('/api/admin/applications/'.$application->id, ['status' => 'approved'])->assertUnprocessable();
        $document = $application->documents()->firstOrFail();
        $this->patchJson('/api/admin/franchise-documents/'.$document->uuid, ['reviewed' => true])->assertOk();
        $this->assertDatabaseHas('franchise_documents', ['id' => $document->id, 'reviewed_by' => $admin->id]);
        $application->documents()->update(['reviewed_at' => now(), 'reviewed_by' => $admin->id]);
        $this->approveThroughReview($application, 'Requirements complete.')->assertOk()->assertJsonPath('application.status', 'approved');
        $this->assertDatabaseHas('franchise_applications', ['id' => $application->id, 'status' => 'approved', 'reviewed_by' => $admin->id]);
        $this->assertDatabaseHas('franchise_events', ['franchise_application_id' => $application->id, 'action' => 'Department Head decision: approved']);
        $this->actingAs($client)->getJson('/api/franchise/applications')->assertOk()->assertJsonPath('applications.0.review_notes', 'Requirements complete.');
    }

    public function test_clients_cannot_approve_applications_or_mark_documents_reviewed(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $response = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated();
        $this->patchJson('/api/admin/applications/'.$response->json('application.id'), ['status' => 'approved'])->assertForbidden();
        $this->patchJson('/api/admin/franchise-documents/'.$response->json('application.documents.0.id'), ['reviewed' => true])->assertForbidden();
        $this->assertDatabaseHas('franchise_applications', ['id' => $response->json('application.id'), 'status' => 'pending']);
    }

    public function test_application_detail_endpoint_loads_only_for_its_owner_or_an_admin(): void
    {
        $client = User::factory()->approved()->create();
        $application = FranchiseApplication::factory()->for($client, 'user')->create();
        $url = '/api/franchise/applications/'.$application->reference;
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($client)->getJson($url)->assertOk()->assertJsonPath('application.reference', $application->reference);
        $this->actingAs(User::factory()->approved()->create())->getJson($url)->assertNotFound();
        $this->actingAs(User::factory()->admin()->create())->getJson($url)->assertOk();
        $this->getJson('/api/franchise/applications/FR-UNKNOWN')->assertNotFound();
    }

    public function test_document_audit_keeps_every_review_response_and_file_version(): void
    {
        Storage::fake('local');
        $this->freezeTime();
        $client = User::factory()->approved()->create();
        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated();
        $application = FranchiseApplication::findOrFail($created->json('application.id'));
        $document = $application->documents()->firstOrFail();
        $initialPath = $document->path;
        $admin = User::factory()->admin()->create();
        $reviewUrl = '/api/admin/franchise-documents/'.$document->uuid;
        $respondUrl = '/api/franchise/documents/'.$document->uuid.'/respond';

        foreach ([1, 2, 3] as $round) {
            $this->travel(1)->minutes();
            $this->actingAs($admin)->patchJson($reviewUrl, ['status' => 'nc', 'notice' => 'Correction '.$round])->assertOk();
            $this->travel(1)->minutes();
            $response = ['explanation' => 'Response '.$round];
            if ($round !== 2) {
                $response['upload'] = $this->document($client, $document->key);
                FranchiseDocument::where('uuid', $response['upload'])->update(['original_name' => 'replacement-'.$round.'.pdf']);
            }
            $this->actingAs($client)->postJson($respondUrl, $response)->assertOk();
        }
        $this->travel(1)->minutes();
        $this->actingAs($admin)->patchJson($reviewUrl, ['status' => 'approved'])->assertOk();
        $detail = $this->getJson('/api/franchise/applications/'.$application->reference)->assertOk();
        $saved = collect($detail->json('application.documents'))->firstWhere('id', $document->uuid);
        $trail = $saved['audit_trail'];
        $this->assertSame(3, $saved['resubmission_count']);
        $this->assertSame(['submitted', 'nc', 'resubmitted', 'nc', 'resubmitted', 'nc', 'resubmitted', 'approved'], array_column($trail, 'action'));
        $this->assertSame([1, 1, 2, 2, 2, 2, 3, 3], array_column($trail, 'version'));
        $this->assertSame($client->name, $trail[0]['actor']);
        $this->assertSame($admin->name, $trail[1]['actor']);
        $this->assertSame('Correction 1', $trail[2]['notice']);
        $this->assertSame('Response 2', $trail[4]['explanation']);
        $this->assertFalse($trail[4]['replacement']);
        $this->assertSame('replacement-3.pdf', $trail[6]['filename']);
        $this->assertSame($created->json('application.created_at'), $saved['submitted_at']);
        foreach ($trail as $entry) {
            $this->assertArrayNotHasKey('path', $entry);
            $this->assertArrayNotHasKey('previous_path', $entry);
        }
        Storage::disk('local')->assertExists($initialPath);
        $this->get($trail[0]['url'])->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get($trail[2]['url'])->assertOk();
        $this->get($trail[6]['url'])->assertOk();
        $this->assertDatabaseHas('franchise_events', ['franchise_application_id' => $application->id, 'action' => 'Document resubmitted (#3)', 'actor_id' => $client->id]);
        $this->assertCount(8, $document->fresh()->audit_trail);
        $this->actingAs($client)->get($trail[0]['url'])->assertOk();
        $this->actingAs(User::factory()->approved()->create())->get($trail[0]['url'])->assertNotFound();
        $this->actingAs($admin)->get('/api/franchise/documents/'.$document->uuid.'/versions/unknown')->assertNotFound();
        $otherDocument = $application->documents()->where('id', '!=', $document->id)->firstOrFail();
        $this->get('/api/franchise/documents/'.$otherDocument->uuid.'/versions/'.$trail[0]['id'])->assertNotFound();
    }

    public function test_legacy_response_history_is_visible_and_preserved_when_review_continues(): void
    {
        Storage::fake('local');
        $this->freezeTime();
        $client = User::factory()->approved()->create();
        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated();
        $application = FranchiseApplication::findOrFail($created->json('application.id'));
        $document = $application->documents()->firstOrFail();
        $oldPath = $document->path;
        Storage::disk('local')->put('legacy-replacement.pdf', "%PDF-1.4\n%%EOF");
        $document->audit_trail = null;
        $document->response_history = [['notice' => 'Legacy correction', 'explanation' => 'Legacy response', 'at' => now()->addMinute()->toIso8601String(), 'previous_path' => $oldPath, 'previous_name' => 'initial.pdf']];
        $document->path = 'legacy-replacement.pdf';
        $document->original_name = 'legacy-replacement.pdf';
        $document->review_status = 'resubmitted';
        $document->save();
        $response = $this->getJson('/api/franchise/applications/'.$application->reference)->assertOk();
        $saved = collect($response->json('application.documents'))->firstWhere('id', $document->uuid);
        $this->assertSame(1, $saved['resubmission_count']);
        $this->assertSame('Legacy correction', $saved['audit_trail'][1]['notice']);
        $this->get($saved['audit_trail'][0]['url'])->assertOk();
        $this->travel(2)->minutes();
        $this->actingAs(User::factory()->admin()->create())->patchJson('/api/admin/franchise-documents/'.$document->uuid, ['status' => 'approved'])->assertOk();
        $this->assertSame(['submitted', 'resubmitted', 'approved'], array_column($document->fresh()->audit_trail, 'action'));
        $this->assertSame('Legacy response', $document->fresh()->audit_trail[1]['explanation']);
    }

    public function test_nc_notice_replacement_and_admin_resolution_are_persisted(): void
    {
        Storage::fake('local');
        $this->freezeTime();
        $this->postJson('/api/franchise/documents/unknown/respond', ['explanation' => 'Guest response.'])->assertUnauthorized();
        $client = User::factory()->approved()->create();
        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated();
        $application = FranchiseApplication::findOrFail($created->json('application.id'));
        $document = $application->documents()->firstOrFail();
        $oldPath = $document->path;
        $reviewUrl = '/api/admin/franchise-documents/'.$document->uuid;
        $replyUrl = '/api/franchise/documents/'.$document->uuid.'/respond';
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->patchJson($reviewUrl, ['status' => 'nc'])->assertUnprocessable();
        $this->patchJson($reviewUrl, ['status' => 'nc', 'notice' => 'The image is unclear. Upload a readable copy.'])->assertOk();
        $this->assertDatabaseHas('franchise_applications', ['id' => $application->id, 'status' => 'revision']);
        $this->actingAs($client)->getJson('/api/franchise/applications/'.$application->reference)->assertJsonPath('application.documents.0.review_status', 'nc')->assertJsonPath('application.documents.0.notice', 'The image is unclear. Upload a readable copy.');
        $upload = $this->document($client, $document->key);
        $replacement = FranchiseDocument::where('uuid', $upload)->firstOrFail();
        $this->postJson($replyUrl, ['upload' => $upload, 'explanation' => 'Here is a clearer copy.'])->assertOk();
        $document->refresh();
        $this->assertSame('resubmitted', $document->review_status);
        $this->assertSame($replacement->path, $document->path);
        $this->assertNull($document->reviewed_at);
        Storage::disk('local')->assertExists($oldPath);
        $this->assertSame($oldPath, $document->response_history[0]['previous_path']);
        $this->assertDatabaseMissing('franchise_documents', ['uuid' => $upload]);
        $this->assertDatabaseHas('franchise_applications', ['id' => $application->id, 'status' => 'in_review']);
        $this->actingAs($admin)->patchJson('/api/admin/applications/'.$application->id, ['status' => 'approved'])->assertUnprocessable();
        $this->patchJson($reviewUrl, ['status' => 'approved'])->assertOk();
        $this->assertNotNull($document->fresh()->reviewed_at);
        $this->actingAs($client)->getJson('/api/franchise/applications/'.$application->reference)->assertJsonPath('application.documents.0.review_status', 'approved')->assertJsonPath('application.documents.0.notice', null);
    }

    public function test_compliance_responses_require_owner_notice_and_valid_replacement(): void
    {
        Storage::fake('local');
        $this->freezeTime();
        $this->postJson('/api/franchise/documents/unknown/respond', ['explanation' => 'Guest response.'])->assertUnauthorized();
        $client = User::factory()->approved()->create();
        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated();
        $application = FranchiseApplication::findOrFail($created->json('application.id'));
        $documents = $application->documents()->take(2)->get();
        $document = $documents[0];
        $url = '/api/franchise/documents/'.$document->uuid.'/respond';
        $this->postJson($url, ['explanation' => 'A reply without a notice.'])->assertUnprocessable();
        $admin = User::factory()->admin()->create();
        foreach ($documents as $item) {
            $this->actingAs($admin)->patchJson('/api/admin/franchise-documents/'.$item->uuid, ['status' => 'nc', 'notice' => 'Missing information.'])->assertOk();
        }
        $other = User::factory()->approved()->create();
        $foreignUpload = $this->document($other, $document->key);
        $this->actingAs($other)->postJson($url, ['explanation' => 'Not my application.'])->assertNotFound();
        $this->actingAs($client)->postJson($url, [])->assertUnprocessable();
        $this->postJson($url, ['upload' => $foreignUpload])->assertUnprocessable();
        $assigned = $documents[1]->uuid;
        $this->postJson($url, ['upload' => $assigned])->assertUnprocessable();
        $expired = $this->document($client, $document->key);
        FranchiseDocument::where('uuid', $expired)->update(['created_at' => now()->subDays(3)]);
        $this->postJson($url, ['upload' => $expired])->assertUnprocessable();
        $wrongKey = $this->document($client, 'orcr');
        $this->postJson($url, ['upload' => $wrongKey])->assertUnprocessable();
        $this->postJson($url, ['explanation' => 'The missing information is on page two.'])->assertOk();
        $this->assertSame('resubmitted', $document->fresh()->review_status);
        $this->assertDatabaseHas('franchise_applications', ['id' => $application->id, 'status' => 'revision']);
        $this->postJson($url, ['explanation' => 'Duplicate response.'])->assertUnprocessable();
        $this->actingAs($admin)->postJson($url, ['explanation' => 'Administrator cannot respond as client.'])->assertForbidden();
    }

    public function test_cleanup_removes_only_expired_unsubmitted_files(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $expiredId = $this->document($client, 'insurance');
        $expired = FranchiseDocument::where('uuid', $expiredId)->firstOrFail();
        $expired->created_at = now()->subDays(3);
        $expired->save();
        $recentId = $this->document($client, 'dep');
        $this->artisan('franchise:prune-uploads')->assertSuccessful();
        $this->assertDatabaseMissing('franchise_documents', ['uuid' => $expiredId]);
        $this->assertDatabaseHas('franchise_documents', ['uuid' => $recentId]);
        Storage::disk('local')->assertMissing($expired->path);
        Storage::disk('local')->assertExists(FranchiseDocument::where('uuid', $recentId)->firstOrFail()->path);
    }

    public function test_new_franchise_requires_inactive_route_and_rechecks_status_after_draft_selection(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $this->actingAs($client);
        $payload = $this->payload($client);
        DB::table('franchise_routes')->where('code', 'B6')->update(['status' => 'active']);
        $this->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('route_code');
        $this->assertDatabaseCount('franchise_applications', 0);
        $this->assertSame(0, FranchiseDocument::whereNotNull('franchise_application_id')->count());
        DB::table('franchise_routes')->where('code', 'B6')->update(['status' => 'inactive']);
        $created = $this->postJson('/api/franchise/applications', $payload)->assertCreated();
        DB::table('franchise_routes')->where('code', 'B6')->update(['status' => 'active']);
        $this->postJson('/api/franchise/applications', $payload)->assertOk()->assertJsonPath('application.id', $created->json('application.id'));
        $this->assertDatabaseCount('franchise_applications', 1);
    }

    public function test_administrator_can_add_franchise_units_with_documents_and_authorization_limits(): void
    {
        Storage::fake('local');
        DB::table('franchise_routes')->where('code', 'B6')->update(['authorized_units' => 2]);
        $client = User::factory()->approved()->create();
        $application = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated()->json('application');
        $this->actingAs(User::factory()->approved()->create(['role' => 'inspector']))->patchJson('/api/admin/applications/'.$application['id'], ['status' => 'approved'])->assertForbidden();
        $evaluator = User::factory()->admin()->create();
        $this->actingAs($evaluator)->getJson('/api/franchise/applications')->assertOk()->assertJsonCount(1, 'applications');
        $this->getJson('/api/franchise/applications/'.$application['reference'])->assertOk();
        $file = fn () => UploadedFile::fake()->createWithContent('orcr.pdf', "%PDF-1.4\n%%EOF");
        $path = '/api/admin/applications/'.$application['id'];
        $this->post($path.'/units', ['mv' => 'MV-2', 'plate' => 'PLATE-2', 'orcr' => $file()], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('application.unit_count', 2)->assertJsonPath('application.units.1.body', 'B6-002');
        $this->post($path.'/units', ['mv' => 'MV-3', 'plate' => 'PLATE-3', 'orcr' => $file()], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('franchise_units', 2);
        $this->patchJson($path, ['status' => 'approved'])->assertUnprocessable();
        $documents = $this->getJson('/api/franchise/applications/'.$application['reference'])->json('application.documents');
        foreach ($documents as $document) {
            $this->get($document['url'])->assertOk();
            $this->patchJson('/api/admin/franchise-documents/'.$document['id'], ['status' => 'approved'])->assertOk();
        }
        $this->approveThroughReview(FranchiseApplication::findOrFail((int) basename($path)))->assertOk()->assertJsonPath('application.status', 'approved');
        $this->post($path.'/units', ['mv' => 'MV-4', 'plate' => 'PLATE-4', 'orcr' => $file()], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->postJson('/api/admin/transport-routes/B6/units', ['mv' => 'EX-MV', 'body' => 'EX-BODY', 'plate' => 'EX-PLATE'])->assertOk();
        $this->actingAs($client)->post($path.'/units', ['mv' => 'MV-5', 'plate' => 'PLATE-5', 'orcr' => $file()], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_evaluators_can_only_mark_documents_reviewed_or_needs_correction(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $record = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated()->json('application');
        $document = FranchiseDocument::where('uuid', $record['documents'][0]['id'])->firstOrFail();
        $path = '/api/admin/franchise-documents/'.$document->uuid;
        $evaluator = User::factory()->approved()->create(['role' => 'evaluator']);
        $this->actingAs($evaluator);
        foreach ([['status' => 'pending'], ['status' => 'approved'], ['reviewed' => false]] as $payload) {
            $this->patchJson($path, $payload)->assertForbidden();
            $this->assertNull($document->fresh()->reviewed_at);
        }
        $this->patchJson($path, ['status' => 'reviewed'])->assertOk();
        $this->assertSame('reviewed', $document->fresh()->review_status);
        $this->assertNotNull($document->fresh()->reviewed_at);
        $this->patchJson($path, ['status' => 'nc'])->assertUnprocessable();
        $this->patchJson($path, ['status' => 'nc', 'notice' => 'Upload a clearer copy.'])->assertOk();
        $this->assertSame('nc', $document->fresh()->review_status);
        $this->assertSame('Upload a clearer copy.', $document->fresh()->notice);
        $this->assertNull($document->fresh()->reviewed_at);
    }

    public function test_evaluator_can_evaluate_and_endorse_new_franchises_but_cannot_act_beyond_endorsement(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $record = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated()->json('application');
        $evaluator = User::factory()->approved()->create(['role' => 'evaluator']);
        $this->actingAs($evaluator);
        $path = '/api/admin/applications/'.$record['id'];
        $this->postJson($path.'/units', [])->assertForbidden();
        $this->patchJson($path, ['status' => 'approved'])->assertForbidden();
        $this->patchJson($path, ['status' => 'rejected', 'review_notes' => 'Rejected'])->assertForbidden();
        $this->patchJson($path.'/processing-stage', ['processing_stage' => 'endorsed'])->assertUnprocessable();
        $this->patchJson($path, ['status' => 'in_review'])->assertOk()->assertJsonPath('application.processing.evaluator.id', $evaluator->id);
        $this->patchJson($path.'/processing-stage', ['processing_stage' => 'endorsed'])->assertUnprocessable();
        foreach ($record['documents'] as $document) {
            $this->patchJson('/api/admin/franchise-documents/'.$document['id'], ['status' => 'reviewed'])->assertOk();
        }
        $this->patchJson($path.'/processing-stage', ['processing_stage' => 'endorsed'])->assertOk()->assertJsonPath('application.processing.stage', 'endorsed');
        $this->patchJson($path.'/processing-stage', ['processing_stage' => 'department_approval'])->assertForbidden();
        $this->patchJson($path.'/processing-stage', ['processing_stage' => 'evaluating'])->assertForbidden();
        foreach (['in_review', 'revision', 'approved'] as $status) {
            $this->patchJson($path, ['status' => $status, 'review_notes' => 'Change'])->assertForbidden();
        }
        $this->patchJson('/api/admin/franchise-documents/'.$record['documents'][0]['id'], ['status' => 'nc', 'notice' => 'Change'])->assertForbidden();
        $this->getJson('/api/franchise/applications/'.$record['reference'])->assertOk()->assertJsonPath('application.processing.stage', 'endorsed');
        $this->actingAs(User::factory()->admin()->create())->patchJson($path.'/processing-stage', ['processing_stage' => 'department_approval'])->assertUnprocessable();
        $this->patchJson($path.'/processing-stage', ['processing_stage' => 'preparing_authority'])->assertOk()->assertJsonPath('application.events.0.action', 'Preparation of Provisional Authority');
        $this->recordDepartmentApproval(FranchiseApplication::findOrFail((int) basename($path)))->assertOk();
        $this->patchJson($path.'/processing-stage', ['processing_stage' => 'complied'])->assertOk()->assertJsonPath('application.status', 'approved');
    }

    public function test_application_completion_time_is_preserved_and_a_head_cannot_bypass_final_review(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $record = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated()->json('application');
        $this->actingAs(User::factory()->admin()->create());
        foreach ($record['documents'] as $document) {
            $this->patchJson('/api/admin/franchise-documents/'.$document['id'], ['status' => 'approved'])->assertOk();
        }
        $application = FranchiseApplication::findOrFail($record['id']);
        $this->travel(2)->days();
        $this->approveThroughReview($application)->assertOk();
        $completed = $application->fresh()->completed_at;
        $this->assertNotNull($completed);
        $this->travel(1)->hours();
        $this->patchJson('/api/admin/applications/'.$application->id, ['status' => 'approved', 'review_notes' => 'Overwrite decision.'])->assertForbidden();
        $this->patchJson('/api/admin/applications/'.$application->id, ['status' => 'in_review'])->assertUnprocessable();
        $this->assertTrue($completed->equalTo($application->fresh()->completed_at));
        $this->assertSame('Requirements complete.', $application->fresh()->review_notes);
    }
}
