<?php

namespace Tests\Feature;

use App\Models\FranchiseApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ApplicationReviewWorkflowTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function application(string $type = 'new'): FranchiseApplication
    {
        Storage::fake('local');
        $application = FranchiseApplication::factory()->create(['application_type' => $type, 'processing_stage' => 'endorsed', 'status' => 'in_review']);
        Storage::disk('local')->put('review/document.pdf', '%PDF-1.4 test');
        $document = $application->documents()->create(['uuid' => Str::uuid(), 'user_id' => $application->user_id, 'key' => 'operationalList', 'path' => 'review/document.pdf', 'original_name' => 'units.pdf', 'mime_type' => 'application/pdf', 'size' => 20]);
        $document->reviewed_at = now();
        $document->review_status = 'reviewed';
        $document->save();

        return $application;
    }

    private function reviewHead(): User
    {
        return User::factory()->admin()->create();
    }

    private function department(): User
    {
        return User::factory()->approved()->create(['role' => 'department_head']);
    }

    private function action(User $actor, FranchiseApplication $application, array $data): TestResponse
    {
        return $this->actingAs($actor)->patchJson('/api/admin/applications/'.$application->id.'/review-workflow', [
            'version' => $application->fresh()->review_workflow['version'] ?? 0, 'reason' => 'Recorded review reason.', ...$data,
        ]);
    }

    public function test_department_can_override_a_recommendation_without_erasing_it(): void
    {
        $application = $this->application();
        $head = $this->reviewHead();
        $department = $this->department();
        $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'returned', 'reason' => 'Recommend a clearer service plan.'])->assertOk()
            ->assertJsonPath('application.status', 'in_review');
        $recommendation = $application->fresh()->review_workflow['history'][0];
        $this->actingAs($head)->patchJson('/api/admin/applications/'.$application->id.'/processing-stage', ['processing_stage' => 'preparing_authority'])->assertOk();
        $this->action($department, $application, ['action' => 'decision', 'outcome' => 'approved', 'reason' => 'Supporting evidence already resolves the concern.'])->assertOk()
            ->assertJsonPath('application.processing.stage', 'department_approval');
        $state = $application->fresh()->review_workflow;
        $this->assertSame($recommendation, $state['history'][0]);
        $this->assertTrue($state['history'][1]['changes_recommendation']);
        $this->assertSame($recommendation['id'], $state['history'][1]['recommendation_id']);
        $this->assertSame($department->id, $state['history'][1]['actor_id']);
        $this->assertSame('department_head', $state['history'][1]['role']);
        $this->assertNotEmpty($state['history'][1]['at']);
        $this->actingAs($head)->patchJson('/api/admin/applications/'.$application->id.'/processing-stage', ['processing_stage' => 'complied'])->assertOk()->assertJsonPath('application.status', 'approved');
        $this->actingAs($application->user)->getJson('/api/franchise/applications/'.$application->reference)->assertOk()
            ->assertJsonPath('application.review_workflow.history.1.reason', 'Supporting evidence already resolves the concern.');
    }

    public function test_cooperative_can_comply_with_routed_department_corrections_and_return_for_a_new_review(): void
    {
        $application = $this->application();
        $head = $this->reviewHead();
        $department = $this->department();
        $document = $application->documents()->first();
        $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'approved'])->assertOk();
        $this->action($department, $application, ['action' => 'decision', 'outcome' => 'returned', 'reason' => 'Clarify the unit list.'])->assertOk();
        $this->action($head, $application, ['action' => 'route', 'target' => 'cooperative', 'reason' => 'Upload the corrected unit list or explain the listed units.', 'documents' => [$document->uuid]])->assertOk()
            ->assertJsonPath('application.review_workflow.correction.status', 'with_cooperative')->assertJsonPath('application.review_workflow.round', 2);
        $client = $application->user;
        $this->actingAs($client)->postJson('/api/franchise/applications/'.$application->reference.'/compliance', ['version' => 3, 'reason' => 'Please review.'])->assertUnprocessable();
        $this->postJson('/api/franchise/documents/'.$document->uuid.'/respond', ['explanation' => 'The units are listed by their registered plate numbers.'])->assertOk();
        $this->assertSame('revision', $application->fresh()->status);
        $this->postJson('/api/franchise/applications/'.$application->reference.'/compliance', ['version' => 3, 'reason' => 'Responded to the unit list correction.'])->assertOk()
            ->assertJsonPath('application.status', 'in_review')->assertJsonPath('application.review_workflow.correction.status', 'with_evaluator');
        $evaluator = User::factory()->approved()->create(['role' => 'evaluator']);
        $this->actingAs($evaluator)->patchJson('/api/admin/franchise-documents/'.$document->uuid, ['status' => 'reviewed'])->assertOk();
        $this->patchJson('/api/admin/applications/'.$application->id.'/processing-stage', ['processing_stage' => 'endorsed'])->assertOk();
        $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'approved', 'reason' => 'The correction is complete.'])->assertOk();
        $this->action($department, $application, ['action' => 'decision', 'outcome' => 'disapproved', 'reason' => 'The revised submission still does not satisfy the requirement.'])->assertOk()->assertJsonPath('application.status', 'rejected');
        $history = $application->fresh()->review_workflow['history'];
        $this->assertSame(['recommendation', 'decision', 'route', 'compliance', 'recommendation', 'decision'], array_column($history, 'type'));
        $this->assertSame(['approved', 'returned', 'approved', 'disapproved'], array_values(array_filter(array_column($history, 'outcome'))));
        $this->assertSame('Clarify the unit list.', $history[1]['reason']);
        $this->assertSame($client->id, $history[3]['actor_id']);
        $this->assertSame('reviewed', $document->fresh()->review_status);
        $this->assertGreaterThanOrEqual(3, count($document->fresh()->audit_trail));
    }

    public function test_corrections_can_be_routed_back_to_an_evaluator_without_requiring_client_compliance(): void
    {
        $application = $this->application();
        $head = $this->reviewHead();
        $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'approved'])->assertOk();
        $this->action($this->department(), $application, ['action' => 'decision', 'outcome' => 'returned'])->assertOk();
        $this->action($head, $application, ['action' => 'route', 'target' => 'evaluator', 'reason' => 'Recheck the route allocation.'])->assertOk()
            ->assertJsonPath('application.status', 'in_review')->assertJsonPath('application.processing.stage', 'evaluating');
        $evaluator = User::factory()->approved()->create(['role' => 'evaluator']);
        $this->actingAs($evaluator)->patchJson('/api/admin/franchise-documents/'.$application->documents()->first()->uuid, ['status' => 'reviewed'])->assertOk();
        $this->actingAs($application->user)->postJson('/api/franchise/applications/'.$application->reference.'/compliance', ['version' => 3, 'reason' => 'Nothing requested.'])->assertUnprocessable();
    }

    public function test_only_the_department_head_can_decide_and_the_combined_head_can_recommend_and_route(): void
    {
        $application = $this->application();
        $head = $this->reviewHead();
        $department = $this->department();
        $this->assertSame('admin', $department->access_role);
        $this->assertSame('department_head', $department->review_role);
        $this->assertSame('review_head', $head->review_role);
        $this->action($head, $application, ['action' => 'decision', 'outcome' => 'approved'])->assertForbidden();
        $this->action($department, $application, ['action' => 'recommendation', 'outcome' => 'approved'])->assertForbidden();
        $this->action($department, $application, ['action' => 'decision', 'outcome' => 'returned'])->assertUnprocessable();
        $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'approved'])->assertOk();
        $this->action($department, $application, ['action' => 'decision', 'outcome' => 'returned'])->assertOk();
        $this->action($department, $application, ['action' => 'route', 'target' => 'evaluator'])->assertForbidden();
        foreach (['client', 'evaluator', 'inspector', 'pacd'] as $role) {
            $this->action(User::factory()->approved()->create(['role' => $role]), $application, ['action' => 'decision', 'outcome' => 'approved'])->assertForbidden();
        }
    }

    public function test_reasons_stale_versions_and_document_ownership_are_enforced(): void
    {
        $application = $this->application();
        $head = $this->reviewHead();
        $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'approved', 'reason' => '   '])->assertUnprocessable();
        $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'approved'])->assertOk();
        $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'returned', 'version' => 0])->assertConflict();
        $this->action($this->department(), $application, ['action' => 'decision', 'outcome' => 'returned', 'reason' => ''])->assertUnprocessable();
        $this->action($this->department(), $application, ['action' => 'decision', 'outcome' => 'returned'])->assertOk();
        $this->action($head, $application, ['action' => 'route', 'target' => 'cooperative', 'documents' => [(string) Str::uuid()]])->assertUnprocessable();
        $this->assertCount(2, $application->fresh()->review_workflow['history']);
    }

    public function test_earlier_recommendations_are_preserved_when_the_head_revises_their_recommendation(): void
    {
        $application = $this->application('renewal');
        $head = $this->reviewHead();
        $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'disapproved', 'reason' => 'Initial assessment.'])->assertOk();
        $first = $application->fresh()->review_workflow['history'][0];
        $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'approved', 'reason' => 'Additional evidence checked.'])->assertOk();
        $this->action($this->department(), $application, ['action' => 'decision', 'outcome' => 'approved'])->assertOk()->assertJsonPath('application.status', 'approved');
        $this->assertSame($first, $application->fresh()->review_workflow['history'][0]);
        $this->assertCount(3, $application->fresh()->review_workflow['history']);
    }

    public function test_existing_approval_and_processing_endpoints_cannot_bypass_the_department_decision(): void
    {
        $application = $this->application();
        $head = $this->reviewHead();
        $this->actingAs($head)->patchJson('/api/admin/applications/'.$application->id, ['status' => 'approved'])->assertForbidden();
        $this->patchJson('/api/admin/applications/'.$application->id, ['status' => 'rejected', 'review_notes' => 'Bypass'])->assertForbidden();
        $application->processing_stage = 'department_approval';
        $application->save();
        $this->patchJson('/api/admin/applications/'.$application->id.'/processing-stage', ['processing_stage' => 'complied'])->assertUnprocessable();
        $this->assertSame('in_review', $application->fresh()->status);
    }

    public function test_a_failed_save_rolls_back_the_recommendation_and_event_together(): void
    {
        $application = $this->application();
        $head = $this->reviewHead();
        FranchiseApplication::saving(function (FranchiseApplication $record): void {
            if ($record->isDirty('review_workflow')) {
                throw new \RuntimeException('Simulated persistence failure.');
            }
        });
        try {
            $this->action($head, $application, ['action' => 'recommendation', 'outcome' => 'approved'])->assertStatus(500);
            $this->assertNull($application->fresh()->review_workflow);
            $this->assertSame(0, $application->events()->count());
        } finally {
            FranchiseApplication::flushEventListeners();
        }
    }
}
