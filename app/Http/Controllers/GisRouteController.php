<?php

namespace App\Http\Controllers;

use App\Jobs\ExtractGisRoute;
use App\Models\GisRouteEvent;
use App\Models\GisRouteMap;
use App\Models\GisRouteRevision;
use App\Policies\GisRouteMapPolicy;
use App\Services\AutomaticRouteConverter;
use App\Services\GisGeometry;
use App\Services\PngRouteExtractor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class GisRouteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', GisRouteMap::class);
        $maps = GisRouteMap::with(['currentRevision.author', 'publishedRevision'])->get()->keyBy(fn (GisRouteMap $map): string => $map->catalog.':'.$map->route_code);
        $routes = [];
        foreach (['franchise' => 'franchise_routes', 'special_permit' => 'special_permit_routes'] as $catalog => $table) {
            foreach (DB::table($table)->get()->sort(fn ($a, $b): int => strnatcmp($a->code, $b->code)) as $route) {
                $map = $maps->get($catalog.':'.$route->code);
                $revision = $map?->currentRevision;
                $routes[] = ['catalog' => $catalog, 'code' => $route->code, 'name' => $route->name, 'zone' => $route->code[0], 'map_id' => $map?->id, 'revision_id' => $revision?->id, 'status' => $revision?->status ?? 'not_converted', 'has_png' => (bool) $revision?->original_path, 'published_revision_id' => $map?->published_revision_id, 'updated_at' => $revision?->updated_at, 'assigned_to' => $revision?->author?->name, 'approved_at' => $revision?->approved_at];
            }
        }
        $policy = new GisRouteMapPolicy;

        return response()->json(['routes' => $routes, 'permissions' => collect(['view', 'edit', 'review', 'publish'])->mapWithKeys(fn (string $permission): array => [$permission => $policy->permitted($request->user(), $permission)]), 'max_residual_m' => 75]);
    }

    public function show(GisRouteMap $map): JsonResponse
    {
        Gate::authorize('viewAny', GisRouteMap::class);

        return response()->json($this->details($map));
    }

    public function revision(GisRouteMap $map, GisRouteRevision $revision): JsonResponse
    {
        Gate::authorize('viewAny', GisRouteMap::class);
        abort_unless($revision->gis_route_map_id === $map->id, 404);

        return response()->json(['revision' => $this->revisionData($revision)]);
    }

    public function image(GisRouteMap $map, GisRouteRevision $revision): BinaryFileResponse
    {
        Gate::authorize('viewAny', GisRouteMap::class);
        abort_unless($revision->gis_route_map_id === $map->id && $revision->original_path && Storage::disk('local')->exists($revision->original_path), 404);

        return response()->file(Storage::disk('local')->path($revision->original_path), ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'"]);
    }

    public function upload(Request $request, PngRouteExtractor $extractor): JsonResponse
    {
        Gate::authorize('update', new GisRouteMap);
        $data = $request->validate(['catalog' => ['required', Rule::in(['franchise', 'special_permit'])], 'route_code' => ['required', 'string', 'max:8'], 'expected_revision_id' => ['nullable', 'integer'], 'conversion_mode' => ['sometimes', Rule::in(['automatic', 'manual'])], 'image' => ['required', 'file', 'mimes:png', 'mimetypes:image/png', 'max:12288', 'dimensions:min_width=50,min_height=50,max_width=12000,max_height=12000']]);
        $file = $request->file('image');
        $size = @getimagesize($file->getRealPath());
        abort_unless($size && $size[2] === IMAGETYPE_PNG && $size[0] * $size[1] <= 32000000, 422, 'Upload an intact PNG of at most 32 megapixels.');
        $decoded = @imagecreatefrompng($file->getRealPath());
        abort_unless($decoded, 422, 'This PNG is corrupt or unsupported.');
        $settings = [...$extractor->suggestCrop($decoded), 'conversion_mode' => $data['conversion_mode'] ?? 'automatic'];
        if ($settings['conversion_mode'] === 'automatic') {
            $settings['automation'] = ['state' => 'processing', 'mode' => 'image'];
        }
        imagedestroy($decoded);
        $table = $data['catalog'] === 'franchise' ? 'franchise_routes' : 'special_permit_routes';
        abort_unless(DB::table($table)->where('code', $data['route_code'])->exists(), 422, 'Select an existing transportation route.');
        $path = $file->store('gis/originals', 'local');
        abort_unless($path, 500, 'The PNG could not be stored.');
        try {
            $map = DB::transaction(function () use ($request, $data, $size, $path, $file, $table, $settings): GisRouteMap {
                DB::table($table)->where('code', $data['route_code'])->lockForUpdate()->first();
                $map = GisRouteMap::firstOrCreate(['catalog' => $data['catalog'], 'route_code' => $data['route_code']], [$data['catalog'] === 'franchise' ? 'franchise_route_code' : 'special_permit_route_code' => $data['route_code']]);
                $map = GisRouteMap::lockForUpdate()->findOrFail($map->id);
                $this->expected($map, $data['expected_revision_id'] ?? null);
                $revision = GisRouteRevision::create(['gis_route_map_id' => $map->id, 'status' => $settings['conversion_mode'] === 'automatic' ? 'processing' : 'draft', 'original_path' => $path, 'original_name' => mb_substr($file->getClientOriginalName(), 0, 255), 'image_width' => $size[0], 'image_height' => $size[1], 'settings' => $settings, 'control_points' => [], 'geometry' => ['type' => 'FeatureCollection', 'features' => []], 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
                $map->update(['current_revision_id' => $revision->id]);
                $this->event($map, $revision, $request, 'png_uploaded');
                if ($settings['conversion_mode'] === 'automatic') {
                    ExtractGisRoute::dispatch($revision->id, true)->afterCommit();
                }

                return $map;
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }

        return response()->json($this->details($map), 201);
    }

    public function save(Request $request, GisRouteMap $map, GisGeometry $geometry): JsonResponse
    {
        Gate::authorize('update', $map);
        abort_if(strlen($request->getContent()) > 2500000, 413, 'The GIS draft is too large.');
        $data = $request->validate(['expected_revision_id' => ['required', 'integer'], 'geometry' => ['required', 'array'], 'control_points' => ['present', 'array', 'max:30'], 'alignment_verified' => ['required', 'boolean'], 'settings' => ['required', 'array']]);
        $clean = $geometry->validate($data['geometry']);
        $this->settings($data['settings']);
        DB::transaction(function () use ($request, $map, $geometry, $data, $clean): void {
            $map = GisRouteMap::lockForUpdate()->findOrFail($map->id);
            $this->expected($map, $data['expected_revision_id']);
            $previous = $map->currentRevision;
            abort_if($previous->status === 'processing', 409, 'Wait for extraction to finish.');
            $complete = array_filter($data['control_points'], fn ($point): bool => is_array($point) && count(array_filter(['x', 'y', 'lng', 'lat'], fn (string $key): bool => isset($point[$key]) && is_numeric($point[$key]))) === 4);
            $transform = count($complete) >= 4 && count($complete) === count($data['control_points']) ? $geometry->fit($data['control_points'], $previous->image_width, $previous->image_height) : null;
            $savedSettings = $data['settings'];
            $savedSettings['conversion_mode'] = $previous->settings['conversion_mode'] ?? 'manual';
            if (isset($previous->settings['automation'])) {
                $savedSettings['automation'] = $previous->settings['automation'];
            } else {
                unset($savedSettings['automation']);
            }
            $revision = $this->copy($previous, $request);
            $revision->fill(['geometry' => $clean, 'control_points' => $data['control_points'], 'transform' => $transform, 'settings' => $savedSettings, 'alignment_verified' => $data['alignment_verified']])->save();
            $map->update(['current_revision_id' => $revision->id]);
            $this->event($map, $revision, $request, 'draft_saved');
        });

        return response()->json($this->details($map->fresh()));
    }

    public function action(Request $request, GisRouteMap $map, GisGeometry $geometry): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['automatic', 'extract', 'align', 'submit', 'approve', 'reject', 'publish', 'archive'])], 'expected_revision_id' => ['required', 'integer'], 'notes' => ['nullable', 'string', 'max:5000']]);
        $action = $data['action'];
        Gate::authorize(in_array($action, ['approve', 'reject'], true) ? 'review' : (in_array($action, ['publish', 'archive'], true) ? 'publish' : 'update'), $map);
        DB::transaction(function () use ($request, $map, $geometry, $data, $action): void {
            $map = GisRouteMap::lockForUpdate()->findOrFail($map->id);
            $this->expected($map, $data['expected_revision_id']);
            $revision = $map->currentRevision;
            abort_if($revision->status === 'processing', 409, 'Wait for image processing to finish.');
            if (in_array($action, ['automatic', 'extract', 'align'], true)) {
                $revision = $this->copy($revision, $request);
                if ($action === 'automatic') {
                    $revision->fill(['settings' => [...($revision->settings ?? []), 'conversion_mode' => 'automatic', 'automation' => ['state' => 'processing', 'mode' => 'image']], 'status' => 'processing', 'geometry' => ['type' => 'FeatureCollection', 'features' => []], 'transform' => null, 'control_points' => [], 'pixel_paths' => null, 'alignment_verified' => false])->save();
                    ExtractGisRoute::dispatch($revision->id, true)->afterCommit();
                } elseif ($action === 'extract') {
                    $this->settings($revision->settings ?? []);
                    abort_unless($revision->settings['crop_confirmed'] ?? false, 422, 'Confirm that the selected crop excludes legends and page decorations.');
                    $revision->fill(['settings' => [...($revision->settings ?? []), 'conversion_mode' => 'manual'], 'status' => 'processing', 'geometry' => ['type' => 'FeatureCollection', 'features' => []], 'transform' => null, 'pixel_paths' => null, 'alignment_verified' => false])->save();
                    ExtractGisRoute::dispatch($revision->id)->afterCommit();
                } else {
                    abort_unless($revision->pixel_paths, 422, 'Extract pixel paths before aligning the PNG.');
                    $transform = $geometry->fit($revision->control_points ?? [], $revision->image_width, $revision->image_height);
                    $converted = $geometry->validate($geometry->convert($revision->pixel_paths, $transform));
                    $revision->fill(['settings' => [...($revision->settings ?? []), 'conversion_mode' => 'manual'], 'geometry' => $converted, 'transform' => $transform, 'alignment_verified' => false])->save();
                }
                $map->update(['current_revision_id' => $revision->id]);
            } elseif ($action === 'submit') {
                abort_unless(in_array($revision->status, ['draft', 'rejected'], true), 409, 'Only an editable draft may be submitted.');
                $this->ready($revision, $geometry);
                $revision->update(['status' => 'needs_review', 'review_notes' => null, 'updated_by' => $request->user()->id]);
            } elseif (in_array($action, ['approve', 'reject'], true)) {
                abort_unless($revision->status === 'needs_review', 409, 'This revision is not awaiting review.');
                abort_if($action === 'reject' && ! trim($data['notes'] ?? ''), 422, 'Explain the corrections required before rejecting.');
                if ($action === 'approve') {
                    $this->ready($revision, $geometry);
                }
                $revision->update(['status' => $action === 'approve' ? 'approved' : 'rejected', 'review_notes' => $data['notes'] ?? null, 'reviewed_by' => $request->user()->id, 'approved_by' => $action === 'approve' ? $request->user()->id : null, 'approved_at' => $action === 'approve' ? now() : null]);
            } elseif ($action === 'publish') {
                abort_unless($revision->status === 'approved' && $revision->approved_by, 409, 'Approve this exact revision before publishing.');
                $this->ready($revision, $geometry);
                $revision->update(['status' => 'published', 'published_by' => $request->user()->id, 'published_at' => now()]);
                $map->update(['published_revision_id' => $revision->id]);
            } else {
                $map->update(['published_revision_id' => null]);
                $revision = $this->copy($revision, $request);
                $revision->update(['status' => 'archived']);
                $map->update(['current_revision_id' => $revision->id]);
            }
            $this->event($map, $revision, $request, $action, $data['notes'] ?? null);
        });

        return response()->json($this->details($map->fresh()));
    }

    public function publishedIndex(): JsonResponse
    {
        return response()->json(['maps' => GisRouteMap::whereHas('publishedRevision', fn ($query) => $query->where('status', 'published')->whereNotNull('approved_at'))->with('publishedRevision:id,published_at')->get()->map(fn (GisRouteMap $map): array => ['catalog' => $map->catalog, 'route_code' => $map->route_code, 'revision_id' => $map->published_revision_id, 'published_at' => $map->publishedRevision->published_at])]);
    }

    public function published(Request $request, string $catalog, string $code): Response
    {
        $map = GisRouteMap::where('catalog', $catalog)->where('route_code', $code)->whereHas('publishedRevision', fn ($query) => $query->where('status', 'published')->whereNotNull('approved_at'))->firstOrFail();
        $payload = Cache::remember('gis-published:'.$map->published_revision_id, 3600, function () use ($map): array {
            $revision = $map->publishedRevision;

            return ['catalog' => $map->catalog, 'route_code' => $map->route_code, 'revision_id' => $revision->id, 'published_at' => $revision->published_at, 'geometry' => $revision->geometry, ...(($revision->settings['conversion_mode'] ?? null) === 'automatic' ? ['visualization' => app(AutomaticRouteConverter::class)->visualization($revision, '/api/public/route-maps/'.$map->catalog.'/'.$map->route_code.'/image/'.$revision->id)] : [])];
        });
        $response = response()->json($payload)->setEtag('gis-'.$map->published_revision_id)->header('Cache-Control', 'public, no-cache');
        $response->isNotModified($request);

        return $response;
    }

    private function expected(GisRouteMap $map, ?int $expected): void
    {
        abort_unless($map->current_revision_id === $expected, 409, 'This map changed in another session. Reopen it before saving.');
    }

    private function ready(GisRouteRevision $revision, GisGeometry $geometry): void
    {
        if (($revision->settings['conversion_mode'] ?? null) === 'automatic') {
            app(AutomaticRouteConverter::class)->assertReady($revision);

            return;
        }
        abort_unless($revision->settings['crop_confirmed'] ?? false, 422, 'Verify the map crop before review.');
        abort_unless($revision->alignment_verified, 422, 'Confirm that the crop, route alignment, markers, and direction were manually verified.');
        $transform = $geometry->fit($revision->control_points ?? [], $revision->image_width, $revision->image_height);
        abort_if($transform['max_error_m'] > 75, 422, 'Control point residuals exceed 75 m. Correct the image alignment before review.');
        $geometry->validate($revision->geometry ?? [], true);
    }

    private function copy(GisRouteRevision $previous, Request $request): GisRouteRevision
    {
        $revision = $previous->replicate(['status', 'processing_error', 'review_notes', 'created_by', 'updated_by', 'reviewed_by', 'approved_by', 'published_by', 'approved_at', 'published_at']);
        $revision->fill(['status' => 'draft', 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id, 'alignment_verified' => false])->save();

        return $revision;
    }

    private function settings(array $settings): void
    {
        validator($settings, ['reverse_direction' => ['sometimes', 'boolean'], 'crop_confirmed' => ['sometimes', 'boolean'], 'crop' => ['required', 'array:x,y,width,height'], 'crop.x' => ['required', 'integer', 'min:0'], 'crop.y' => ['required', 'integer', 'min:0'], 'crop.width' => ['required', 'integer', 'between:10,12000'], 'crop.height' => ['required', 'integer', 'between:10,12000'], 'main' => ['sometimes', 'array:hue_min,hue_max,saturation_min,value_min,target_rgb,color_distance'], 'benefiting' => ['sometimes', 'array:hue_min,hue_max,saturation_min,value_min,target_rgb,color_distance'], '*.target_rgb' => ['sometimes', 'array', 'size:3'], '*.target_rgb.*' => ['numeric', 'between:0,255'], '*.color_distance' => ['sometimes', 'numeric', 'between:0,442'], 'enhance' => ['sometimes', 'boolean'], 'analysis_limit' => ['sometimes', 'integer', 'between:500,1500'], 'min_component_pixels' => ['sometimes', 'integer', 'between:5,40'], 'exclusions' => ['sometimes', 'array', 'max:100'], 'exclusions.*.x' => ['required', 'numeric', 'between:0,12000'], 'exclusions.*.y' => ['required', 'numeric', 'between:0,12000'], 'exclusions.*.width' => ['required', 'numeric', 'between:1,12000'], 'exclusions.*.height' => ['required', 'numeric', 'between:1,12000'], '*.hue_min' => ['sometimes', 'numeric', 'between:0,360'], '*.hue_max' => ['sometimes', 'numeric', 'between:0,360'], '*.saturation_min' => ['sometimes', 'numeric', 'between:0,1'], '*.value_min' => ['sometimes', 'numeric', 'between:0,1']])->validate();
    }

    private function event(GisRouteMap $map, GisRouteRevision $revision, Request $request, string $action, ?string $notes = null): void
    {
        GisRouteEvent::create(['gis_route_map_id' => $map->id, 'gis_route_revision_id' => $revision->id, 'actor_id' => $request->user()->id, 'action' => $action, 'notes' => $notes]);
    }

    public function preview(GisRouteMap $map, GisRouteRevision $revision): BinaryFileResponse
    {
        Gate::authorize('viewAny', GisRouteMap::class);
        abort_unless($revision->gis_route_map_id === $map->id, 404);

        return $this->previewFile($revision, false);
    }

    public function publishedImage(string $catalog, string $code, GisRouteRevision $revision): BinaryFileResponse
    {
        $map = GisRouteMap::where('catalog', $catalog)->where('route_code', $code)->where('published_revision_id', $revision->id)->firstOrFail();
        abort_unless($revision->gis_route_map_id === $map->id && $revision->status === 'published' && $revision->approved_at, 404);

        return $this->previewFile($revision, true);
    }

    private function previewFile(GisRouteRevision $revision, bool $public): BinaryFileResponse
    {
        $path = $revision->pixel_paths['preview_path'] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Content-Type' => 'image/png', 'Cache-Control' => $public ? 'public, no-cache' : 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'"]);
    }

    private function revisionData(GisRouteRevision $revision): array
    {
        $pixels = $revision->pixel_paths;
        if ($pixels) {
            unset($pixels['preview_path']);
        }
        $previewUrl = '/api/admin/gis/maps/'.$revision->gis_route_map_id.'/revisions/'.$revision->id.'/preview';
        $automatic = ($revision->settings['conversion_mode'] ?? null) === 'automatic';

        return [...$revision->only(['id', 'status', 'original_name', 'image_width', 'image_height', 'settings', 'control_points', 'transform', 'geometry', 'processing_error', 'review_notes', 'alignment_verified', 'created_by', 'updated_by', 'reviewed_by', 'approved_by', 'published_by', 'approved_at', 'published_at', 'updated_at']), 'pixel_paths' => $pixels, 'visualization' => $automatic && isset($revision->pixel_paths['preview_path']) ? app(AutomaticRouteConverter::class)->visualization($revision, $previewUrl) : null, 'image_url' => $revision->original_path ? '/api/admin/gis/maps/'.$revision->gis_route_map_id.'/revisions/'.$revision->id.'/image' : null];
    }

    private function details(GisRouteMap $map): array
    {
        $map->load('currentRevision');

        return ['map' => $map->only(['id', 'catalog', 'route_code', 'current_revision_id', 'published_revision_id']), 'revision' => $map->currentRevision ? $this->revisionData($map->currentRevision) : null, 'versions' => $map->revisions()->with('author')->latest('id')->get(['id', 'gis_route_map_id', 'status', 'updated_by', 'created_at', 'approved_at', 'published_at'])->map(fn (GisRouteRevision $revision): array => [...$revision->only(['id', 'status', 'created_at', 'approved_at', 'published_at']), 'author' => $revision->author?->name]), 'events' => $map->events()->with('actor')->latest('id')->limit(150)->get()->map(fn (GisRouteEvent $event): array => ['id' => $event->id, 'revision_id' => $event->gis_route_revision_id, 'action' => $event->action, 'notes' => $event->notes, 'actor' => $event->actor?->name ?? 'System', 'at' => $event->created_at])];
    }
}
