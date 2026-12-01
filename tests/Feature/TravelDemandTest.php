<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class TravelDemandTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_travel_demand_is_restricted_to_approved_administrators(): void
    {
        $this->getJson('/api/admin/travel-demand')->assertUnauthorized();

        foreach (['client', 'pacd', 'inspector', 'evaluator'] as $role) {
            $this->actingAs(User::factory()->approved()->create(['role' => $role]))
                ->getJson('/api/admin/travel-demand')->assertForbidden();
        }

        $this->actingAs(User::factory()->admin()->create(['status' => 'pending']))
            ->getJson('/api/admin/travel-demand')->assertForbidden();
    }

    public function test_snapshot_preserves_direction_counts_and_blank_source_cells(): void
    {
        $response = $this->actingAs(User::factory()->admin()->create())
            ->getJson('/api/admin/travel-demand')->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(86, 'origins')->assertJsonCount(87, 'destinations')
            ->assertJsonCount(86, 'boundaries.features')
            ->assertJsonPath('matrix.0.0', 47)
            ->assertJsonPath('matrix.0.1', 0)
            ->assertJsonPath('matrix.0.6', 11)
            ->assertJsonPath('matrix.0.14', 6)
            ->assertJsonPath('matrix.0.86', null)
            ->assertJsonPath('matrix.16.0', 4)
            ->assertJsonPath('matrix.0.16', 8)
            ->assertJsonPath('destinations.86', 'Outside Butuan');

        $data = $response->json();
        $total = 0;
        $missing = 0;
        foreach ($data['matrix'] as $row) {
            $this->assertCount(87, $row);
            foreach ($row as $count) {
                $this->assertTrue($count === null || (is_int($count) && $count >= 0));
                $total += $count ?? 0;
                $missing += $count === null ? 1 : 0;
            }
        }
        $this->assertSame(18307, $total);
        $this->assertSame(38, $missing);
        $this->assertNull($data['source']['period']);
        $this->assertArrayNotHasKey('Outside Butuan', $data['locations']);
        foreach ($data['origins'] as $name) {
            $this->assertCount(2, $data['locations'][$name]);
            $this->assertContains($name, array_column(array_column($data['boundaries']['features'], 'properties'), 'name'));
        }
    }

    public function test_supplied_puj_routes_are_preloaded_with_their_kml_direction_names(): void
    {
        $response = $this->actingAs(User::factory()->admin()->create())
            ->getJson('/api/admin/travel-demand')->assertOk()
            ->assertJsonCount(12, 'pujRoutes')
            ->assertJsonPath('pujRoutes.0.name', 'PUJ Route 1, East Bound')
            ->assertJsonPath('pujRoutes.1.name', 'PUJ Route 1, West Bound')
            ->assertJsonPath('pujRoutes.9.name', 'PUJ Route 6')
            ->assertJsonPath('pujRoutes.0.source', 'Butuan Intra-City PUJ Routes.kml');

        $vertices = 0;
        foreach ($response->json('pujRoutes') as $route) {
            foreach ($route['lines'] as $line) {
                $this->assertGreaterThanOrEqual(2, count($line));
                $vertices += count($line);
                foreach ($line as $point) {
                    $this->assertGreaterThan(125, $point[0]);
                    $this->assertLessThan(126, $point[0]);
                    $this->assertGreaterThan(8, $point[1]);
                    $this->assertLessThan(10, $point[1]);
                }
            }
        }
        $this->assertSame(2233, $vertices);
    }

    public function test_kml_overlay_import_uses_the_admin_importer_and_preserves_the_snapshot(): void
    {
        $content = file_get_contents(database_path('data/butuan-intra-city-puj-routes.kml'));
        $path = '/api/admin/travel-demand/import';
        $upload = fn (): array => ['kind' => 'existing', 'file' => UploadedFile::fake()->createWithContent('PUJ routes.kml', $content)];

        $this->postJson($path, $upload())->assertUnauthorized();
        foreach (['client', 'pacd', 'inspector', 'evaluator'] as $role) {
            $this->actingAs(User::factory()->approved()->create(['role' => $role]))
                ->postJson($path, $upload())->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create())
            ->postJson($path, $upload())->assertOk()
            ->assertJsonCount(12, 'routes')
            ->assertJsonPath('routes.0.name', 'PUJ Route 1, East Bound');
        $this->getJson('/api/admin/travel-demand')->assertOk()->assertJsonPath('matrix.0.0', 47);

        $this->postJson($path, ['kind' => 'existing', 'file' => UploadedFile::fake()->createWithContent('broken.kml', '<kml><broken>')])->assertUnprocessable();
    }
}
