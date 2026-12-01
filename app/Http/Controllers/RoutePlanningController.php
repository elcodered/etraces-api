<?php

namespace App\Http\Controllers;

use App\Models\GisRouteMap;
use App\Policies\GisRouteMapPolicy;
use App\Services\KmlRouteFile;
use App\Services\RoutePlanningGeometry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RoutePlanningController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', GisRouteMap::class);

        return response()->json(['scenarios' => DB::table('route_planning_scenarios')->latest('updated_at')->get(['id', 'name', 'notes', 'version', 'tolerance_m', 'updated_at']), 'can_edit' => (new GisRouteMapPolicy)->update($request->user(), new GisRouteMap)]);
    }

    public function show(int $scenario): JsonResponse
    {
        Gate::authorize('viewAny', GisRouteMap::class);

        return response()->json(['scenario' => $this->scenario($scenario)]);
    }

    public function publicMap(): JsonResponse
    {
        $scenarios = DB::table('route_planning_scenarios')->latest('updated_at')->latest('id')->cursor(['name', 'version', 'routes']);
        foreach ($scenarios as $scenario) {
            $routes = collect(json_decode($scenario->routes, true, flags: JSON_THROW_ON_ERROR))
                ->filter(fn (array $route): bool => $route['kind'] === 'existing' && $route['visible'])
                ->map(fn (array $route): array => collect($route)->only(['id', 'name', 'kind', 'color', 'visible', 'lines'])->all())->values()->all();
            if ($routes) {
                return response()->json(['map' => ['name' => $scenario->name, 'version' => $scenario->version, 'routes' => $routes]]);
            }
        }

        return response()->json(['map' => null]);
    }

    public function store(Request $request, RoutePlanningGeometry $geometry): JsonResponse
    {
        return $this->persist($request, $geometry);
    }

    public function update(Request $request, int $scenario, RoutePlanningGeometry $geometry): JsonResponse
    {
        return $this->persist($request, $geometry, $scenario);
    }

    private function persist(Request $request, RoutePlanningGeometry $geometry, ?int $scenario = null): JsonResponse
    {
        Gate::authorize('update', new GisRouteMap);
        abort_if(strlen($request->getContent()) > 4000000, 413, 'This scenario is too large.');
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'notes' => ['nullable', 'string', 'max:5000'], 'routes' => ['present', 'array', 'max:100'], 'tolerance_m' => ['required', 'integer', 'between:1,30'], 'expected_version' => [$scenario ? 'required' : 'nullable', 'integer', 'min:1']]);
        $routes = $geometry->validate($data['routes']);
        $id = DB::transaction(function () use ($request, $scenario, $data, $routes): int {
            $previous = $scenario ? DB::table('route_planning_scenarios')->where('id', $scenario)->lockForUpdate()->first() : null;
            abort_if($scenario && ! $previous, 404);
            abort_if($previous && $previous->version !== $data['expected_version'], 409, 'This scenario changed in another session. Reload it before saving.');
            $version = $previous ? $previous->version + 1 : 1;
            $values = ['name' => trim($data['name']), 'notes' => $data['notes'] ?? '', 'routes' => json_encode($routes, JSON_THROW_ON_ERROR), 'tolerance_m' => $data['tolerance_m'], 'version' => $version, 'updated_by' => $request->user()->id, 'updated_at' => now()];
            if ($previous) {
                DB::table('route_planning_scenarios')->where('id', $scenario)->update($values);
                $id = $scenario;
            } else {
                $id = DB::table('route_planning_scenarios')->insertGetId([...$values, 'created_by' => $request->user()->id, 'created_at' => now()]);
            }
            DB::table('route_planning_events')->insert(['scenario_id' => $id, 'version' => $version, 'actor_id' => $request->user()->id, 'action' => $previous ? 'updated' : 'created', 'snapshot' => json_encode(['name' => $values['name'], 'notes' => $values['notes'], 'routes' => $routes, 'tolerance_m' => $data['tolerance_m']], JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return $id;
        });

        return response()->json(['scenario' => $this->scenario($id)], $scenario ? 200 : 201);
    }

    public function import(Request $request, KmlRouteFile $files): JsonResponse
    {
        Gate::authorize('update', new GisRouteMap);
        $data = $request->validate(['file' => ['required', 'file', 'max:4096'], 'kind' => ['required', Rule::in(['existing', 'proposed', 'auto'])]]);
        $file = $request->file('file');

        return response()->json($files->read($file->get(), $file->getClientOriginalName(), $data['kind']));
    }

    public function compare(Request $request, RoutePlanningGeometry $geometry): JsonResponse
    {
        Gate::authorize('viewAny', GisRouteMap::class);
        abort_if(strlen($request->getContent()) > 4000000, 413, 'This comparison is too large.');
        $data = $request->validate(['routes' => ['present', 'array', 'max:100'], 'tolerance_m' => ['required', 'integer', 'between:1,30']]);

        return response()->json($geometry->compare($data['routes'], $data['tolerance_m']));
    }

    public function export(Request $request, KmlRouteFile $files): JsonResponse
    {
        Gate::authorize('viewAny', GisRouteMap::class);
        abort_if(strlen($request->getContent()) > 4000000, 413, 'This export is too large.');
        $data = $request->validate(['name' => ['required', 'string', 'max:160'], 'routes' => ['present', 'array', 'max:100']]);

        return response()->json(['filename' => (Str::slug($data['name']) ?: 'route-scenario').'.kml', 'kml' => $files->write($data['routes'], $data['name'])]);
    }

    public function publishedRoutes(): JsonResponse
    {
        Gate::authorize('viewAny', GisRouteMap::class);
        $routes = [];
        $skipped = 0;
        foreach (GisRouteMap::whereHas('publishedRevision', fn ($query) => $query->where('status', 'published')->whereNotNull('approved_at'))->with('publishedRevision')->get() as $map) {
            $revision = $map->publishedRevision;
            if (($revision->settings['conversion_mode'] ?? null) === 'automatic') {
                $skipped++;

                continue;
            }
            $lines = [];
            foreach ($revision->geometry['features'] ?? [] as $feature) {
                if (($feature['properties']['layer'] ?? '') === 'main' && $feature['geometry']['type'] === 'LineString') {
                    $lines[] = $feature['geometry']['coordinates'];
                }
            }
            if (! $lines) {
                continue;
            }
            $table = $map->catalog === 'franchise' ? 'franchise_routes' : 'special_permit_routes';
            $name = DB::table($table)->where('code', $map->route_code)->value('name');
            $routes[] = ['id' => 'published:'.$map->id.':'.$revision->id, 'name' => $map->route_code.' · '.$name, 'kind' => 'existing', 'color' => '#1976d2', 'visible' => true, 'source' => ($map->catalog === 'franchise' ? 'Franchise' : 'Special Permit').' published revision '.$revision->id, 'lines' => $lines];
        }

        return response()->json(['routes' => $routes, 'skipped_image_maps' => $skipped]);
    }

    private function scenario(int $id): array
    {
        $scenario = DB::table('route_planning_scenarios')->where('id', $id)->first();
        abort_unless($scenario, 404);

        unset($scenario->public_snapshot);

        return [...(array) $scenario, 'routes' => json_decode($scenario->routes, true, flags: JSON_THROW_ON_ERROR), 'history' => DB::table('route_planning_events')->where('scenario_id', $id)->latest('id')->limit(50)->get(['version', 'action', 'created_at'])];
    }
}
