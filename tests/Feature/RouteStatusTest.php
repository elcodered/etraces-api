<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RouteStatusTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_administrators_can_deactivate_and_reactivate_routes_and_public_catalog_reflects_changes(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach (['inactive', 'active'] as $status) {
            $this->patchJson('/api/admin/transport-routes/B1/status', ['status' => $status])->assertOk()->assertJsonPath('status', $status);
            $this->assertDatabaseHas('franchise_routes', ['code' => 'B1', 'status' => $status]);
            $routes = $this->getJson('/api/public/transport-routes')->assertOk()->json('catalogs.0.routes');
            $route = collect($routes)->firstWhere('code', 'B1');
            $this->assertSame($status, $route['status']);
            $this->assertSame(10, $route['authorizedUnits']);
            $this->assertCount(60, $routes);
        }
        $this->assertDatabaseHas('franchise_routes', ['code' => 'B2', 'status' => 'active']);
    }

    public function test_guests_and_clients_cannot_change_route_status(): void
    {
        $path = '/api/admin/transport-routes/B1/status';
        $this->patchJson($path, ['status' => 'inactive'])->assertUnauthorized();
        $this->actingAs(User::factory()->approved()->create())->patchJson($path, ['status' => 'inactive'])->assertForbidden();
        $this->assertDatabaseHas('franchise_routes', ['code' => 'B1', 'status' => 'active']);
    }

    public function test_status_updates_reject_invalid_values_and_unknown_routes(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach ([[], ['status' => 'dissolved'], ['status' => 'unknown']] as $data) {
            $this->patchJson('/api/admin/transport-routes/B1/status', $data)->assertUnprocessable();
        }
        $this->patchJson('/api/admin/transport-routes/unknown/status', ['status' => 'inactive'])->assertNotFound();
        $this->assertDatabaseHas('franchise_routes', ['code' => 'B1', 'status' => 'active']);
    }

    public function test_new_application_catalog_only_shows_inactive_routes_and_full_catalog_remains_available(): void
    {
        $this->actingAs(User::factory()->approved()->create());
        $this->getJson('/api/franchise/routes?application_type=new')->assertOk()->assertJsonCount(0, 'routes');
        DB::table('franchise_routes')->where('code', 'B1')->update(['status' => 'inactive']);
        $this->getJson('/api/franchise/routes?application_type=new')->assertOk()->assertJsonCount(1, 'routes')->assertJsonPath('routes.0.code', 'B1')->assertJsonPath('routes.0.status', 'inactive');
        $this->getJson('/api/franchise/routes')->assertOk()->assertJsonCount(60, 'routes');
        DB::table('franchise_routes')->where('code', 'B1')->update(['status' => 'active']);
        $this->getJson('/api/franchise/routes?application_type=new')->assertOk()->assertJsonCount(0, 'routes');
    }
}
