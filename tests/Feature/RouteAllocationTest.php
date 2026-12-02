<?php

namespace Tests\Feature;

use App\Models\FranchiseApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RouteAllocationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_allocation_changes_reach_catalogs_and_application_views_without_changing_submission_history(): void
    {
        $client = User::factory()->approved()->create();
        $application = FranchiseApplication::create(['reference' => 'TEST-1', 'user_id' => $client->id, 'submission_key' => fake()->uuid(), 'route_code' => 'B1', 'route_name' => 'B1 route', 'authorized_units' => 10, 'unit_count' => 1, 'status' => 'pending', 'application_type' => 'new']);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->patchJson('/api/admin/transport-routes/B1/authorized-units', ['authorized_units' => 17])->assertOk()->assertJsonPath('authorizedUnits', 17);
        $this->assertSame(17, collect($this->getJson('/api/franchise/routes')->assertOk()->json('routes'))->firstWhere('code', 'B1')['authorizedUnits']);
        $this->assertSame(17, collect($this->getJson('/api/public/transport-routes')->assertOk()->json('catalogs.0.routes'))->firstWhere('code', 'B1')['authorizedUnits']);
        $this->actingAs($client)->getJson('/api/franchise/applications/'.$application->reference)->assertOk()->assertJsonPath('application.current_authorized_units', 17)->assertJsonPath('application.authorized_units', 10);
        $this->getJson('/api/franchise/applications')->assertOk()->assertJsonPath('applications.0.current_authorized_units', 17);
        $this->assertDatabaseHas('franchise_applications', ['id' => $application->id, 'authorized_units' => 10, 'unit_count' => 1]);
        $this->actingAs($admin)->getJson('/api/admin/transport-routes/B1/units')->assertOk()->assertJsonPath('events.0.action', 'allocation_updated')->assertJsonPath('events.0.before.authorized_units', 10)->assertJsonPath('events.0.after.authorized_units', 17)->assertJsonPath('events.0.actor', $admin->name);
        $this->assertDatabaseHas('special_permit_routes', ['code' => 'B1', 'authorized_units' => 22]);
    }

    public function test_existing_operational_fleets_can_exceed_allocation_and_each_edit_is_audited(): void
    {
        DB::table('franchise_routes')->where('code', 'B1')->update(['approved_operational_units' => 17]);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $path = '/api/admin/transport-routes/B1/units';
        for ($number = 1; $number <= 17; $number++) {
            $this->postJson($path, ['plate' => ' plate-'.$number.' ', 'body' => 'B1-'.$number, 'mv' => 'MV-'.$number])->assertOk()->assertJsonPath('unit.plate', 'PLATE-'.$number);
        }
        $catalogRoute = collect($this->getJson('/api/franchise/routes')->assertOk()->json('routes'))->firstWhere('code', 'B1');
        $this->assertSame(17, $catalogRoute['existingUnitCount']);
        $this->assertSame(10, $catalogRoute['authorizedUnits']);
        $this->assertDatabaseCount('franchise_applications', 0);
        $unit = DB::table('existing_route_units')->where('plate', 'PLATE-1')->first();
        $payload = ['plate' => 'NEW-PLATE', 'body' => 'NEW-BODY', 'mv' => 'NEW-MV'];
        $this->putJson($path.'/'.$unit->id, $payload)->assertOk();
        $this->putJson($path.'/'.$unit->id, $payload)->assertOk();
        $this->getJson($path)->assertOk()->assertJsonCount(17, 'units')->assertJsonCount(18, 'events')->assertJsonPath('edit_count', 1)->assertJsonPath('events.0.before.plate', 'PLATE-1')->assertJsonPath('events.0.after.plate', 'NEW-PLATE')->assertJsonPath('events.0.actor', $admin->name);
        $this->deleteJson($path.'/'.$unit->id)->assertOk();
        $this->getJson($path)->assertOk()->assertJsonCount(16, 'units')->assertJsonCount(19, 'events')->assertJsonPath('edit_count', 1)->assertJsonPath('events.0.action', 'removed')->assertJsonPath('events.0.before.mv', 'NEW-MV');
        $this->getJson('/api/admin/transport-routes/B2/units')->assertOk()->assertJsonCount(0, 'events');
        $route = collect($this->getJson('/api/public/transport-routes')->assertOk()->json('catalogs.0.routes'))->firstWhere('code', 'B1');
        $this->assertSame(16, $route['existingUnitCount']);
        $this->assertArrayNotHasKey('units', $route);
    }

    public function test_clients_and_guests_cannot_manage_fleets_or_read_their_audit_trail(): void
    {
        foreach ([null, User::factory()->approved()->create()] as $user) {
            if ($user) {
                $this->actingAs($user);
            }
            $expected = $user ? 403 : 401;
            $this->patchJson('/api/admin/transport-routes/B1/authorized-units', ['authorized_units' => 17])->assertStatus($expected);
            $this->getJson('/api/admin/transport-routes/B1/units')->assertStatus($expected);
            $this->postJson('/api/admin/transport-routes/B1/units', ['plate' => 'P', 'body' => 'B', 'mv' => 'M'])->assertStatus($expected);
            $this->putJson('/api/admin/transport-routes/B1/units/1', [])->assertStatus($expected);
            $this->deleteJson('/api/admin/transport-routes/B1/units/1')->assertStatus($expected);
        }
        $this->assertDatabaseCount('existing_route_units', 0);
        $this->assertDatabaseCount('existing_route_unit_events', 0);
    }

    public function test_invalid_duplicate_and_wrong_route_updates_do_not_change_fleets_or_history(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $path = '/api/admin/transport-routes/B1/units';
        foreach ([null, -1, 1.5, 'invalid', 4294967296] as $value) {
            $this->patchJson('/api/admin/transport-routes/B1/authorized-units', ['authorized_units' => $value])->assertUnprocessable();
        }
        $this->patchJson('/api/admin/transport-routes/UNKNOWN/authorized-units', ['authorized_units' => 10])->assertNotFound();
        $this->postJson($path, [])->assertUnprocessable();
        $payload = ['plate' => 'PLATE', 'body' => 'BODY', 'mv' => 'MV'];
        $id = $this->postJson($path, $payload)->assertOk()->json('unit.id');
        foreach (['plate', 'body', 'mv'] as $field) {
            $duplicate = ['plate' => 'OTHER-PLATE', 'body' => 'OTHER-BODY', 'mv' => 'OTHER-MV'];
            $duplicate[$field] = strtolower($payload[$field]);
            $this->postJson($path, $duplicate)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->putJson('/api/admin/transport-routes/B2/units/'.$id, $payload)->assertNotFound();
        $this->deleteJson('/api/admin/transport-routes/B2/units/'.$id)->assertNotFound();
        $this->postJson('/api/admin/transport-routes/UNKNOWN/units', $payload)->assertNotFound();
        $this->assertDatabaseCount('existing_route_units', 1);
        $this->assertDatabaseCount('existing_route_unit_events', 1);
    }
}
