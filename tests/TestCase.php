<?php

namespace Tests;

use App\Models\FranchiseApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected function recordDepartmentApproval(FranchiseApplication $application, string $reason = 'Requirements complete.'): TestResponse
    {
        $head = auth()->user();
        if ($head?->review_role !== 'review_head') {
            $head = User::factory()->admin()->create();
        }
        $this->actingAs($head);
        if (in_array($application->application_type, ['new', 'special_permit'], true)) {
            $stages = ['submitted', 'evaluating', 'endorsed', 'preparing_authority'];
            $current = array_search($application->fresh()->processing_stage, $stages, true);
            if ($current !== false) {
                foreach (array_slice($stages, $current + 1) as $stage) {
                    $this->patchJson('/api/admin/applications/'.$application->id.'/processing-stage', ['processing_stage' => $stage])->assertOk();
                }
            }
        }
        $version = $application->fresh()->review_workflow['version'] ?? 0;
        $this->patchJson('/api/admin/applications/'.$application->id.'/review-workflow', ['action' => 'recommendation', 'version' => $version, 'outcome' => 'approved', 'reason' => 'Recommend approval after document checks.'])->assertOk();
        $department = User::factory()->approved()->create(['role' => 'department_head']);
        $response = $this->actingAs($department)->patchJson('/api/admin/applications/'.$application->id.'/review-workflow', ['action' => 'decision', 'version' => $version + 1, 'outcome' => 'approved', 'reason' => $reason])->assertOk();
        $this->actingAs($head);

        return $response;
    }

    protected function approveThroughReview(FranchiseApplication $application, string $reason = 'Requirements complete.'): TestResponse
    {
        $response = $this->recordDepartmentApproval($application, $reason);
        if ($application->application_type === 'new') {
            return $this->patchJson('/api/admin/applications/'.$application->id.'/processing-stage', ['processing_stage' => 'complied'])->assertOk();
        }

        return $response;
    }
}
