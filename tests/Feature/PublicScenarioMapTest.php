<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PublicScenarioMapTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function scenario(): array
    {
        $route = ['id' => 'kml-route', 'name' => 'Sumile - G. Flores', 'kind' => 'existing', 'color' => '#1976d2', 'visible' => true, 'source' => 'private-file.kml', 'lines' => [[[125.5, 8.95], [125.51, 8.96]], [[125.52, 8.96], [125.53, 8.97]]]];

        return ['name' => 'City routes', 'notes' => 'Private planning notes', 'tolerance_m' => 15, 'routes' => [$route, [...$route, 'id' => 'hidden', 'visible' => false], [...$route, 'id' => 'alternative', 'kind' => 'proposed']]];
    }

    public function test_saved_scenario_automatically_supplies_guest_map_without_sharing(): void
    {
        $this->getJson('/api/public/scenario-map')->assertOk()->assertJsonPath('map', null);
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $data = $this->scenario();
        $id = $this->postJson('/api/admin/planning/scenarios', $data)->assertCreated()->json('scenario.id');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/public/scenario-map')->assertOk()->assertJsonCount(1, 'map.routes')->assertJsonCount(2, 'map.routes.0.lines')->assertJsonPath('map.routes.0.name', 'Sumile - G. Flores')->assertJsonMissingPath('map.notes')->assertJsonMissingPath('map.routes.0.source')->assertJsonMissingPath('map.created_by');
        $this->actingAs($admin);
        $data['routes'][0]['name'] = 'Updated route';
        $this->putJson('/api/admin/planning/scenarios/'.$id, [...$data, 'expected_version' => 1])->assertOk();
        $this->getJson('/api/public/scenario-map')->assertJsonPath('map.routes.0.name', 'Updated route')->assertJsonPath('map.version', 2);
    }

    public function test_latest_saved_reference_scenario_is_used_and_empty_or_proposed_scenarios_are_skipped(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->postJson('/api/admin/planning/scenarios', $this->scenario())->assertCreated();
        $this->postJson('/api/admin/planning/scenarios', [...$this->scenario(), 'name' => 'Latest scenario'])->assertCreated();
        $this->postJson('/api/admin/planning/scenarios', [...$this->scenario(), 'name' => 'Empty', 'routes' => []])->assertCreated();
        $data = $this->scenario();
        $this->postJson('/api/admin/planning/scenarios', [...$data, 'name' => 'Private alternatives', 'routes' => [$data['routes'][1], $data['routes'][2]]])->assertCreated();
        $this->getJson('/api/public/scenario-map')->assertOk()->assertJsonPath('map.name', 'Latest scenario')->assertJsonCount(1, 'map.routes');
    }

    public function test_public_map_does_not_allow_guests_or_clients_to_change_scenarios(): void
    {
        $this->postJson('/api/public/scenario-map', [])->assertStatus(405);
        $this->putJson('/api/admin/planning/scenarios/1', [])->assertUnauthorized();
        $this->actingAs(User::factory()->approved()->create())->putJson('/api/admin/planning/scenarios/1', [])->assertForbidden();
    }
}
