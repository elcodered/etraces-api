<?php

namespace Tests\Feature;

use App\Models\FranchiseDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class FranchiseDraftTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function payload(): array
    {
        return ['submission_key' => (string) Str::uuid(), 'step' => 1, 'route_code' => '', 'unit_count' => '1', 'franchise_number' => '', 'confirmed_dropped_units' => [], 'units' => [['id' => 1, 'mv' => '', 'body' => '123', 'plate' => '', 'replacement' => ['mv' => '', 'body' => '123', 'plate' => '']]], 'uploads' => []];
    }

    private function document(User $user, string $key): FranchiseDocument
    {
        $uuid = (string) Str::uuid();
        $path = 'draft-tests/'.$uuid.'.pdf';
        Storage::disk('local')->put($path, "%PDF-1.4\n%%EOF");

        return FranchiseDocument::create(['uuid' => $uuid, 'user_id' => $user->id, 'key' => $key, 'path' => $path, 'original_name' => $key.'.pdf', 'mime_type' => 'application/pdf', 'size' => 14]);
    }

    public function test_incomplete_progress_is_saved_and_restored_without_submitting(): void
    {
        $client = User::factory()->approved()->create();
        $data = $this->payload();
        $this->actingAs($client)->putJson('/api/franchise/drafts/new', $data)->assertOk();
        $this->getJson('/api/franchise/drafts/new')->assertOk()->assertJsonPath('draft.id', $data['submission_key'])->assertJsonPath('draft.payload.step', 1)->assertJsonPath('draft.payload.units.0.body', '123');
        $data['step'] = 2;
        $data['units'][0]['mv'] = 'Updated MV';
        $this->putJson('/api/franchise/drafts/new', $data)->assertOk();
        $this->getJson('/api/franchise/drafts/new')->assertJsonPath('draft.payload.units.0.mv', 'Updated MV')->assertJsonPath('draft.payload.step', 2);
        $this->getJson('/api/franchise/drafts')->assertOk()->assertJsonCount(1, 'drafts')->assertJsonPath('drafts.0.application_type', 'new');
        $this->getJson('/api/franchise/applications')->assertJsonCount(0, 'applications');
        $this->assertDatabaseCount('franchise_drafts', 1);
        $this->assertDatabaseCount('franchise_applications', 0);
    }

    public function test_saved_files_survive_cleanup_and_are_restored_after_two_days(): void
    {
        Storage::fake('local');
        $this->freezeTime();
        $client = User::factory()->approved()->create();
        $document = $this->document($client, 'orcr');
        $data = $this->payload();
        $data['uploads']['orcr-1'] = [$document->uuid];
        $this->actingAs($client)->putJson('/api/franchise/drafts/renewal', $data)->assertOk();
        $this->travel(3)->days();
        $this->artisan('franchise:prune-uploads')->assertSuccessful();
        Storage::disk('local')->assertExists($document->path);
        $this->getJson('/api/franchise/drafts/renewal')->assertJsonPath('draft.payload.files.orcr-1.0.id', $document->uuid)->assertJsonPath('draft.payload.files.orcr-1.0.name', 'orcr.pdf');
        $data['uploads'] = [];
        $this->putJson('/api/franchise/drafts/renewal', $data)->assertOk();
        $this->assertNull($document->fresh()->draft_uuid);
        $this->artisan('franchise:prune-uploads')->assertSuccessful();
        Storage::disk('local')->assertExists($document->path);
        $this->travel(3)->days();
        $this->artisan('franchise:prune-uploads')->assertSuccessful();
        Storage::disk('local')->assertMissing($document->path);
    }

    public function test_drafts_and_documents_are_private_to_the_client(): void
    {
        Storage::fake('local');
        $data = $this->payload();
        $this->getJson('/api/franchise/drafts')->assertUnauthorized();
        $this->putJson('/api/franchise/drafts/new', $data)->assertUnauthorized();
        $client = User::factory()->approved()->create();
        $document = $this->document($client, 'insurance');
        $data['uploads']['insurance'] = [$document->uuid];
        $this->actingAs($client)->putJson('/api/franchise/drafts/new', $data)->assertOk();
        $this->actingAs(User::factory()->approved()->create())->getJson('/api/franchise/drafts')->assertJsonCount(0, 'drafts');
        $this->getJson('/api/franchise/drafts/new')->assertJsonPath('draft', null);
        $this->putJson('/api/franchise/drafts/new', $data)->assertNotFound();
        $foreign = $this->payload();
        $foreign['uploads'] = $data['uploads'];
        $this->putJson('/api/franchise/drafts/new', $foreign)->assertUnprocessable();
        $this->assertDatabaseHas('franchise_drafts', ['uuid' => $data['submission_key'], 'user_id' => $client->id]);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/franchise/drafts')->assertForbidden();
        $this->actingAs(User::factory()->create())->putJson('/api/franchise/drafts/new', $this->payload())->assertForbidden();
    }

    public function test_invalid_drafts_do_not_overwrite_saved_progress(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create();
        $data = $this->payload();
        $this->actingAs($client)->putJson('/api/franchise/drafts/new', $data)->assertOk();
        $this->putJson('/api/franchise/drafts/renewal', $data)->assertNotFound();
        $this->putJson('/api/franchise/drafts/new', $this->payload())->assertConflict();
        $document = $this->document($client, 'insurance');
        $data['uploads']['orcr-1'] = [$document->uuid];
        $this->putJson('/api/franchise/drafts/new', $data)->assertUnprocessable();
        $data['uploads'] = ['insurance' => [$document->uuid], 'insurance-1' => [$document->uuid]];
        $this->putJson('/api/franchise/drafts/new', $data)->assertUnprocessable();
        $data['step'] = 8;
        $this->putJson('/api/franchise/drafts/new', $data)->assertUnprocessable()->assertJsonValidationErrors('step');
        $this->getJson('/api/franchise/drafts/unknown')->assertNotFound();
        $this->getJson('/api/franchise/drafts/new')->assertJsonPath('draft.payload.step', 1)->assertJsonPath('draft.payload.uploads', []);
        $this->assertDatabaseCount('franchise_drafts', 1);
    }

    public function test_submission_claims_older_saved_documents_and_removes_the_draft(): void
    {
        Storage::fake('local');
        $this->freezeTime();
        $client = User::factory()->approved()->create();
        $draft = $this->payload();
        $draft['route_code'] = 'B6';
        $draft['franchise_number'] = 'ORD-123';
        $draft['step'] = 3;
        $uploads = [];
        foreach (['orcr', 'insurance', 'vehicleInspection', 'approvedFranchise'] as $key) {
            $uploads[$key] = $this->document($client, $key);
            $draft['uploads'][$key === 'approvedFranchise' ? $key : $key.'-1'] = [$uploads[$key]->uuid];
        }
        $this->actingAs($client)->putJson('/api/franchise/drafts/dropping_substitution', $draft)->assertOk();
        $this->travel(3)->days();
        $this->artisan('franchise:prune-uploads')->assertSuccessful();
        $submitted = ['submission_key' => $draft['submission_key'], 'application_type' => 'dropping_substitution', 'route_code' => 'B6', 'franchise_number' => 'ORD-123', 'unit_count' => 1, 'units' => [['mv' => 'OLD-MV', 'body' => '123', 'plate' => 'OLD-PLATE', 'replacement' => ['mv' => 'NEW-MV', 'body' => '123', 'plate' => 'NEW-PLATE'], 'orcr' => $uploads['orcr']->uuid, 'insurance' => $uploads['insurance']->uuid, 'vehicleInspection' => $uploads['vehicleInspection']->uuid]], 'documents' => ['approvedFranchise' => [$uploads['approvedFranchise']->uuid]]];
        $this->postJson('/api/franchise/applications', $submitted)->assertCreated()->assertJsonCount(4, 'application.documents');
        $this->assertDatabaseCount('franchise_drafts', 0);
        $this->assertDatabaseCount('franchise_applications', 1);
        $this->assertSame(4, FranchiseDocument::whereNotNull('franchise_application_id')->whereNull('draft_uuid')->count());
        $this->putJson('/api/franchise/drafts/dropping_substitution', $draft)->assertConflict();
        foreach ($uploads as $document) {
            Storage::disk('local')->assertExists($document->path);
        }
    }
}
