<?php

namespace Tests\Feature;

use App\Models\FranchiseApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EvaluatorPermissionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function createUnit(User $admin): int
    {
        DB::table('franchise_routes')->where('code', 'B1')->update(['status' => 'active']);

        return $this->actingAs($admin)->postJson('/api/admin/transport-routes/B1/units', ['plate' => 'PLATE-1', 'body' => 'BODY-1', 'mv' => 'MV-1'])->assertOk()->json('unit.id');
    }

    public function test_evaluators_add_existing_units_only_to_active_routes_and_cannot_directly_edit_or_remove(): void
    {
        $evaluator = User::factory()->approved()->create(['role' => 'evaluator']);
        DB::table('franchise_routes')->where('code', 'B1')->update(['status' => 'active']);
        DB::table('franchise_routes')->where('code', 'B2')->update(['status' => 'inactive']);
        $data = ['plate' => 'PLATE', 'body' => 'BODY', 'mv' => 'MV'];
        $path = '/api/admin/transport-routes/B1/units';
        $id = $this->actingAs($evaluator)->postJson($path, $data)->assertOk()->json('unit.id');
        $this->postJson('/api/admin/transport-routes/B2/units', ['plate' => 'P2', 'body' => 'B2', 'mv' => 'M2'])->assertForbidden();
        $this->putJson($path.'/'.$id, ['plate' => 'NEW', 'body' => 'NEW', 'mv' => 'NEW'])->assertForbidden();
        $this->deleteJson($path.'/'.$id)->assertForbidden();
        $this->assertDatabaseHas('existing_route_units', ['id' => $id, ...$data]);
        $this->assertDatabaseCount('existing_route_unit_events', 1);
    }

    public function test_edit_requests_change_nothing_until_approved_and_keep_requester_reviewer_and_audit_history(): void
    {
        $admin = User::factory()->admin()->create();
        $id = $this->createUnit($admin);
        $evaluator = User::factory()->approved()->create(['role' => 'evaluator']);
        $path = '/api/admin/transport-routes/B1/units/'.$id.'/requests';
        $data = ['action' => 'edit', 'reason' => 'Correct registration details.', 'plate' => 'NEW-PLATE', 'body' => 'NEW-BODY', 'mv' => 'NEW-MV'];
        $change = $this->actingAs($evaluator)->postJson($path, $data)->assertCreated()->json('id');
        $this->postJson($path, $data)->assertConflict();
        $this->assertDatabaseHas('existing_route_units', ['id' => $id, 'plate' => 'PLATE-1']);
        $this->assertDatabaseCount('existing_route_unit_events', 1);
        $this->patchJson('/api/admin/unit-change-requests/'.$change, ['status' => 'approved'])->assertForbidden();
        $this->getJson('/api/admin/unit-change-requests')->assertOk()->assertJsonPath('requests.data.0.requester', $evaluator->name);
        $this->actingAs(User::factory()->approved()->create(['role' => 'evaluator']))->getJson('/api/admin/unit-change-requests')->assertOk()->assertJsonPath('requests.total', 0);
        $this->actingAs($admin)->patchJson('/api/admin/unit-change-requests/'.$change, ['status' => 'approved'])->assertOk();
        $this->assertDatabaseHas('existing_route_units', ['id' => $id, 'plate' => 'NEW-PLATE', 'updated_by' => $admin->id]);
        $this->assertDatabaseHas('operational_unit_change_requests', ['id' => $change, 'status' => 'approved', 'requested_by' => $evaluator->id, 'reviewed_by' => $admin->id]);
        $this->assertDatabaseHas('existing_route_unit_events', ['unit_id' => $id, 'action' => 'updated', 'actor_id' => $admin->id]);
        $this->patchJson('/api/admin/unit-change-requests/'.$change, ['status' => 'approved'])->assertConflict();
        $this->assertDatabaseCount('existing_route_unit_events', 2);
    }

    public function test_removal_can_be_rejected_or_approved_and_never_removes_the_unit_before_approval(): void
    {
        $admin = User::factory()->admin()->create();
        $id = $this->createUnit($admin);
        $evaluator = User::factory()->approved()->create(['role' => 'evaluator']);
        $path = '/api/admin/transport-routes/B1/units/'.$id.'/requests';
        $data = ['action' => 'remove', 'reason' => 'Unit is no longer operating.'];
        $change = $this->actingAs($evaluator)->postJson($path, $data)->assertCreated()->json('id');
        $this->assertDatabaseHas('existing_route_units', ['id' => $id]);
        $this->actingAs($admin)->patchJson('/api/admin/unit-change-requests/'.$change, ['status' => 'rejected'])->assertUnprocessable();
        $this->patchJson('/api/admin/unit-change-requests/'.$change, ['status' => 'rejected', 'review_notes' => 'Verify the operator first.'])->assertOk();
        $this->assertDatabaseHas('existing_route_units', ['id' => $id]);
        $change = $this->actingAs($evaluator)->postJson($path, $data)->assertCreated()->json('id');
        $this->actingAs($admin)->patchJson('/api/admin/unit-change-requests/'.$change, ['status' => 'approved'])->assertOk();
        $this->assertDatabaseMissing('existing_route_units', ['id' => $id]);
        $this->assertDatabaseHas('existing_route_unit_events', ['unit_id' => $id, 'action' => 'removed', 'actor_id' => $admin->id]);
        $this->getJson('/api/admin/unit-change-requests?status=approved')->assertOk()->assertJsonPath('requests.data.0.before.plate', 'PLATE-1');
    }

    public function test_approval_rejects_stale_unit_snapshots_and_new_duplicate_registration_details(): void
    {
        $admin = User::factory()->admin()->create();
        $id = $this->createUnit($admin);
        $evaluator = User::factory()->approved()->create(['role' => 'evaluator']);
        $data = ['action' => 'edit', 'reason' => 'Correct record.', 'plate' => 'P2', 'body' => 'B2', 'mv' => 'M2'];
        $change = $this->actingAs($evaluator)->postJson('/api/admin/transport-routes/B1/units/'.$id.'/requests', $data)->assertCreated()->json('id');
        $this->actingAs($admin)->putJson('/api/admin/transport-routes/B1/units/'.$id, ['plate' => 'ADMIN-P', 'body' => 'ADMIN-B', 'mv' => 'ADMIN-M'])->assertOk();
        $this->patchJson('/api/admin/unit-change-requests/'.$change, ['status' => 'approved'])->assertConflict();
        $this->assertDatabaseHas('existing_route_units', ['id' => $id, 'plate' => 'ADMIN-P']);
        $this->patchJson('/api/admin/unit-change-requests/'.$change, ['status' => 'rejected', 'review_notes' => 'Outdated request.'])->assertOk();
        $change = $this->actingAs($evaluator)->postJson('/api/admin/transport-routes/B1/units/'.$id.'/requests', $data)->assertCreated()->json('id');
        $this->actingAs($admin)->postJson('/api/admin/transport-routes/B1/units', ['plate' => 'P2', 'body' => 'OTHER-B', 'mv' => 'OTHER-M'])->assertOk();
        $this->patchJson('/api/admin/unit-change-requests/'.$change, ['status' => 'approved'])->assertUnprocessable();
        $this->assertDatabaseHas('operational_unit_change_requests', ['id' => $change, 'status' => 'pending']);
        $this->assertDatabaseHas('existing_route_units', ['id' => $id, 'plate' => 'ADMIN-P']);
    }

    public function test_unit_change_requests_are_private_and_validate_the_target_and_reason(): void
    {
        $admin = User::factory()->admin()->create();
        $id = $this->createUnit($admin);
        $this->postJson('/api/auth/logout')->assertOk();
        $this->getJson('/api/admin/unit-change-requests')->assertUnauthorized();
        foreach (['client', 'pacd', 'inspector'] as $role) {
            $this->actingAs(User::factory()->approved()->create(['role' => $role]))->getJson('/api/admin/unit-change-requests')->assertForbidden();
            $this->postJson('/api/admin/transport-routes/B1/units/'.$id.'/requests', ['action' => 'remove', 'reason' => 'Reason'])->assertForbidden();
        }
        $this->actingAs(User::factory()->approved()->create(['role' => 'evaluator']));
        $this->postJson('/api/admin/transport-routes/B1/units/'.$id.'/requests', ['action' => 'remove'])->assertUnprocessable();
        $this->postJson('/api/admin/transport-routes/B2/units/'.$id.'/requests', ['action' => 'remove', 'reason' => 'Wrong route'])->assertNotFound();
        $this->postJson('/api/admin/transport-routes/B1/units/'.$id.'/requests', ['action' => 'edit', 'reason' => 'Missing details'])->assertUnprocessable();
        $this->assertDatabaseCount('operational_unit_change_requests', 0);
    }

    public function test_custom_evaluator_profiles_cannot_bypass_endorsement_or_operational_unit_restrictions(): void
    {
        $admin = User::factory()->admin()->create();
        $id = $this->createUnit($admin);
        $role = $this->postJson('/api/admin/roles', ['label' => 'Evaluation Staff', 'access_role' => 'evaluator'])->assertCreated()->json('role.value');
        $evaluator = User::factory()->approved()->create(['role' => $role]);
        $application = FranchiseApplication::factory()->create(['application_type' => 'new']);
        $renewal = FranchiseApplication::factory()->create(['application_type' => 'renewal']);
        DB::table('franchise_applications')->where('id', $application->id)->update(['processing_stage' => 'endorsed']);
        $this->actingAs($evaluator)->getJson('/api/franchise/applications')->assertOk()->assertJsonCount(1, 'applications');
        $this->getJson('/api/franchise/applications/'.$renewal->reference)->assertNotFound();
        $this->patchJson('/api/admin/applications/'.$application->id, ['status' => 'in_review'])->assertForbidden();
        $this->patchJson('/api/admin/applications/'.$application->id.'/processing-stage', ['processing_stage' => 'department_approval'])->assertForbidden();
        $this->deleteJson('/api/admin/transport-routes/B1/units/'.$id)->assertForbidden();
        $this->patchJson('/api/admin/users/'.$admin->id.'/role', ['role' => 'evaluator'])->assertForbidden();
    }
}
