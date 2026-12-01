<?php

namespace Tests\Feature;

use App\Jobs\ExtractGisRoute;
use App\Models\GisRouteMap;
use App\Models\GisRouteRevision;
use App\Models\User;
use App\Services\GisGeometry;
use App\Services\PngRouteExtractor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class GisRouteManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function controlPoints(): array
    {
        // Synthetic test coordinates; never seeded as official route geometry.
        return [['x' => 0, 'y' => 0, 'lng' => 125.5, 'lat' => 8.95], ['x' => 500, 'y' => 0, 'lng' => 125.51, 'lat' => 8.95], ['x' => 500, 'y' => 500, 'lng' => 125.51, 'lat' => 8.94], ['x' => 0, 'y' => 500, 'lng' => 125.5, 'lat' => 8.94]];
    }

    private function geometry(): array
    {
        $service = app(GisGeometry::class);

        return $service->convert(['main' => [[[50, 50], [200, 50], [200, 300]]], 'benefiting' => [[[300, 200], [400, 200]], [[300, 300], [400, 300]]]], $service->fit($this->controlPoints(), 500, 500));
    }

    private function draft(): GisRouteMap
    {
        $map = GisRouteMap::factory()->create();
        $revision = GisRouteRevision::factory()->create(['gis_route_map_id' => $map->id, 'geometry' => $this->geometry(), 'control_points' => $this->controlPoints(), 'alignment_verified' => true]);
        $map->update(['current_revision_id' => $revision->id]);

        return $map;
    }

    private function action(GisRouteMap $map, string $action, array $extra = []): TestResponse
    {
        return $this->postJson('/api/admin/gis/maps/'.$map->id.'/actions', ['action' => $action, 'expected_revision_id' => $map->fresh()->current_revision_id, ...$extra]);
    }

    public function test_all_administration_endpoints_require_approved_administrators(): void
    {
        $map = $this->draft();
        $paths = ['/api/admin/gis/routes', '/api/admin/gis/maps/'.$map->id, '/api/admin/gis/maps/'.$map->id.'/revisions/'.$map->current_revision_id, '/api/admin/gis/maps/'.$map->id.'/revisions/'.$map->current_revision_id.'/image'];
        foreach ($paths as $path) {
            $this->getJson($path)->assertUnauthorized();
        }
        $this->actingAs(User::factory()->approved()->create());
        foreach ($paths as $path) {
            $this->getJson($path)->assertForbidden();
        }
        $this->postJson('/api/admin/gis/uploads', [])->assertForbidden();
        $this->putJson('/api/admin/gis/maps/'.$map->id, [])->assertForbidden();
        foreach (['automatic', 'extract', 'align', 'submit', 'approve', 'reject', 'publish', 'archive'] as $action) {
            $this->action($map, $action)->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create(['status' => 'pending']))->getJson('/api/admin/gis/routes')->assertForbidden();
    }

    public function test_catalogs_reuse_existing_routes_and_uploads_are_private_and_validated(): void
    {
        Storage::fake('local');
        $this->actingAs(User::factory()->admin()->create());
        $this->getJson('/api/admin/gis/routes')->assertOk()->assertJsonCount(132, 'routes')->assertJsonPath('permissions.publish', true);
        foreach (['franchise', 'special_permit'] as $catalog) {
            $response = $this->post('/api/admin/gis/uploads', ['conversion_mode' => 'manual', 'catalog' => $catalog, 'route_code' => 'B1', 'image' => UploadedFile::fake()->image('map.png', 500, 500)], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('revision.status', 'draft');
            $this->assertStringNotContainsString('original_path', $response->getContent());
            $map = GisRouteMap::findOrFail($response->json('map.id'));
            Storage::disk('local')->assertExists($map->currentRevision->original_path);
            $this->get($response->json('revision.image_url'))->assertOk()->assertHeader('Content-Type', 'image/png');
        }
        $this->assertDatabaseCount('franchise_routes', 60);
        $this->assertDatabaseCount('special_permit_routes', 72);
        $this->assertDatabaseCount('gis_route_maps', 2);
        $this->post('/api/admin/gis/uploads', ['catalog' => 'franchise', 'route_code' => 'B2', 'image' => UploadedFile::fake()->createWithContent('bad.png', 'not a PNG')], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/api/admin/gis/uploads', ['catalog' => 'franchise', 'route_code' => 'missing', 'image' => UploadedFile::fake()->image('map.png', 500, 500)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post('/api/admin/gis/uploads', ['catalog' => 'franchise', 'route_code' => 'B2', 'image' => UploadedFile::fake()->image('map.png', 20, 20)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->getJson('/api/public/route-maps')->assertJsonCount(0, 'maps');
        $this->getJson('/api/public/route-maps/franchise/B1')->assertNotFound();
    }

    public function test_only_exact_approved_revisions_can_be_published_and_draft_edits_preserve_live_maps(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $map = $this->draft();
        $this->action($map, 'publish')->assertConflict();
        $this->action($map, 'submit')->assertOk()->assertJsonPath('revision.status', 'needs_review');
        $this->action($map, 'approve')->assertOk()->assertJsonPath('revision.status', 'approved');
        $this->getJson('/api/public/route-maps/franchise/B1')->assertNotFound();
        $this->action($map, 'publish')->assertOk();
        $liveId = $map->fresh()->published_revision_id;
        $public = $this->getJson('/api/public/route-maps/franchise/B1')->assertOk()->assertJsonPath('revision_id', $liveId);
        $this->assertEqualsCanonicalizing(['catalog', 'route_code', 'revision_id', 'published_at', 'geometry'], array_keys($public->json()));
        $etag = $public->headers->get('ETag');
        $this->withHeader('If-None-Match', $etag)->get('/api/public/route-maps/franchise/B1')->assertStatus(304);
        $this->flushHeaders();
        $this->putJson('/api/admin/gis/maps/'.$map->id, ['expected_revision_id' => $liveId, 'geometry' => $this->geometry(), 'control_points' => $this->controlPoints(), 'settings' => $map->currentRevision->settings, 'alignment_verified' => true])->assertOk()->assertJsonPath('revision.status', 'draft');
        $this->assertNotEquals($liveId, $map->fresh()->current_revision_id);
        $this->getJson('/api/public/route-maps/franchise/B1')->assertOk()->assertJsonPath('revision_id', $liveId);
        $this->assertSame('published', GisRouteRevision::find($liveId)->status);
        $this->action($map, 'publish')->assertConflict();
        $this->postJson('/api/admin/gis/maps/'.$map->id.'/actions', ['action' => 'submit', 'expected_revision_id' => $liveId])->assertConflict();
        $this->action($map, 'submit')->assertOk();
        $this->action($map, 'reject')->assertUnprocessable();
        $this->action($map, 'reject', ['notes' => 'Check the terminal location.'])->assertOk()->assertJsonPath('revision.review_notes', 'Check the terminal location.');
        $this->action($map, 'archive')->assertOk();
        $this->getJson('/api/public/route-maps/franchise/B1')->assertNotFound();
        $this->assertDatabaseHas('gis_route_events', ['action' => 'publish', 'gis_route_map_id' => $map->id]);
    }

    public function test_assigned_gis_permissions_restrict_review_publication_and_uploads(): void
    {
        $map = $this->draft();
        $this->actingAs(User::factory()->admin()->create(['gis_permissions' => ['view', 'edit']]));
        $this->action($map, 'submit')->assertOk();
        $this->action($map, 'approve')->assertForbidden();
        $this->action($map, 'publish')->assertForbidden();
        $this->action($map, 'archive')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create(['gis_permissions' => ['view', 'review']]));
        $this->action($map, 'approve')->assertOk();
        $this->postJson('/api/admin/gis/uploads', [])->assertForbidden();
        $this->action($map, 'publish')->assertForbidden();
    }

    public function test_submission_rejects_unverified_alignment_missing_markers_and_invalid_positions(): void
    {
        $map = $this->draft();
        $this->actingAs(User::factory()->admin()->create());
        $map->currentRevision->update(['alignment_verified' => false]);
        $this->action($map, 'submit')->assertUnprocessable();
        $map->currentRevision->update(['alignment_verified' => true, 'control_points' => array_slice($this->controlPoints(), 0, 3)]);
        $this->action($map, 'submit')->assertUnprocessable();
        $map->currentRevision->update(['control_points' => $this->controlPoints(), 'geometry' => ['type' => 'FeatureCollection', 'features' => []]]);
        $this->action($map, 'submit')->assertUnprocessable();
        $invalid = $this->geometry();
        $invalid['features'][0]['geometry']['coordinates'][0] = [999, 999];
        $this->putJson('/api/admin/gis/maps/'.$map->id, ['expected_revision_id' => $map->current_revision_id, 'geometry' => $invalid, 'control_points' => $this->controlPoints(), 'settings' => $map->currentRevision->settings, 'alignment_verified' => true])->assertUnprocessable();
    }

    public function test_extraction_runs_on_a_dedicated_background_queue_and_reports_failure(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->admin()->create());
        $map = $this->draft();
        $this->action($map, 'extract')->assertOk()->assertJsonPath('revision.status', 'processing');
        Queue::assertPushedOn('gis', ExtractGisRoute::class);
        $this->action($map, 'submit')->assertConflict();
        $job = new ExtractGisRoute($map->fresh()->current_revision_id);
        $job->failed(new \RuntimeException('No blue route lines were found.'));
        $this->getJson('/api/admin/gis/maps/'.$map->id)->assertJsonPath('revision.status', 'draft')->assertJsonPath('revision.processing_error', 'No blue route lines were found.');
    }

    public function test_uploaded_png_can_be_extracted_aligned_verified_approved_and_published(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->actingAs(User::factory()->admin()->create());
        $image = imagecreatetruecolor(500, 500);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagesetthickness($image, 5);
        imageline($image, 60, 100, 350, 100, imagecolorallocate($image, 0, 80, 255));
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);
        $upload = $this->post('/api/admin/gis/uploads', ['conversion_mode' => 'manual', 'catalog' => 'franchise', 'route_code' => 'B6', 'image' => UploadedFile::fake()->createWithContent('synthetic-test-only.png', $contents)], ['Accept' => 'application/json'])->assertCreated();
        $map = GisRouteMap::findOrFail($upload->json('map.id'));
        $this->action($map, 'extract')->assertUnprocessable();
        $settings = ['crop_confirmed' => true, 'crop' => ['x' => 40, 'y' => 40, 'width' => 400, 'height' => 350]];
        $this->putJson('/api/admin/gis/maps/'.$map->id, ['expected_revision_id' => $map->current_revision_id, 'geometry' => ['type' => 'FeatureCollection', 'features' => []], 'control_points' => $this->controlPoints(), 'settings' => $settings, 'alignment_verified' => false])->assertOk();
        $this->action($map, 'extract')->assertOk();
        (new ExtractGisRoute($map->fresh()->current_revision_id))->handle(app(PngRouteExtractor::class));
        $this->action($map, 'align')->assertOk()->assertJsonPath('revision.transform.crs', 'EPSG:4326')->assertJsonPath('revision.alignment_verified', false);
        $current = $map->fresh()->currentRevision;
        $this->putJson('/api/admin/gis/maps/'.$map->id, ['expected_revision_id' => $current->id, 'geometry' => $current->geometry, 'control_points' => $this->controlPoints(), 'settings' => $settings, 'alignment_verified' => true])->assertOk();
        $this->action($map, 'submit')->assertOk();
        $this->action($map, 'approve', ['notes' => 'Synthetic fixture verified only for this automated test.'])->assertOk();
        $this->action($map, 'publish')->assertOk();
        $this->getJson('/api/public/route-maps/franchise/B6')->assertOk()->assertJsonCount(3, 'geometry.features');
    }

    public function test_unfinished_control_points_can_be_saved_but_cannot_be_reviewed(): void
    {
        $map = $this->draft();
        $this->actingAs(User::factory()->admin()->create());
        $points = $this->controlPoints();
        $points[3]['lng'] = '';
        $this->putJson('/api/admin/gis/maps/'.$map->id, ['expected_revision_id' => $map->current_revision_id, 'geometry' => $this->geometry(), 'control_points' => $points, 'settings' => $map->currentRevision->settings, 'alignment_verified' => true])->assertOk()->assertJsonPath('revision.transform', null);
        $this->action($map, 'submit')->assertUnprocessable();
    }

    public function test_automatic_upload_prepares_a_publishable_image_map_without_control_points(): void
    {
        Storage::fake('local');
        Queue::fake();
        $administrator = User::factory()->admin()->create();
        $this->actingAs($administrator);
        $image = imagecreatetruecolor(600, 500);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagerectangle($image, 40, 40, 550, 400, imagecolorallocate($image, 0, 0, 0));
        imagesetthickness($image, 5);
        $blue = imagecolorallocate($image, 0, 80, 255);
        imageline($image, 70, 100, 250, 100, $blue);
        imageline($image, 250, 100, 250, 300, $blue);
        imageline($image, 320, 180, 450, 180, imagecolorallocate($image, 240, 60, 0));
        imageline($image, 320, 250, 450, 250, imagecolorallocate($image, 240, 60, 0));
        imageline($image, 60, 450, 180, 450, $blue);
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);
        $upload = $this->post('/api/admin/gis/uploads', ['catalog' => 'franchise', 'route_code' => 'B3', 'image' => UploadedFile::fake()->createWithContent('automatic-fixture.png', $contents)], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('revision.status', 'processing')->assertJsonPath('revision.settings.conversion_mode', 'automatic');
        Queue::assertPushed(ExtractGisRoute::class, fn (ExtractGisRoute $job): bool => $job->automatic);
        $map = GisRouteMap::findOrFail($upload->json('map.id'));
        (new ExtractGisRoute($map->current_revision_id, true))->handle(app(PngRouteExtractor::class));
        $result = $this->getJson('/api/admin/gis/maps/'.$map->id)->assertOk()->assertJsonPath('revision.status', 'draft')->assertJsonPath('revision.settings.automation.state', 'ready')->assertJsonPath('revision.visualization.mode', 'image')->assertJsonCount(1, 'revision.visualization.main')->assertJsonCount(2, 'revision.visualization.benefiting')->assertJsonPath('revision.control_points', [])->assertJsonPath('revision.transform', null);
        $this->assertStringNotContainsString('preview_path', $result->getContent());
        $this->assertStringNotContainsString('gis/previews/', $result->getContent());
        $privatePreview = $result->json('revision.visualization.image_url');
        $this->get($privatePreview)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/api/public/route-maps/franchise/B3/image/'.$map->current_revision_id)->assertNotFound();
        $this->action($map, 'submit')->assertUnprocessable();
        $revision = $map->fresh()->currentRevision;
        $this->putJson('/api/admin/gis/maps/'.$map->id, ['expected_revision_id' => $revision->id, 'geometry' => $revision->geometry, 'control_points' => [], 'settings' => [...$revision->settings, 'reverse_direction' => true], 'alignment_verified' => true])->assertOk();
        $this->action($map, 'submit')->assertOk();
        $this->action($map, 'approve')->assertOk();
        $this->action($map, 'publish')->assertOk();
        $public = $this->getJson('/api/public/route-maps/franchise/B3')->assertOk()->assertJsonPath('visualization.mode', 'image')->assertJsonPath('visualization.reverse_direction', true)->assertJsonCount(0, 'geometry.features');
        $this->assertStringNotContainsString('original_path', $public->getContent());
        $this->assertStringNotContainsString('preview_path', $public->getContent());
        $publicImage = $public->json('visualization.image_url');
        $client = User::factory()->approved()->create();
        $this->actingAs($client)->get($publicImage)->assertOk();
        $this->getJson($privatePreview)->assertForbidden();
        $this->actingAs($administrator);
        $this->action($map, 'archive')->assertOk();
        $this->get($publicImage)->assertNotFound();
    }

    public function test_automatic_conversion_reports_unclear_images_without_fabricating_geometry(): void
    {
        Storage::fake('local');
        Queue::fake();
        $this->actingAs(User::factory()->admin()->create());
        $upload = $this->post('/api/admin/gis/uploads', ['catalog' => 'franchise', 'route_code' => 'B5', 'image' => UploadedFile::fake()->image('blank.png', 500, 500)], ['Accept' => 'application/json'])->assertCreated();
        $map = GisRouteMap::findOrFail($upload->json('map.id'));
        (new ExtractGisRoute($map->current_revision_id, true))->handle(app(PngRouteExtractor::class));
        $this->getJson('/api/admin/gis/maps/'.$map->id)->assertJsonPath('revision.settings.automation.state', 'needs_attention')->assertJsonPath('revision.visualization.main', [])->assertJsonPath('revision.control_points', [])->assertJsonPath('revision.transform', null)->assertJsonPath('revision.geometry.features', []);
        $map->currentRevision->update(['alignment_verified' => true]);
        $this->action($map, 'submit')->assertUnprocessable();
        $this->action($map, 'publish')->assertConflict();
    }

    public function test_affine_fit_preserves_derived_positions_and_rejects_collinear_controls(): void
    {
        $service = app(GisGeometry::class);
        $fit = $service->fit($this->controlPoints(), 500, 500);
        $this->assertLessThan(0.001, $fit['max_error_m']);
        $point = $service->project([250, 250], $fit);
        $this->assertEqualsWithDelta(125.505, $point[0], 0.000001);
        $this->assertEqualsWithDelta(8.945, $point[1], 0.000001);
        $points = array_map(fn (int $x): array => ['x' => $x, 'y' => $x, 'lng' => 125.5 + $x / 50000, 'lat' => 8.95], [0, 100, 200, 300]);
        $this->expectException(ValidationException::class);
        $service->fit($points, 500, 500);
    }

    public function test_map_frame_crop_is_only_a_proposal_and_requires_manual_confirmation(): void
    {
        $image = imagecreatetruecolor(500, 500);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagerectangle($image, 50, 80, 450, 400, imagecolorallocate($image, 0, 0, 0));
        $proposal = app(PngRouteExtractor::class)->suggestCrop($image);
        imagedestroy($image);
        $this->assertSame('detected_frame', $proposal['crop_source']);
        $this->assertFalse($proposal['crop_confirmed']);
        $this->assertSame(50, $proposal['crop']['x']);
        $this->assertSame(80, $proposal['crop']['y']);
        $this->assertSame(401, $proposal['crop']['width']);
        $this->assertSame(321, $proposal['crop']['height']);
    }

    public function test_png_extraction_preserves_separate_benefiting_segments_and_excludes_crop_legends(): void
    {
        Storage::fake('local');
        $image = imagecreatetruecolor(500, 500);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagesetthickness($image, 5);
        $blue = imagecolorallocate($image, 0, 80, 255);
        $orange = imagecolorallocate($image, 240, 60, 0);
        imageline($image, 70, 100, 200, 100, $blue);
        imageline($image, 200, 100, 200, 300, $blue);
        imageline($image, 300, 200, 400, 200, $orange);
        imageline($image, 300, 300, 400, 300, $orange);
        imageline($image, 10, 450, 150, 450, $blue);
        $path = Storage::disk('local')->path('synthetic.png');
        imagepng($image, $path);
        imagedestroy($image);
        $pixels = app(PngRouteExtractor::class)->extract($path, ['crop' => ['x' => 50, 'y' => 50, 'width' => 400, 'height' => 350]]);
        $this->assertCount(1, $pixels['main']);
        $this->assertCount(2, $pixels['benefiting']);
        foreach ($pixels['main'][0] as $point) {
            $this->assertLessThan(400, $point[1]);
        }
        $this->assertGreaterThanOrEqual(3, count($pixels['main'][0]));
    }
}
