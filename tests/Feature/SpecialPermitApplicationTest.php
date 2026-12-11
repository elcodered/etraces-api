<?php

namespace Tests\Feature;

use App\Models\FranchiseApplication;
use App\Models\FranchiseDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SpecialPermitApplicationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function document(User $user, string $key): string
    {
        $uuid = (string) Str::uuid();
        $path = 'special-permit-tests/'.$uuid.'.pdf';
        Storage::disk('local')->put($path, "%PDF-1.4\n%%EOF");

        return FranchiseDocument::create(['uuid' => $uuid, 'user_id' => $user->id, 'key' => $key, 'path' => $path, 'original_name' => $key.'.pdf', 'mime_type' => 'application/pdf', 'size' => 14])->uuid;
    }

    private function completionFiles(FranchiseApplication $application): void
    {
        foreach (['receipt', 'permit'] as $type) {
            $path = 'special-permit-tests/'.$application->id.'-'.$type.'.pdf';
            Storage::disk('local')->put($path, "%PDF-1.4\n%%EOF");
            DB::table('special_permit_completion_files')->insert([
                'franchise_application_id' => $application->id, 'type' => $type, 'path' => $path,
                'original_name' => $type.'.pdf', 'mime_type' => 'application/pdf', 'uploaded_by' => $application->user_id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function payload(User $user): array
    {
        $documents = [];
        foreach (['applicationLetter', 'operationalList', 'vehicleInspection'] as $key) {
            $documents[$key] = [$this->document($user, $key)];
        }

        return [
            'submission_key' => (string) Str::uuid(), 'application_type' => 'special_permit',
            'route_code' => 'G12', 'unit_count' => 2, 'operation' => 'route_modification',
            'units' => [
                ['mv' => 'MV-1', 'plate' => 'PLATE-1', 'orcr' => $this->document($user, 'orcr'), 'insurance' => $this->document($user, 'insurance')],
                ['mv' => 'MV-2', 'plate' => 'PLATE-2', 'orcr' => $this->document($user, 'orcr'), 'insurance' => $this->document($user, 'insurance')],
            ], 'documents' => $documents,
        ];
    }

    public function test_permit_catalog_is_separate_and_preserves_dissolved_routes(): void
    {
        $client = User::factory()->approved()->create();
        $this->getJson('/api/special-permit/routes')->assertUnauthorized();
        $catalog = $this->actingAs($client)->getJson('/api/special-permit/routes')->assertOk()->assertJsonCount(72, 'routes')->json('routes');
        $routes = collect($catalog)->keyBy('code');
        $this->assertSame([
            22, 43, 7, null, 73, 5, 30, 82, 8, 7, 30,
            41, 22, 40, 17, 11, 8, 12, 5, 40, 5, 11, 41,
            11, 30, 15, 25, 24, 29, 47, 5, null, null, 25, 20, 18, null, 28, 25, 16, 24, null, 11, 36, 66, 10, 264, 23, 12, 10,
            5, 7, 15, 8, 9, 31, 19, 14, 29, 22, 10, 25, 23, 23, 23, 23, 88, 95, 92, 31, 20, 20,
        ], array_column($catalog, 'authorizedUnits'));
        $this->assertSame('Barangay Mahay to Brgy. Leon Kilat (G. Flores Tricycle Terminal)', $routes['B1']['name']);
        $this->assertCount(5, collect($catalog)->where('status', 'dissolved'));
        $this->assertSame('dissolved', $routes['R14']['status']);
        $this->assertSame('dissolved', $routes['R19']['status']);
        $this->assertArrayNotHasKey('Y20', $routes->all());
        $franchiseRoutes = $this->getJson('/api/franchise/routes')->assertOk()->assertJsonCount(60, 'routes')->json('routes');
        $this->assertNotSame($routes['B1']['name'], collect($franchiseRoutes)->firstWhere('code', 'B1')['name']);
    }

    public function test_document_labels_number_units_within_each_special_permit(): void
    {
        Storage::fake('local');
        $earlierApplication = FranchiseApplication::factory()->create();
        for ($number = 1; $number <= 9; $number++) {
            $earlierApplication->units()->create(['mv' => 'EARLIER-MV-'.$number, 'body' => 'B6-'.$number, 'plate' => 'EARLIER-PLATE-'.$number]);
        }

        $client = User::factory()->approved()->create();
        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated();
        $this->assertSame('UNIT-10', $created->json('application.units.0.id'));
        $this->assertSame('UNIT-11', $created->json('application.units.1.id'));

        $application = $this->getJson('/api/franchise/applications/'.$created->json('application.reference'))->assertOk()->json('application');
        $documents = collect($application['documents'])->keyBy('key');
        foreach ([10 => 1, 11 => 2] as $unitId => $number) {
            $this->assertSame('OR/CR — unit '.$number, $documents['orcr-UNIT-'.$unitId]['label']);
            $this->assertSame('Vehicle insurance — unit '.$number, $documents['insurance-UNIT-'.$unitId]['label']);
        }
        $this->assertSame('Certificate of Roadworthiness — all units', $documents['vehicleInspection']['label']);
    }

    public static function permitReasons(): array
    {
        return [['route_modification', null], ['fleet_augmentation', null], ['both', null], ['others', 'Extend service during terminal repairs.']];
    }

    public function test_submissions_accept_the_route_limit_and_reject_an_extra_unit(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $payload['route_code'] = 'B3';
        $payload['unit_count'] = 8;
        for ($i = 3; $i <= 8; $i++) {
            $payload['units'][] = ['mv' => 'MV-'.$i, 'plate' => 'PLATE-'.$i, 'orcr' => $this->document($client, 'orcr'), 'insurance' => $this->document($client, 'insurance')];
        }
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('unit_count');
        $this->assertDatabaseCount('franchise_applications', 0);

        $payload['unit_count'] = 7;
        array_pop($payload['units']);
        $created = $this->postJson('/api/franchise/applications', $payload)->assertCreated()
            ->assertJsonPath('application.authorized_units', 7)
            ->assertJsonPath('application.units.6.body', null)
            ->assertJsonCount(7, 'application.units');
        $this->assertDatabaseHas('franchise_applications', ['id' => $created->json('application.id'), 'authorized_units' => 7]);
    }

    public static function routeLimits(): array
    {
        return [['B8', 82], ['G12', 41], ['R24', 264], ['Y18', 95], ['Y21', 31], ['Y23', 20]];
    }

    #[DataProvider('routeLimits')]
    public function test_each_zone_enforces_its_route_allocation(string $code, int $limit): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $payload['route_code'] = $code;
        $payload['unit_count'] = $limit + 1;
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('unit_count');
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    #[DataProvider('permitReasons')]
    public function test_special_permits_save_their_own_route_reason_and_units_without_assigned_numbers(string $operation, ?string $reason): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $payload['operation'] = $operation;
        $payload['reason'] = $reason;
        $payload['units'][0]['body'] = 'G12-001';
        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertCreated()
            ->assertJsonPath('application.type', 'Special Permit')
            ->assertJsonPath('application.application_type', 'special_permit')
            ->assertJsonPath('application.reference', 'SP-'.now()->format('Y').'-000001')
            ->assertJsonPath('application.route_code', 'G12')
            ->assertJsonPath('application.route_name', 'Barangay Mahogany & Baan Riverside to Langihan Tricycle Terminal')
            ->assertJsonPath('application.authorized_units', 41)
            ->assertJsonPath('application.operation', $operation)
            ->assertJsonPath('application.reason_label', config('special_permit.reasons.'.$operation))
            ->assertJsonPath('application.reason', $reason)
            ->assertJsonPath('application.units.0.body', null)
            ->assertJsonPath('application.units.1.body', null)
            ->assertJsonPath('application.units.0.route', 'G12')
            ->assertJsonCount(7, 'application.documents');
        $this->assertDatabaseHas('franchise_applications', ['id' => $created->json('application.id'), 'route_code' => null, 'special_permit_route_code' => 'G12']);
        $this->assertDatabaseHas('franchise_units', ['franchise_application_id' => $created->json('application.id'), 'mv' => $payload['units'][0]['mv'], 'body' => null]);
        $this->postJson('/api/franchise/applications', $payload)->assertOk()->assertJsonPath('application.id', $created->json('application.id'));
        $this->assertDatabaseCount('franchise_applications', 1);
        DB::table('franchise_units')->where('franchise_application_id', $created->json('application.id'))->where('mv', 'MV-1')->update(['body' => 'G12-001']);
        $this->getJson('/api/franchise/applications/'.$created->json('application.reference'))->assertOk()->assertJsonPath('application.units.0.body', null);
        $this->getJson('/api/franchise/applications/'.$created->json('application.reference'))->assertOk()->assertJsonPath('application.reason_label', config('special_permit.reasons.'.$operation));
        $this->actingAs(User::factory()->approved()->create())->getJson('/api/franchise/applications/'.$created->json('application.reference'))->assertNotFound();
    }

    public function test_special_permits_require_an_application_letter_but_incomplete_drafts_can_be_saved(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        unset($payload['documents']['applicationLetter']);
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('documents.applicationLetter');
        $this->assertDatabaseCount('franchise_applications', 0);

        $draft = [
            'submission_key' => $payload['submission_key'], 'step' => 0, 'route_code' => 'G12', 'unit_count' => '1',
            'operation' => 'route_modification', 'confirmed_dropped_units' => [], 'uploads' => [],
            'units' => [['id' => 1, 'mv' => '', 'body' => 'G12-001', 'plate' => '', 'replacement' => ['mv' => '', 'body' => '', 'plate' => '']]],
        ];
        $this->putJson('/api/franchise/drafts/special_permit', $draft)->assertOk();
        $this->getJson('/api/franchise/drafts/special_permit')->assertOk()->assertJsonCount(0, 'draft.payload.files')->assertJsonPath('draft.payload.units.0.body', null);
        $draft['step'] = 2;
        $this->putJson('/api/franchise/drafts/special_permit', $draft)->assertOk();
        $draft['step'] = 3;
        $this->putJson('/api/franchise/drafts/special_permit', $draft)->assertUnprocessable()->assertJsonValidationErrors('step');

        DB::table('franchise_drafts')->where('uuid', $draft['submission_key'])->update(['payload' => json_encode($draft, JSON_THROW_ON_ERROR)]);
        $this->getJson('/api/franchise/drafts/special_permit')->assertOk()->assertJsonPath('draft.payload.step', 2);
        $this->getJson('/api/franchise/drafts')->assertOk()->assertJsonPath('drafts.0.step', 2);
    }

    public function test_each_unit_requires_orcr_and_insurance_and_all_units_share_one_roadworthiness_certificate(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $incomplete = $payload;
        unset($incomplete['units'][0]['orcr'], $incomplete['units'][1]['insurance'], $incomplete['documents']['vehicleInspection']);
        $this->actingAs($client)->postJson('/api/franchise/applications', $incomplete)
            ->assertUnprocessable()->assertJsonValidationErrors(['units.0.orcr', 'units.1.insurance', 'documents.vehicleInspection']);

        $extraCertificate = $payload;
        $extraCertificate['documents']['vehicleInspection'][] = $this->document($client, 'vehicleInspection');
        $this->postJson('/api/franchise/applications', $extraCertificate)
            ->assertUnprocessable()->assertJsonValidationErrors('documents.vehicleInspection');
        $reusedInsurance = $payload;
        $reusedInsurance['units'][1]['insurance'] = $payload['units'][0]['insurance'];
        $this->postJson('/api/franchise/applications', $reusedInsurance)
            ->assertUnprocessable()->assertJsonValidationErrors('units.1.insurance');
        $this->assertDatabaseCount('franchise_applications', 0);

        $created = $this->postJson('/api/franchise/applications', $payload)->assertCreated();
        $application = FranchiseApplication::findOrFail($created->json('application.id'));
        $this->assertSame(2, $application->documents()->where('key', 'orcr')->whereNotNull('franchise_unit_id')->count());
        $this->assertSame(2, $application->documents()->where('key', 'insurance')->whereNotNull('franchise_unit_id')->count());
        $this->assertSame(1, $application->documents()->where('key', 'vehicleInspection')->whereNull('franchise_unit_id')->count());
        foreach ($application->units as $unit) {
            $this->assertDatabaseHas('franchise_documents', ['franchise_unit_id' => $unit->id, 'key' => 'insurance']);
        }
        $certificate = collect($created->json('application.documents'))->firstWhere('document_key', 'vehicleInspection');
        $this->assertSame('Certificate of Roadworthiness — all units', $certificate['label']);
    }

    public function test_reasons_unit_counts_and_dissolved_routes_are_validated(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        unset($payload['operation']);
        $this->actingAs($client)->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('operation');
        $payload['operation'] = 'others';
        $payload['reason'] = '   ';
        $this->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $payload['operation'] = 'unsupported';
        $this->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('operation');
        $payload['operation'] = 'both';
        foreach (['B4', 'R9', 'R10', 'R14', 'R19', 'Y20', 'INVALID'] as $code) {
            $payload['route_code'] = $code;
            $this->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('route_code');
        }
        $payload['route_code'] = 'G12';
        $payload['unit_count'] = 501;
        $this->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('unit_count');
        $payload['unit_count'] = 2;
        $payload['application_type'] = 'new';
        $this->postJson('/api/franchise/applications', $payload)->assertUnprocessable()->assertJsonValidationErrors('route_code');
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    public function test_permit_drafts_restore_reason_and_submit_into_admin_review(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $payload = $this->payload($client);
        $payload['operation'] = 'others';
        $payload['reason'] = 'Serve a temporary terminal.';
        $upload = $this->actingAs($client)->call('POST', '/api/franchise/uploads?key=applicationLetter', [], [], [], ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_DOCUMENT_NAME' => 'application-letter.pdf'], "%PDF-1.4\n%%EOF")
            ->assertCreated()->json('document.id');
        $payload['documents']['applicationLetter'] = [$upload];
        $draft = [
            'submission_key' => $payload['submission_key'], 'step' => 1, 'route_code' => 'G12', 'unit_count' => '2',
            'operation' => 'others', 'reason' => $payload['reason'], 'confirmed_dropped_units' => [], 'uploads' => [],
            'units' => [['id' => 1, 'mv' => '', 'body' => 'G12-001', 'plate' => '', 'replacement' => ['mv' => '', 'body' => '', 'plate' => '']]],
        ];
        $draft['uploads']['applicationLetter'] = [$upload];
        $draft['uploads']['insurance-1'] = [$payload['units'][0]['insurance']];
        $draft['uploads']['insurance-2'] = [$payload['units'][1]['insurance']];
        $draft['uploads']['vehicleInspection'] = $payload['documents']['vehicleInspection'];
        $this->actingAs($client)->putJson('/api/franchise/drafts/special_permit', $draft)->assertOk();
        $this->getJson('/api/franchise/drafts/special_permit')->assertOk()->assertJsonPath('draft.payload.operation', 'others')->assertJsonPath('draft.payload.reason', $payload['reason']);
        $this->getJson('/api/franchise/drafts/special_permit')->assertJsonPath('draft.payload.files.applicationLetter.0.id', $upload)->assertJsonPath('draft.payload.files.applicationLetter.0.name', 'application-letter.pdf');
        $this->getJson('/api/franchise/drafts/special_permit')->assertJsonPath('draft.payload.files.insurance-1.0.id', $payload['units'][0]['insurance'])->assertJsonPath('draft.payload.files.insurance-2.0.id', $payload['units'][1]['insurance'])->assertJsonPath('draft.payload.files.vehicleInspection.0.id', $payload['documents']['vehicleInspection'][0]);
        $this->getJson('/api/franchise/drafts/new')->assertJsonPath('draft', null);
        $created = $this->postJson('/api/franchise/applications', $payload)->assertCreated()->assertJsonCount(7, 'application.documents');
        $letter = collect($created->json('application.documents'))->firstWhere('document_key', 'applicationLetter');
        $this->assertSame('Letter of Intent or Application Letter', $letter['label']);
        $this->get($letter['url'])->assertOk();
        $this->getJson('/api/franchise/drafts/special_permit')->assertJsonPath('draft', null);
        $application = FranchiseApplication::findOrFail($created->json('application.id'));
        $this->actingAs(User::factory()->admin()->create());
        $this->getJson('/api/franchise/applications')->assertOk()->assertJsonPath('applications.0.type', 'Special Permit');
        $this->patchJson('/api/admin/applications/'.$application->id, ['status' => 'approved'])->assertUnprocessable();
        foreach ($application->documents as $document) {
            $this->patchJson('/api/admin/franchise-documents/'.$document->uuid, ['status' => 'approved'])->assertOk();
        }
        $this->completionFiles($application);
        foreach (['evaluating', 'endorsed', 'preparing_authority', 'department_approval', 'awaiting_receipt', 'verified', 'completed'] as $stage) {
            if ($stage === 'department_approval') {
                $this->recordDepartmentApproval($application)->assertOk();

                continue;
            }
            $this->patchJson('/api/admin/applications/'.$application->id.'/processing-stage', ['processing_stage' => $stage])->assertOk();
        }
        $this->getJson('/api/franchise/applications/'.$application->reference)->assertOk()->assertJsonPath('application.status', 'approved')->assertJsonPath('application.processing.stage', 'completed');
    }

    public function test_processing_steps_are_sequential_record_evaluator_and_require_documents_before_endorsement(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create(['cooperative_name' => 'Example Cooperative']);
        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated()
            ->assertJsonPath('application.processing.stage', 'submitted')->assertJsonPath('application.processing.cooperative', 'Example Cooperative');
        $id = $created->json('application.id');
        $path = '/api/admin/applications/'.$id.'/processing-stage';
        $evaluator = User::factory()->admin()->create(['name' => 'Test Evaluator']);
        $this->actingAs($evaluator);
        $this->patchJson($path, ['processing_stage' => 'completed'])->assertUnprocessable();
        $this->patchJson($path, ['processing_stage' => 'evaluating'])->assertOk()
            ->assertJsonPath('application.processing.evaluator.name', 'Test Evaluator');
        $this->patchJson($path, ['processing_stage' => 'endorsed'])->assertUnprocessable();
        $application = FranchiseApplication::findOrFail($id);
        foreach ($application->documents as $document) {
            $this->patchJson('/api/admin/franchise-documents/'.$document->uuid, ['status' => 'reviewed'])->assertOk();
        }
        $reviewer = User::factory()->admin()->create();
        $this->actingAs($reviewer);
        $this->completionFiles($application);
        foreach (['endorsed', 'preparing_authority', 'department_approval', 'awaiting_receipt', 'verified', 'completed'] as $stage) {
            ($stage === 'department_approval' ? $this->recordDepartmentApproval($application) : $this->patchJson($path, ['processing_stage' => $stage]))->assertOk()
                ->assertJsonPath('application.processing.stage', $stage)->assertJsonPath('application.processing.evaluator.id', $evaluator->id);
        }
        $this->patchJson($path, ['processing_stage' => 'completed'])->assertOk()->assertJsonCount(8, 'application.processing.history');
        $this->assertSame('approved', $application->fresh()->status);
        $this->actingAs($client)->getJson('/api/franchise/applications/'.$created->json('application.reference'))->assertOk()
            ->assertJsonPath('application.processing.stage', 'completed')->assertJsonPath('application.processing.evaluator.name', 'Test Evaluator')
            ->assertJsonCount(8, 'application.processing.history')
            ->assertJsonPath('application.events.0.note', config('special_permit.completion_message'));
    }

    public function test_only_administrators_control_special_permit_processing(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $created = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated();
        $path = '/api/admin/applications/'.$created->json('application.id').'/processing-stage';
        $this->patchJson($path, ['processing_stage' => 'evaluating'])->assertForbidden();
        $this->actingAs(User::factory()->pacd()->create())->patchJson($path, ['processing_stage' => 'evaluating'])->assertForbidden();
        $this->actingAs(User::factory()->admin()->create());
        $this->patchJson($path, ['processing_stage' => 'invalid'])->assertUnprocessable();
        $ordinary = FranchiseApplication::factory()->create(['application_type' => 'new']);
        $this->patchJson('/api/admin/applications/'.$ordinary->id.'/processing-stage', ['processing_stage' => 'evaluating'])->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();
        $this->patchJson($path, ['processing_stage' => 'evaluating'])->assertUnauthorized();
    }

    public function test_evaluator_endorses_special_permits_and_only_admin_can_continue_processing(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $record = $this->actingAs($client)->postJson('/api/franchise/applications', $this->payload($client))->assertCreated()->json('application');
        $evaluator = User::factory()->approved()->create(['role' => 'evaluator']);
        $this->actingAs($evaluator);
        foreach ($record['documents'] as $document) {
            $this->patchJson('/api/admin/franchise-documents/'.$document['id'], ['status' => 'reviewed'])->assertOk();
        }
        foreach (['evaluating', 'endorsed'] as $stage) {
            $this->patchJson('/api/admin/applications/'.$record['id'].'/processing-stage', ['processing_stage' => $stage])->assertOk();
        }
        $this->patchJson('/api/admin/applications/'.$record['id'].'/processing-stage', ['processing_stage' => 'preparing_authority'])->assertForbidden();
        $this->patchJson('/api/admin/applications/'.$record['id'], ['status' => 'approved'])->assertForbidden();
        $this->patchJson('/api/admin/applications/'.$record['id'], ['status' => 'in_review'])->assertForbidden();
        $this->patchJson('/api/admin/franchise-documents/'.$record['documents'][0]['id'], ['status' => 'pending'])->assertForbidden();
        $this->actingAs(User::factory()->admin()->create());
        $this->completionFiles(FranchiseApplication::findOrFail($record['id']));
        foreach (['preparing_authority', 'department_approval', 'awaiting_receipt', 'verified', 'completed'] as $stage) {
            $response = ($stage === 'department_approval' ? $this->recordDepartmentApproval(FranchiseApplication::findOrFail($record['id'])) : $this->patchJson('/api/admin/applications/'.$record['id'].'/processing-stage', ['processing_stage' => $stage]))->assertOk();
            if ($stage === 'preparing_authority') {
                $response->assertJsonPath('application.events.0.action', 'Preparation of Special Permit');
            }
        }
        $this->getJson('/api/franchise/applications/'.$record['reference'])->assertOk()
            ->assertJsonPath('application.status', 'approved')->assertJsonPath('application.processing.evaluator.id', $evaluator->id);
    }
}
