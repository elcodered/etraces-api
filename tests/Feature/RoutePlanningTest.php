<?php

namespace Tests\Feature;

use App\Models\GisRouteMap;
use App\Models\GisRouteRevision;
use App\Models\User;
use App\Services\KmlRouteFile;
use App\Services\RoutePlanningGeometry;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class RoutePlanningTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function route(string $id, string $kind, array $lines): array
    {
        return ['id' => $id, 'name' => 'Route '.$id, 'kind' => $kind, 'color' => $kind === 'existing' ? '#1976d2' : '#8757d6', 'visible' => true, 'lines' => $lines];
    }

    public function test_guests_and_clients_cannot_access_planning_tools(): void
    {
        $this->getJson('/api/admin/planning/scenarios')->assertUnauthorized();
        $this->actingAs(User::factory()->approved()->create());
        foreach (['scenarios', 'published-routes'] as $path) {
            $this->getJson('/api/admin/planning/'.$path)->assertForbidden();
        }
        foreach (['compare', 'import', 'export', 'scenarios'] as $path) {
            $this->postJson('/api/admin/planning/'.$path, [])->assertForbidden();
        }
    }

    public function test_reversed_and_differently_segmented_routes_share_sections_without_double_counting(): void
    {
        $routes = [$this->route('1', 'existing', [[[125.50, 8.95], [125.51, 8.95]]]), $this->route('2', 'proposed', [[[125.51, 8.95], [125.505, 8.95], [125.50, 8.95]]]), $this->route('3', 'proposed', [[[125.505, 8.95], [125.51, 8.95]]])];
        $result = app(RoutePlanningGeometry::class)->compare($routes, 15);
        $this->assertSame(3, $result['summary']['total_routes']);
        $this->assertSame(1, $result['summary']['existing_routes']);
        $this->assertSame(2, $result['summary']['proposed_routes']);
        $this->assertSame(3, $result['summary']['max_routes_on_shared_section']);
        $this->assertEqualsWithDelta($result['route_lengths_m'][1], $result['summary']['shared_length_m'], 0.1);
        $this->assertCount(3, $result['pairs']);
        $this->assertEqualsWithDelta(100, $result['pairs'][0]['overlap_percent'][0], 0.1);
        $this->assertTrue(collect($result['corridors']['features'])->contains(fn (array $feature): bool => $feature['properties']['route_count'] === 3));
    }

    public function test_crossings_and_separated_parallel_roads_are_not_shared_sections(): void
    {
        $a = $this->route('a', 'existing', [[[125.50, 8.95], [125.51, 8.95]]]);
        $crossing = $this->route('b', 'proposed', [[[125.505, 8.945], [125.505, 8.955]]]);
        $parallel = $this->route('c', 'proposed', [[[125.50, 8.9503], [125.51, 8.9503]]]);
        $result = app(RoutePlanningGeometry::class)->compare([$a, $crossing, $parallel], 15);
        $this->assertSame(0.0, $result['summary']['shared_length_m']);
        $this->assertSame([], $result['corridors']['features']);
        $near = $this->route('d', 'proposed', [[[125.50, 8.95005], [125.51, 8.95005]]]);
        $this->assertGreaterThan(1000, app(RoutePlanningGeometry::class)->compare([$a, $near], 10)['summary']['shared_length_m']);
    }

    public function test_multipart_routes_are_counted_once_and_hidden_routes_are_excluded(): void
    {
        $a = $this->route('a', 'existing', [[[125.50, 8.95], [125.51, 8.95]], [[125.51, 8.95], [125.50, 8.95]]]);
        $b = $this->route('b', 'proposed', [[[125.50, 8.95], [125.51, 8.95]]]);
        $result = app(RoutePlanningGeometry::class)->compare([$a, $b], 15);
        $this->assertSame(2, $result['summary']['max_routes_on_shared_section']);
        $this->assertEqualsWithDelta($result['route_lengths_m']['b'], $result['route_lengths_m']['a'], 0.1);
        $b['visible'] = false;
        $result = app(RoutePlanningGeometry::class)->compare([$a, $b], 15);
        $this->assertSame(2, $result['summary']['total_routes']);
        $this->assertSame(1, $result['summary']['compared_routes']);
        $this->assertSame([], $result['pairs']);
    }

    public function test_kml_import_groups_parts_and_blocks_external_entities(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $xml = '<kml xmlns="http://www.opengis.net/kml/2.2"><Document><Placemark><name>A &amp; B</name><MultiGeometry><LineString><coordinates>125.50,8.95,0 125.51,8.95,20</coordinates></LineString><LineString><coordinates>125.52,8.95 125.53,8.95</coordinates></LineString></MultiGeometry></Placemark><Placemark><Point><coordinates>125.5,8.95</coordinates></Point></Placemark></Document></kml>';
        $this->post('/api/admin/planning/import', ['kind' => 'existing', 'file' => UploadedFile::fake()->createWithContent('routes.kml', $xml)], ['Accept' => 'application/json'])->assertOk()->assertJsonCount(1, 'routes')->assertJsonCount(2, 'routes.0.lines')->assertJsonPath('routes.0.name', 'A & B')->assertJsonPath('routes.0.kind', 'existing')->assertJsonCount(1, 'warnings');
        $xxe = '<!DOCTYPE kml [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><kml><Placemark><name>&xxe;</name><LineString><coordinates>125.5,8.95 125.51,8.95</coordinates></LineString></Placemark></kml>';
        $this->post('/api/admin/planning/import', ['kind' => 'existing', 'file' => UploadedFile::fake()->createWithContent('unsafe.kml', $xxe)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/api/admin/planning/import', ['kind' => 'existing', 'file' => UploadedFile::fake()->createWithContent('broken.kml', '<kml>')], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_kml_export_round_trips_names_kinds_colors_and_disconnected_parts(): void
    {
        $routes = [$this->route('a', 'existing', [[[125.5, 8.95], [125.51, 8.95]], [[125.52, 8.95], [125.53, 8.95]]]), $this->route('b', 'proposed', [[[125.5, 8.96], [125.51, 8.96]]])];
        $routes[0]['name'] = 'A & B <test>';
        $service = app(KmlRouteFile::class);
        $import = $service->read($service->write($routes, 'Planning & review'), 'scenario.kml', 'auto');
        $this->assertCount(2, $import['routes']);
        $this->assertSame('A & B <test>', $import['routes'][0]['name']);
        $this->assertSame('existing', $import['routes'][0]['kind']);
        $this->assertSame('proposed', $import['routes'][1]['kind']);
        $this->assertSame('#1976d2', $import['routes'][0]['color']);
        $this->assertCount(2, $import['routes'][0]['lines']);
    }

    public function test_repeated_imports_have_stable_ids_and_only_geographic_published_routes_are_available(): void
    {
        $service = app(KmlRouteFile::class);
        $xml = '<kml><Placemark><name>Same route</name><LineString><coordinates>125.5,8.95 125.51,8.95</coordinates></LineString></Placemark></kml>';
        $this->assertSame($service->read($xml, 'first.kml', 'existing')['routes'][0]['id'], $service->read($xml, 'copy.kml', 'existing')['routes'][0]['id']);
        $administrator = User::factory()->admin()->create();
        $this->actingAs($administrator);
        $map = GisRouteMap::factory()->create();
        $revision = GisRouteRevision::factory()->create(['gis_route_map_id' => $map->id, 'status' => 'published', 'approved_at' => now(), 'approved_by' => $administrator->id, 'settings' => ['conversion_mode' => 'manual'], 'geometry' => ['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'properties' => ['layer' => 'main'], 'geometry' => ['type' => 'LineString', 'coordinates' => [[125.5, 8.95], [125.51, 8.95]]]]]]]);
        $map->update(['current_revision_id' => $revision->id, 'published_revision_id' => $revision->id]);
        $imageMap = GisRouteMap::factory()->create(['catalog' => 'special_permit', 'route_code' => 'B1', 'franchise_route_code' => null, 'special_permit_route_code' => 'B1']);
        $image = GisRouteRevision::factory()->create(['gis_route_map_id' => $imageMap->id, 'status' => 'published', 'approved_at' => now(), 'settings' => ['conversion_mode' => 'automatic']]);
        $imageMap->update(['current_revision_id' => $image->id, 'published_revision_id' => $image->id]);
        $this->getJson('/api/admin/planning/published-routes')->assertOk()->assertJsonCount(1, 'routes')->assertJsonPath('routes.0.kind', 'existing')->assertJsonPath('skipped_image_maps', 1);
    }

    public function test_saved_scenarios_have_history_and_reject_concurrent_overwrites(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $data = ['name' => 'Alternative 1', 'notes' => 'Synthetic test', 'tolerance_m' => 15, 'routes' => [$this->route('a', 'proposed', [[[125.5, 8.95], [125.51, 8.95]]])]];
        $response = $this->postJson('/api/admin/planning/scenarios', $data)->assertCreated()->assertJsonPath('scenario.version', 1);
        $id = $response->json('scenario.id');
        $this->putJson('/api/admin/planning/scenarios/'.$id, [...$data, 'expected_version' => 1, 'name' => 'Revised'])->assertOk()->assertJsonPath('scenario.version', 2)->assertJsonCount(2, 'scenario.history');
        $this->putJson('/api/admin/planning/scenarios/'.$id, [...$data, 'expected_version' => 1])->assertConflict();
        $this->getJson('/api/admin/planning/scenarios/'.$id)->assertOk()->assertJsonPath('scenario.name', 'Revised');
        $this->assertDatabaseCount('route_planning_events', 2);
        $this->assertDatabaseCount('gis_route_maps', 0);
    }

    public function test_view_only_permissions_allow_comparison_but_prevent_writes_and_invalid_coordinates(): void
    {
        $this->actingAs(User::factory()->admin()->create(['gis_permissions' => ['view']]));
        $this->getJson('/api/admin/planning/scenarios')->assertOk()->assertJsonPath('can_edit', false);
        $this->postJson('/api/admin/planning/compare', ['routes' => [], 'tolerance_m' => 15])->assertOk()->assertJsonPath('summary.total_routes', 0);
        $this->postJson('/api/admin/planning/scenarios', [])->assertForbidden();
        $this->postJson('/api/admin/planning/import', [])->assertForbidden();
        $this->postJson('/api/admin/planning/compare', ['routes' => [$this->route('a', 'proposed', [[[999, 8.95], [125, 8.95]]])], 'tolerance_m' => 15])->assertUnprocessable();
    }
}
