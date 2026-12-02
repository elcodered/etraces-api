<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class OperationalUnitLimitTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_sets_an_independent_audited_limit_and_encoder_cannot_exceed_it(): void
    {
        $admin = User::factory()->admin()->create();
        $encoder = User::factory()->create(['role' => 'evaluator', 'status' => 'approved']);
        $limitPath = '/api/admin/transport-routes/B1/operational-unit-limit';
        $unitsPath = '/api/admin/transport-routes/B1/units';
        $this->actingAs($admin)->patchJson($limitPath, ['approved_operational_units' => 1])->assertOk()->assertJsonPath('approvedOperationalUnits', 1);
        $this->assertDatabaseHas('franchise_routes', ['code' => 'B1', 'authorized_units' => 10, 'approved_operational_units' => 1]);
        $this->actingAs($encoder)->getJson($unitsPath)->assertOk()->assertJsonPath('approvedOperationalUnits', 1)->assertJsonPath('events.0.action', 'operational_limit_updated')->assertJsonPath('events.0.before.approved_operational_units', 10)->assertJsonPath('events.0.after.approved_operational_units', 1);
        $firstId = $this->postJson($unitsPath, ['plate' => 'P1', 'body' => 'B1', 'mv' => 'M1'])->assertOk()->json('unit.id');
        $this->postJson($unitsPath, ['plate' => 'P2', 'body' => 'B2', 'mv' => 'M2'])->assertUnprocessable();
        $this->assertDatabaseCount('existing_route_units', 1);
        $this->assertDatabaseCount('existing_route_unit_events', 2);
        $this->actingAs($admin)->putJson($unitsPath.'/'.$firstId, ['plate' => 'P1-EDIT', 'body' => 'B1', 'mv' => 'M1'])->assertOk();
        $this->patchJson($limitPath, ['approved_operational_units' => 2])->assertOk();
        $this->actingAs($encoder)->postJson($unitsPath, ['plate' => 'P2', 'body' => 'B2', 'mv' => 'M2'])->assertOk();
        $this->postJson($unitsPath, ['plate' => 'P3', 'body' => 'B3', 'mv' => 'M3'])->assertUnprocessable();
        $this->assertDatabaseCount('existing_route_units', 2);
    }

    public function test_only_admin_can_change_limits_and_invalid_values_are_rejected(): void
    {
        $path = '/api/admin/transport-routes/B1/operational-unit-limit';
        $this->patchJson($path, ['approved_operational_units' => 5])->assertUnauthorized();
        foreach (['client', 'evaluator', 'inspector'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'approved']))->patchJson($path, ['approved_operational_units' => 5])->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create());
        foreach ([null, -1, 1.5, 'invalid', 4294967296] as $limit) {
            $this->patchJson($path, ['approved_operational_units' => $limit])->assertUnprocessable();
        }
        $this->patchJson('/api/admin/transport-routes/UNKNOWN/operational-unit-limit', ['approved_operational_units' => 5])->assertNotFound();
        $this->assertDatabaseHas('franchise_routes', ['code' => 'B1', 'approved_operational_units' => 10]);
        $this->assertDatabaseCount('existing_route_unit_events', 0);
    }

    public function test_zero_or_lowered_limit_preserves_records_but_blocks_new_units_even_for_admin(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $path = '/api/admin/transport-routes/B1/units';
        $id = $this->postJson($path, ['plate' => 'P1', 'body' => 'B1', 'mv' => 'M1'])->assertOk()->json('unit.id');
        $this->patchJson('/api/admin/transport-routes/B1/operational-unit-limit', ['approved_operational_units' => 0])->assertOk();
        $this->postJson($path, ['plate' => 'P2', 'body' => 'B2', 'mv' => 'M2'])->assertUnprocessable();
        $this->assertDatabaseHas('existing_route_units', ['id' => $id, 'mv' => 'M1']);
        $this->putJson($path.'/'.$id, ['plate' => 'P1-EDIT', 'body' => 'B1', 'mv' => 'M1'])->assertOk();
        $this->assertDatabaseCount('existing_route_units', 1);
    }

    public function test_route_limits_are_independent_and_removing_a_unit_reopens_a_slot(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $path = '/api/admin/transport-routes/B1/units';
        $this->patchJson('/api/admin/transport-routes/B1/operational-unit-limit', ['approved_operational_units' => 1])->assertOk();
        $id = $this->postJson($path, ['plate' => 'P1', 'body' => 'B1', 'mv' => 'M1'])->assertOk()->json('unit.id');
        $this->postJson('/api/admin/transport-routes/B2/units', ['plate' => 'P2', 'body' => 'B2', 'mv' => 'M2'])->assertOk();
        $this->deleteJson($path.'/'.$id)->assertOk();
        $this->postJson($path, ['plate' => 'P3', 'body' => 'B3', 'mv' => 'M3'])->assertOk();
        $route = collect($this->getJson('/api/franchise/routes')->assertOk()->json('routes'))->firstWhere('code', 'B1');
        $this->assertSame(1, $route['approvedOperationalUnits']);
        $this->assertSame(1, $route['existingUnitCount']);
    }
}
