<?php

namespace App\Http\Controllers;

use App\Http\Resources\FranchiseApplicationResource;
use App\Models\FranchiseApplication;
use App\Models\FranchiseDocument;
use App\Models\User;
use App\Services\ApplicationReviewWorkflow;
use Illuminate\Http\File;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FranchiseApplicationController extends Controller
{
    private function resource(FranchiseApplication $application): FranchiseApplicationResource
    {
        $table = $application->application_type === 'special_permit' ? 'special_permit_routes' : 'franchise_routes';
        $application->setAttribute('current_authorized_units', DB::table($table)->where('code', $application->special_permit_route_code ?? $application->route_code)->value('authorized_units'));

        return new FranchiseApplicationResource($application->load(['user', 'evaluator', 'units', 'documents.user', 'documents.reviewer', 'documents.application', 'events.actor']));
    }

    private function assertDraftType(string $type): void
    {
        abort_unless(in_array($type, ['new', 'renewal', 'dropping_substitution', 'special_permit'], true), 404);
    }

    public function drafts(Request $request): JsonResponse
    {
        $drafts = DB::table('franchise_drafts')->where('user_id', $request->user()->id)->latest('updated_at')->get();

        return response()->json(['drafts' => $drafts->map(function ($draft): array {
            $payload = json_decode($draft->payload, true);

            return ['id' => $draft->uuid, 'application_type' => $draft->application_type, 'step' => min($payload['step'], $draft->application_type === 'special_permit' ? 2 : 3), 'route_code' => $payload['route_code'] ?? '', 'updated_at' => $draft->updated_at];
        })]);
    }

    public function draft(Request $request, string $type): JsonResponse
    {
        $this->assertDraftType($type);
        $draft = DB::table('franchise_drafts')->where('user_id', $request->user()->id)->where('application_type', $type)->first();
        if (! $draft) {
            return response()->json(['draft' => null]);
        }
        $payload = json_decode($draft->payload, true);
        if ($type === 'special_permit') {
            $payload['units'] = array_map(fn (array $unit): array => [...$unit, 'body' => null], $payload['units']);
        }
        $documents = FranchiseDocument::where('draft_uuid', $draft->uuid)->where('user_id', $request->user()->id)->whereNull('franchise_application_id')->get()->keyBy('uuid');
        $payload['step'] = min($payload['step'], $type === 'special_permit' ? 2 : 3);
        $payload['files'] = [];
        foreach ($payload['uploads'] ?? [] as $slot => $uuids) {
            $payload['files'][$slot] = collect($uuids)->map(function ($uuid) use ($documents): ?array {
                $document = $documents->get($uuid);

                return $document && Storage::disk('local')->exists($document->path) ? ['id' => $document->uuid, 'name' => $document->original_name, 'size' => $document->size] : null;
            })->filter()->values()->all();
        }

        return response()->json(['draft' => ['id' => $draft->uuid, 'payload' => $payload, 'updated_at' => $draft->updated_at]]);
    }

    public function saveDraft(Request $request, string $type): JsonResponse
    {
        $this->assertDraftType($type);
        abort_if(strlen($request->getContent()) > 300000, 413, 'This draft is too large.');
        $data = $request->validate([
            'submission_key' => ['required', 'uuid'], 'step' => ['required', 'integer', 'between:0,'.($type === 'special_permit' ? 2 : 3)],
            'route_code' => ['nullable', 'string', 'max:8'], 'unit_count' => ['nullable', 'string', 'max:5'],
            'franchise_number' => ['nullable', 'string', 'max:100'],
            'operation' => ['nullable', Rule::in(array_keys(config('special_permit.reasons')))],
            'reason' => ['nullable', 'string', 'max:5000'],
            'confirmed_dropped_units' => ['present', 'array', 'max:500'], 'confirmed_dropped_units.*' => ['integer', 'min:1'],
            'units' => ['required', 'array', 'max:500'], 'units.*' => ['array:id,mv,body,plate,replacement'],
            'units.*.id' => ['required', 'integer', 'min:1', 'distinct'],
            'units.*.mv' => ['nullable', 'string', 'max:100'], 'units.*.body' => ['nullable', 'string', 'max:100'], 'units.*.plate' => ['nullable', 'string', 'max:100'],
            'units.*.replacement' => ['required', 'array:mv,body,plate'],
            'units.*.replacement.*' => ['nullable', 'string', 'max:100'],
            'uploads' => ['present', 'array', 'max:1600'], 'uploads.*' => ['array', 'max:10'], 'uploads.*.*' => ['uuid'],
        ]);
        if ($type === 'special_permit') {
            $data['units'] = array_map(fn (array $unit): array => [...$unit, 'body' => null], $data['units']);
        }
        DB::transaction(function () use ($request, $data, $type): void {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_if(FranchiseApplication::where('user_id', $request->user()->id)->where('submission_key', $data['submission_key'])->exists(), 409, 'This draft has already been submitted.');
            abort_if(DB::table('franchise_drafts')->where('uuid', $data['submission_key'])->where(fn ($query) => $query->where('user_id', '!=', $request->user()->id)->orWhere('application_type', '!=', $type))->exists(), 404);
            $draft = DB::table('franchise_drafts')->where('user_id', $request->user()->id)->where('application_type', $type)->first();
            abort_if($draft && $draft->uuid !== $data['submission_key'], 409, 'An existing draft is available. Reopen the application to continue it.');
            $ids = collect($data['uploads'])->flatten()->all();
            abort_if(count($ids) !== count(array_unique($ids)), 422, 'Each draft attachment must be a separate upload.');
            $documents = FranchiseDocument::whereIn('uuid', $ids)->where('user_id', $request->user()->id)->whereNull('franchise_application_id')->where(fn ($query) => $query->whereNull('draft_uuid')->orWhere('draft_uuid', $data['submission_key']))->lockForUpdate()->get()->keyBy('uuid');
            foreach ($data['uploads'] as $slot => $uuids) {
                $key = preg_replace('/-\d+$/', '', $slot);
                abort_unless(array_key_exists($key, config('franchise.documents')), 422, 'Unknown draft document type.');
                foreach ($uuids as $uuid) {
                    $document = $documents->get($uuid);
                    abort_unless($document && $document->key === $key && Storage::disk('local')->exists($document->path), 422, 'A draft attachment is unavailable. Select that file again.');
                }
            }
            DB::table('franchise_drafts')->updateOrInsert(['uuid' => $data['submission_key']], ['user_id' => $request->user()->id, 'application_type' => $type, 'payload' => json_encode($data, JSON_THROW_ON_ERROR), 'created_at' => $draft?->created_at ?? now(), 'updated_at' => now()]);
            FranchiseDocument::where('draft_uuid', $data['submission_key'])->whereNull('franchise_application_id')->whereNotIn('uuid', $ids)->update(['draft_uuid' => null, 'created_at' => now()]);
            FranchiseDocument::whereIn('id', $documents->pluck('id'))->update(['draft_uuid' => $data['submission_key']]);
        });

        return response()->json(['message' => 'Draft saved.', 'saved_at' => now()->toIso8601String()]);
    }

    public function routes(Request $request): JsonResponse
    {
        return $this->routeCatalog($request->query('application_type') === 'new');
    }

    private function routeCatalog(bool $inactiveOnly = false): JsonResponse
    {
        $counts = DB::table('existing_route_units')->selectRaw('route_code, COUNT(*) as total')->groupBy('route_code')->pluck('total', 'route_code');

        return response()->json(['routes' => DB::table('franchise_routes')->when($inactiveOnly, fn ($query) => $query->where('status', 'inactive'))->get()->sort(fn ($a, $b): int => strnatcmp($a->code, $b->code))->values()->map(fn ($route): array => ['code' => $route->code, 'name' => $route->name, 'authorizedUnits' => $route->authorized_units, 'approvedOperationalUnits' => (int) $route->approved_operational_units, 'existingUnitCount' => (int) ($counts[$route->code] ?? 0), 'status' => $route->status])]);
    }

    public function updateAuthorizedUnits(Request $request, string $code): JsonResponse
    {
        abort_unless($request->user()->hasAccessRole('admin'), 403);
        $data = $request->validate(['authorized_units' => ['required', 'integer', 'min:0', 'max:4294967295']]);
        DB::transaction(function () use ($request, $code, $data): void {
            $route = DB::table('franchise_routes')->where('code', $code)->lockForUpdate()->first();
            abort_unless($route, 404);
            if ((int) $route->authorized_units !== (int) $data['authorized_units']) {
                DB::table('franchise_routes')->where('code', $code)->update(['authorized_units' => $data['authorized_units']]);
                $this->recordRouteUnitEvent($request, $code, null, 'allocation_updated', ['authorized_units' => (int) $route->authorized_units], ['authorized_units' => (int) $data['authorized_units']]);
            }
        });

        return response()->json(['code' => $code, 'authorizedUnits' => (int) $data['authorized_units']]);
    }

    public function updateOperationalUnitLimit(Request $request, string $code): JsonResponse
    {
        abort_unless($request->user()->hasAccessRole('admin'), 403);
        $data = $request->validate(['approved_operational_units' => ['required', 'integer', 'min:0', 'max:4294967295']]);
        DB::transaction(function () use ($request, $code, $data): void {
            $route = DB::table('franchise_routes')->where('code', $code)->lockForUpdate()->first();
            abort_unless($route, 404);
            if ((int) $route->approved_operational_units !== (int) $data['approved_operational_units']) {
                DB::table('franchise_routes')->where('code', $code)->update(['approved_operational_units' => $data['approved_operational_units']]);
                $this->recordRouteUnitEvent($request, $code, null, 'operational_limit_updated', ['approved_operational_units' => (int) $route->approved_operational_units], ['approved_operational_units' => (int) $data['approved_operational_units']]);
            }
        });

        return response()->json(['code' => $code, 'approvedOperationalUnits' => (int) $data['approved_operational_units']]);
    }

    public function existingRouteUnits(Request $request, string $code): JsonResponse
    {
        abort_unless($request->user()->hasAccessRole('admin', 'evaluator'), 403);
        $route = DB::table('franchise_routes')->where('code', $code)->first();
        abort_unless($route, 404);

        $events = DB::table('existing_route_unit_events as events')->join('users', 'users.id', '=', 'events.actor_id')
            ->where('events.route_code', $code)->orderByDesc('events.id')
            ->get(['events.id', 'events.unit_id', 'events.action', 'events.before', 'events.after', 'events.created_at', 'users.name as actor'])
            ->map(fn ($event): array => ['id' => $event->id, 'unit_id' => $event->unit_id, 'action' => $event->action, 'before' => $event->before ? json_decode($event->before, true) : null, 'after' => $event->after ? json_decode($event->after, true) : null, 'at' => Carbon::parse($event->created_at)->toIso8601String(), 'actor' => $event->actor]);

        return response()->json(['approvedOperationalUnits' => (int) $route->approved_operational_units, 'units' => DB::table('existing_route_units')->where('route_code', $code)->orderBy('body')->get(['id', 'route_code', 'plate', 'body', 'mv']), 'events' => $events, 'edit_count' => $events->where('action', 'updated')->count()]);
    }

    public function saveExistingRouteUnit(Request $request, string $code, ?int $unit = null): JsonResponse
    {
        abort_unless($request->user()->hasAccessRole('admin', 'evaluator'), 403);
        abort_unless(DB::table('franchise_routes')->where('code', $code)->exists(), 404);
        abort_if($unit !== null && ! $request->user()->hasAccessRole('admin'), 403, 'Request administrator approval to edit an existing unit.');
        if ($unit !== null) {
            abort_unless(DB::table('existing_route_units')->where('route_code', $code)->where('id', $unit)->exists(), 404);
        }
        foreach (['plate', 'body', 'mv'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => Str::upper(trim($request->input($field)))]);
            }
        }
        $data = $request->validate([
            'plate' => ['required', 'string', 'max:100', Rule::unique('existing_route_units', 'plate')->ignore($unit)],
            'body' => ['required', 'string', 'max:100', Rule::unique('existing_route_units', 'body')->where('route_code', $code)->ignore($unit)],
            'mv' => ['required', 'string', 'max:100', Rule::unique('existing_route_units', 'mv')->ignore($unit)],
        ]);
        $unit = DB::transaction(function () use ($request, $code, $unit, $data): int {
            $route = DB::table('franchise_routes')->where('code', $code)->lockForUpdate()->first();
            abort_unless($route, 404);
            abort_if(! $request->user()->hasAccessRole('admin') && $route->status !== 'active', 403, 'Evaluators can add existing units to active routes only.');
            $before = $unit === null ? null : DB::table('existing_route_units')->where('route_code', $code)->where('id', $unit)->lockForUpdate()->first(['plate', 'body', 'mv']);
            abort_if($unit !== null && ! $before, 404);
            if ($before && (array) $before === $data) {
                return $unit;
            }
            $values = [...$data, 'updated_by' => $request->user()->id, 'updated_at' => now()];
            if ($unit === null) {
                $encodedCount = DB::table('existing_route_units')->where('route_code', $code)->count();
                abort_if($encodedCount >= (int) $route->approved_operational_units, 422, 'The admin-approved operational-unit limit has been reached. Ask an administrator to increase the limit before encoding another unit.');
                $unit = DB::table('existing_route_units')->insertGetId([...$values, 'route_code' => $code, 'created_by' => $request->user()->id, 'created_at' => now()]);
            } else {
                DB::table('existing_route_units')->where('route_code', $code)->where('id', $unit)->update($values);
            }
            $this->recordRouteUnitEvent($request, $code, $unit, $before ? 'updated' : 'added', $before ? (array) $before : null, $data);

            return $unit;
        });

        return response()->json(['unit' => DB::table('existing_route_units')->where('id', $unit)->first(['id', 'route_code', 'plate', 'body', 'mv'])]);
    }

    public function deleteExistingRouteUnit(Request $request, string $code, int $unit): JsonResponse
    {
        abort_unless($request->user()->hasAccessRole('admin'), 403);
        DB::transaction(function () use ($request, $code, $unit): void {
            $before = DB::table('existing_route_units')->where('route_code', $code)->where('id', $unit)->lockForUpdate()->first(['plate', 'body', 'mv']);
            abort_unless($before, 404);
            DB::table('existing_route_units')->where('route_code', $code)->where('id', $unit)->delete();
            $this->recordRouteUnitEvent($request, $code, $unit, 'removed', (array) $before, null);
        });

        return response()->json(['message' => 'Existing unit removed from this route.']);
    }

    private function recordRouteUnitEvent(Request $request, string $code, ?int $unit, string $action, ?array $before, ?array $after): void
    {
        DB::table('existing_route_unit_events')->insert([
            'route_code' => $code, 'unit_id' => $unit, 'actor_id' => $request->user()->id, 'action' => $action,
            'before' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public function updateRouteStatus(Request $request, string $code): JsonResponse
    {
        abort_unless($request->user()->hasAccessRole('admin'), 403);
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'inactive'])]]);
        abort_unless(DB::table('franchise_routes')->where('code', $code)->exists(), 404);
        DB::table('franchise_routes')->where('code', $code)->update(['status' => $data['status']]);

        return response()->json(['code' => $code, 'status' => $data['status']]);
    }

    public function specialPermitRoutes(): JsonResponse
    {
        return response()->json([
            'routes' => DB::table('special_permit_routes')->get()->sort(fn ($a, $b): int => strnatcmp($a->code, $b->code))->values()->map(fn ($route): array => ['code' => $route->code, 'name' => $route->name, 'status' => $route->status, 'authorizedUnits' => $route->authorized_units]),
        ]);
    }

    public function publicTransportRoutes(): JsonResponse
    {
        return response()->json(['catalogs' => [
            ['id' => 'franchise', 'label' => 'Franchise TRP', 'routes' => $this->routeCatalog()->getData(true)['routes']],
            ['id' => 'special_permit', 'label' => 'Special Permit', 'routes' => $this->specialPermitRoutes()->getData(true)['routes']],
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = FranchiseApplication::with(['user', 'evaluator', 'units', 'documents.user', 'documents.reviewer', 'documents.application', 'events.actor'])->latest('id');
        if (! $request->user()->hasAccessRole('admin', 'evaluator')) {
            $query->where('user_id', $request->user()->id);
        }

        if ($request->user()->hasAccessRole('evaluator')) {
            $query->whereIn('application_type', ['new', 'special_permit']);
        }

        $franchiseLimits = DB::table('franchise_routes')->pluck('authorized_units', 'code');
        $permitLimits = DB::table('special_permit_routes')->pluck('authorized_units', 'code');
        $applications = $query->get()->each(function (FranchiseApplication $application) use ($franchiseLimits, $permitLimits): void {
            $limits = $application->application_type === 'special_permit' ? $permitLimits : $franchiseLimits;
            $application->setAttribute('current_authorized_units', $limits[$application->special_permit_route_code ?? $application->route_code] ?? null);
        });

        return response()->json(['applications' => FranchiseApplicationResource::collection($applications)->resolve($request)]);
    }

    public function upload(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', Rule::in(array_keys(config('franchise.documents')))]]);
        $temporary = tempnam(sys_get_temp_dir(), 'etraces-upload-');
        $storedPath = null;
        try {
            $source = $request->getContent(true);
            $destination = fopen($temporary, 'wb');
            $bytes = stream_copy_to_stream($source, $destination, 5 * 1024 * 1024 + 1);
            fclose($destination);
            fclose($source);
            abort_if($bytes > 5 * 1024 * 1024, 413, 'Each document must be no larger than 5 MB.');
            abort_if($bytes === 0, 422, 'Choose a non-empty document.');
            $file = new File($temporary);
            $mime = $file->getMimeType();
            abort_unless(in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true), 422, 'Choose a PDF, JPG, or PNG document.');
            $name = basename(str_replace('\\', '/', rawurldecode($request->header('X-Document-Name', 'document'))));
            $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/', '', $name), 0, 255) ?: 'document';
            $storedPath = Storage::disk('local')->putFile('franchise-documents/'.$request->user()->id, $file);
            if (! $storedPath) {
                throw new \RuntimeException('Document storage failed. Please try again.');
            }
            $document = FranchiseDocument::create(['uuid' => (string) Str::uuid(), 'user_id' => $request->user()->id, 'key' => $data['key'], 'path' => $storedPath, 'original_name' => $name, 'mime_type' => $mime, 'size' => $bytes]);

            return response()->json(['document' => ['id' => $document->uuid, 'filename' => $document->original_name]], 201);
        } catch (\Throwable $exception) {
            if ($storedPath) {
                Storage::disk('local')->delete($storedPath);
            }
            throw $exception;
        } finally {
            @unlink($temporary);
        }
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        $query = FranchiseApplication::where('reference', $reference);
        if (! $request->user()->hasAccessRole('admin', 'evaluator')) {
            $query->where('user_id', $request->user()->id);
        }

        if ($request->user()->hasAccessRole('evaluator')) {
            $query->whereIn('application_type', ['new', 'special_permit']);
        }

        return response()->json(['application' => $this->resource($query->firstOrFail())->resolve($request)]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['submission_key' => ['required', 'uuid'], 'application_type' => ['sometimes', Rule::in(['new', 'dropping_substitution', 'renewal', 'special_permit'])]]);
        $type = $request->input('application_type', 'new');
        $isSubstitution = $type === 'dropping_substitution';
        $isSpecialPermit = $type === 'special_permit';
        $existing = FranchiseApplication::where('user_id', $request->user()->id)->where('submission_key', $request->input('submission_key'))->first();
        if ($existing) {
            return response()->json(['application' => $this->resource($existing)->resolve($request)]);
        }
        $routeTable = $isSpecialPermit ? 'special_permit_routes' : 'franchise_routes';
        $route = DB::table($routeTable)->where('code', $request->input('route_code'))->first();
        $renewalKeys = config('franchise.renewal_document_keys');
        $keys = $isSpecialPermit ? ['applicationLetter', 'operationalList', 'vehicleInspection'] : ($isSubstitution ? ['approvedFranchise'] : array_diff(array_keys(config('franchise.documents')), ['orcr', 'approvedFranchise', 'vehicleRegistration', ...($type === 'renewal' ? [] : $renewalKeys), 'applicationLetter']));
        $rules = [
            'route_code' => ['required', $isSpecialPermit ? Rule::exists($routeTable, 'code')->where('status', 'active') : ($type === 'new' ? Rule::exists($routeTable, 'code')->where('status', 'inactive') : Rule::exists($routeTable, 'code'))],
            'unit_count' => ['required', 'integer', 'min:1', 'max:'.($route?->authorized_units ?? 0)],
            'units' => ['required', 'array', 'size:'.max(1, (int) $request->input('unit_count'))],
            'units.*' => ['required', $isSubstitution ? 'array:mv,body,plate,orcr,insurance,vehicleInspection,replacement' : ($isSpecialPermit ? 'array:mv,body,plate,orcr,insurance' : 'array:mv,body,plate,orcr')],
            'units.*.mv' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'units.*.body' => [$isSubstitution ? 'required' : 'nullable', 'string', 'max:100', ...($isSubstitution ? ['distinct:ignore_case'] : [])],
            'units.*.plate' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'units.*.orcr' => ['required', 'uuid', 'distinct'],
            'documents' => ['required', 'array:'.implode(',', $keys)],
        ];
        if ($isSpecialPermit) {
            $rules['units.*.insurance'] = ['required', 'uuid', 'distinct'];
            $rules['operation'] = ['required', Rule::in(array_keys(config('special_permit.reasons')))];
            $rules['reason'] = ['required_if:operation,others', 'nullable', 'string', 'max:5000'];
        }
        if ($isSubstitution) {
            $rules['operation'] = ['prohibited'];
            $rules['franchise_number'] = ['required', 'string', 'max:100'];
            $rules['reason'] = ['sometimes', 'nullable', 'string', 'max:5000'];
            foreach (['insurance', 'vehicleInspection'] as $key) {
                $rules['units.*.'.$key] = ['required', 'uuid', 'distinct'];
            }
            $rules['units.*.replacement'] = ['required', 'array:mv,body,plate'];
            foreach (['mv', 'body', 'plate'] as $field) {
                $rules['units.*.replacement.'.$field] = ['required', 'string', 'max:100', 'distinct:ignore_case'];
            }
        }
        foreach ($keys as $key) {
            $required = $key !== 'undertaking' || ($route && (int) $request->input('unit_count') < $route->authorized_units);
            $rules['documents.'.$key] = [$required ? 'required' : 'sometimes', 'array', 'min:1', 'max:'.($key === 'financial' ? 10 : 1)];
            $rules['documents.'.$key.'.*'] = ['required', 'uuid'];
        }
        $data = $request->validate($rules);
        $application = DB::transaction(function () use ($request, $data, $route, $type, $isSubstitution, $isSpecialPermit): FranchiseApplication {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->hasAccessRole('client') && $user->status === 'approved', 403);
            $existing = FranchiseApplication::where('user_id', $user->id)->where('submission_key', $request->input('submission_key'))->first();
            if ($existing) {
                return $existing;
            }
            if ($type === 'new') {
                $route = DB::table('franchise_routes')->where('code', $data['route_code'])->lockForUpdate()->first();
                if (! $route || $route->status !== 'inactive') {
                    throw ValidationException::withMessages(['route_code' => 'This route is active and is no longer available for a new franchise application. Select an inactive route.']);
                }
            }
            $assignments = [];
            foreach ($data['documents'] as $key => $ids) {
                foreach ($ids as $id) {
                    $assignments[] = ['id' => $id, 'key' => $key, 'unit' => null];
                }
            }
            foreach ($data['units'] as $index => $unit) {
                foreach ($isSubstitution ? ['orcr', 'insurance', 'vehicleInspection'] : ($isSpecialPermit ? ['orcr', 'insurance'] : ['orcr']) as $key) {
                    $assignments[] = ['id' => $unit[$key], 'key' => $key, 'unit' => $index];
                }
            }
            $ids = array_column($assignments, 'id');
            if (count($ids) !== count(array_unique($ids))) {
                throw ValidationException::withMessages(['documents' => 'Each requirement and unit needs its own uploaded file.']);
            }
            $documents = FranchiseDocument::whereIn('uuid', $ids)->where('user_id', $user->id)->whereNull('franchise_application_id')->where(function ($query) use ($request): void {
                $query->where('draft_uuid', $request->input('submission_key'))->orWhere(fn ($staged) => $staged->whereNull('draft_uuid')->where('created_at', '>=', now()->subDays(2)));
            })->lockForUpdate()->get()->keyBy('uuid');
            foreach ($assignments as $assignment) {
                $document = $documents->get($assignment['id']);
                if (! $document || $document->key !== $assignment['key'] || ! Storage::disk('local')->exists($document->path)) {
                    throw ValidationException::withMessages(['documents' => 'A required upload is missing, expired, or does not belong to this account. Upload it again.']);
                }
            }
            $application = FranchiseApplication::create(['reference' => 'NEW-'.Str::uuid(), 'user_id' => $user->id, 'submission_key' => $request->input('submission_key'), 'route_code' => $isSpecialPermit ? null : $route->code, 'special_permit_route_code' => $isSpecialPermit ? $route->code : null, 'route_name' => $route->name, 'authorized_units' => $route->authorized_units ?? null, 'unit_count' => $data['unit_count'], 'status' => 'pending', 'application_type' => $type, 'operation' => $isSubstitution ? 'combined' : ($isSpecialPermit ? $data['operation'] : null), 'franchise_number' => $isSubstitution ? $data['franchise_number'] : null, 'reason' => $isSubstitution || ($isSpecialPermit && $data['operation'] === 'others') ? ($data['reason'] ?? null) : null]);
            if ($isSpecialPermit) {
                $application->processing_stage = 'submitted';
                $application->processing_updated_at = now();
            }
            $application->reference = $application->submissionReference();
            $application->save();
            $units = [];
            foreach (array_values($data['units']) as $index => $unit) {
                $bodyNumber = $isSpecialPermit ? null : ($isSubstitution ? strtoupper($unit['body']) : $route->code.'-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT));
                $units[] = $application->units()->create(['mv' => strtoupper($unit['mv']), 'body' => $bodyNumber, 'plate' => strtoupper($unit['plate']), 'replacement' => isset($unit['replacement']) ? array_map('strtoupper', $unit['replacement']) : null]);
            }
            foreach ($assignments as $assignment) {
                $document = $documents[$assignment['id']];
                $document->franchise_application_id = $application->id;
                $document->franchise_unit_id = $assignment['unit'] !== null ? $units[$assignment['unit']]->id : null;
                $document->audit_trail = [$document->auditEntry('submitted', $user)];
                $document->save();
            }
            $application->events()->create(['actor_id' => $user->id, 'action' => 'Application submitted', 'processing_stage' => $isSpecialPermit ? 'submitted' : null, 'note' => $isSpecialPermit ? 'Special permit application received.' : ($isSubstitution ? 'Dropping and substitution application received.' : ($type === 'renewal' ? 'Renewal of franchise application received.' : 'New tricycle-for-hire franchise application received.'))]);

            DB::table('franchise_drafts')->where('uuid', $request->input('submission_key'))->where('user_id', $user->id)->delete();

            return $application;
        });

        return response()->json(['application' => $this->resource($application)->resolve($request)], 201);
    }

    public function document(Request $request, string $uuid): StreamedResponse
    {
        $document = FranchiseDocument::where('uuid', $uuid)->whereNotNull('franchise_application_id')->firstOrFail();
        abort_unless($request->user()->hasAccessRole('admin', 'evaluator') || $document->user_id === $request->user()->id, 404);
        abort_if($request->user()->hasAccessRole('evaluator') && ! in_array($document->application->application_type, ['new', 'special_permit'], true), 403);
        abort_unless(Storage::disk('local')->exists($document->path), 404, 'The stored document file is missing. Please contact CTTMD to restore the original upload or arrange a replacement.');
        abort_unless(in_array($document->mime_type, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);

        return Storage::disk('local')->response($document->path, $document->original_name, ['Content-Type' => $document->mime_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'], 'inline');
    }

    public function documentVersion(Request $request, string $uuid, string $version): StreamedResponse
    {
        $document = FranchiseDocument::where('uuid', $uuid)->whereNotNull('franchise_application_id')->firstOrFail();
        abort_unless($request->user()->hasAccessRole('admin', 'evaluator') || $document->user_id === $request->user()->id, 404);
        abort_if($request->user()->hasAccessRole('evaluator') && ! in_array($document->application->application_type, ['new', 'special_permit'], true), 403);
        $entry = collect($document->auditTrail())->firstWhere('id', $version);
        abort_unless($entry && in_array($entry['action'], ['submitted', 'resubmitted'], true), 404);
        abort_unless(Storage::disk('local')->exists($entry['path']), 404, 'This stored document version is missing. Please contact CTTMD to restore the original file.');
        $mime = Storage::disk('local')->mimeType($entry['path']);
        abort_unless(in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);

        return Storage::disk('local')->response($entry['path'], $entry['filename'], ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'], 'inline');
    }

    public function reviewDocument(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required_without:reviewed', Rule::in(['pending', 'reviewed', 'approved', 'nc'])],
            'reviewed' => ['sometimes', 'boolean'],
            'notice' => ['required_if:status,nc', 'nullable', 'string', 'max:5000'],
        ]);
        $status = $data['status'] ?? ($data['reviewed'] ? 'reviewed' : 'pending');
        abort_if($request->user()->hasAccessRole('evaluator') && ! in_array($status, ['reviewed', 'nc'], true), 403, 'Evaluators may only mark documents Reviewed or Needs correction.');
        abort_if($status === 'nc' && trim($data['notice'] ?? '') === '', 422, 'Explain the document issue before sending an NC notice.');
        $document = FranchiseDocument::where('uuid', $uuid)->whereNotNull('franchise_application_id')->firstOrFail();
        DB::transaction(function () use ($request, $document, $data, $status): void {
            $application = FranchiseApplication::whereKey($document->franchise_application_id)->lockForUpdate()->firstOrFail();
            $this->assertEvaluationAllowed($request->user(), $application);
            abort_if($application->status === 'approved', 422, 'Reopen the application review before changing document checks.');
            ApplicationReviewWorkflow::assertCanEdit($application);
            $document->refresh();
            $document->audit_trail = $document->auditTrail();
            $document->review_status = $status;
            $document->notice = $status === 'nc' ? trim($data['notice']) : null;
            if ($status === 'nc') {
                $document->client_response = null;
                $document->responded_at = null;
            }
            $document->reviewed_by = $request->user()->id;
            $document->reviewed_at = in_array($status, ['reviewed', 'approved'], true) ? now() : null;
            $document->audit_trail = [...$document->audit_trail, $document->auditEntry($status, $request->user(), ['notice' => $document->notice])];
            $document->save();
            if ($status === 'nc') {
                $application->status = 'revision';
                $application->save();
            }
            $application->events()->create(['actor_id' => $request->user()->id, 'action' => 'Document '.$status, 'note' => config('franchise.documents.'.$document->key).($document->notice ? ': '.$document->notice : '')]);
        });

        return response()->json(['message' => 'Document review saved.']);
    }

    public function respondDocument(Request $request, string $uuid): JsonResponse
    {
        $data = $request->validate([
            'explanation' => ['nullable', 'string', 'max:5000', 'required_without:upload'],
            'upload' => ['nullable', 'uuid', 'required_without:explanation'],
        ]);
        abort_if(empty($data['upload']) && trim($data['explanation'] ?? '') === '', 422, 'Upload a replacement or provide an explanation.');
        $document = FranchiseDocument::where('uuid', $uuid)->where('user_id', $request->user()->id)->whereNotNull('franchise_application_id')->firstOrFail();
        DB::transaction(function () use ($request, $document, $data): void {
            $application = FranchiseApplication::whereKey($document->franchise_application_id)->lockForUpdate()->firstOrFail();
            $document->refresh();
            abort_unless($document->review_status === 'nc' && ! in_array($application->status, ['approved', 'rejected'], true), 422, 'This document is not awaiting a compliance response.');
            $history = $document->response_history ?? [];
            $document->audit_trail = $document->auditTrail();
            $history[] = ['notice' => $document->notice, 'explanation' => trim($data['explanation'] ?? ''), 'at' => now()->toIso8601String(), 'previous_path' => $document->path, 'previous_name' => $document->original_name];
            if (! empty($data['upload'])) {
                $upload = FranchiseDocument::where('uuid', $data['upload'])->where('user_id', $request->user()->id)->whereNull('franchise_application_id')->whereNull('draft_uuid')->where('key', $document->key)->where('created_at', '>=', now()->subDays(2))->lockForUpdate()->first();
                abort_unless($upload && Storage::disk('local')->exists($upload->path), 422, 'Upload a new replacement for this document type.');
                foreach (['path', 'original_name', 'mime_type', 'size'] as $field) {
                    $document->{$field} = $upload->{$field};
                }
                $upload->delete();
            }
            $document->response_history = $history;
            $document->client_response = trim($data['explanation'] ?? '') ?: null;
            $document->responded_at = now();
            $document->review_status = 'resubmitted';
            $document->reviewed_at = null;
            $document->reviewed_by = null;
            $document->audit_trail = [...$document->audit_trail, $document->auditEntry('resubmitted', $request->user(), ['notice' => $document->notice, 'explanation' => $document->client_response, 'replacement' => ! empty($data['upload'])])];
            $document->save();
            if ($application->status === 'revision' && ($application->review_workflow['correction']['status'] ?? null) !== 'with_cooperative' && ! $application->documents()->where('review_status', 'nc')->exists()) {
                $application->status = 'in_review';
                $application->save();
            }
            $round = count(array_filter($document->audit_trail, fn (array $entry): bool => $entry['action'] === 'resubmitted'));
            $application->events()->create(['actor_id' => $request->user()->id, 'action' => 'Document resubmitted (#'.$round.')', 'note' => config('franchise.documents.'.$document->key).' — '.$document->original_name.': '.($document->client_response ?? 'Replacement uploaded.')]);
        });

        return response()->json(['message' => 'Response submitted for administrator review.']);
    }

    public function updateProcessingStage(Request $request, FranchiseApplication $application): JsonResponse
    {
        abort_unless(in_array($application->application_type, ['new', 'special_permit'], true), 422, 'Processing stages apply to new franchise and Special Permit applications.');
        $labels = $application->application_type === 'special_permit' ? config('special_permit.processing_stages') : config('franchise.processing_stages');
        $stages = array_keys($labels);
        $data = $request->validate(['processing_stage' => ['required', Rule::in($stages)]]);
        DB::transaction(function () use ($request, $application, $data, $stages, $labels): void {
            $record = FranchiseApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $this->assertEvaluationAllowed($request->user(), $record);
            ApplicationReviewWorkflow::assertCanProgress($record, $data['processing_stage']);
            abort_if($request->user()->hasAccessRole('evaluator') && ! in_array($data['processing_stage'], ['evaluating', 'endorsed'], true), 403, 'Evaluators may advance an application only through endorsement.');
            abort_if(in_array($record->status, ['revision', 'rejected'], true), 422, 'Resume the application review before advancing its processing stage.');
            $current = array_search($record->processing_stage, $stages, true);
            $next = array_search($data['processing_stage'], $stages, true);
            if ($next === $current && ($record->processing_stage !== 'evaluating' || $record->evaluator_id)) {
                return;
            }
            abort_unless($next === $current + 1 || ($next === $current && $record->processing_stage === 'evaluating' && ! $record->evaluator_id), 422, 'Advance one processing step at a time.');
            if ($next >= 2) {
                $this->assertDocumentsReady($record);
            }
            if ($record->application_type === 'special_permit' && in_array($data['processing_stage'], ['verified', 'completed'], true)) {
                $type = $data['processing_stage'] === 'verified' ? 'receipt' : 'permit';
                $file = DB::table('special_permit_completion_files')->where('franchise_application_id', $record->id)->where('type', $type)->latest('id')->first();
                abort_unless($file && Storage::disk('local')->exists($file->path), 422, $type === 'receipt' ? 'The applicant must upload the Fare Matrix payment receipt before verification.' : 'Upload the issued Special Permit PDF before marking the application completed.');
            }
            if ($data['processing_stage'] === 'endorsed' && ($record->review_workflow['correction']['status'] ?? null) === 'with_evaluator') {
                $workflow = $record->review_workflow;
                $workflow['correction']['status'] = 'evaluated';
                $workflow['version']++;
                $record->review_workflow = $workflow;
            }
            $record->processing_stage = $data['processing_stage'];
            $record->processing_updated_at = now();
            if ($record->processing_stage === 'evaluating') {
                $record->evaluator_id = $request->user()->id;
            }
            $finished = $record->processing_stage === ($record->application_type === 'special_permit' ? 'completed' : 'complied');
            $record->completed_at = $finished ? ($record->status === 'approved' ? $record->completed_at : now()) : null;
            $record->status = $finished ? 'approved' : 'in_review';
            $record->reviewed_by = $request->user()->id;
            $record->reviewed_at = now();
            $record->save();
            $record->events()->create([
                'actor_id' => $request->user()->id, 'processing_stage' => $record->processing_stage,
                'action' => $labels[$record->processing_stage],
                'note' => $finished ? ($record->application_type === 'special_permit' ? config('special_permit.completion_message') : 'You may now submit the original documents to the CTTMD office in Sports Complex building.') : null,
            ]);
        });

        return response()->json(['application' => $this->resource($application->fresh())->resolve($request)]);
    }

    private function assertEvaluationAllowed(User $user, FranchiseApplication $application): void
    {
        if ($user->hasAccessRole('admin')) {
            return;
        }
        $correctionEvaluation = ($application->review_workflow['correction']['status'] ?? null) === 'with_evaluator';
        abort_unless($user->hasAccessRole('evaluator') && (in_array($application->application_type, ['new', 'special_permit'], true) || $correctionEvaluation), 403);
        abort_unless((in_array($application->processing_stage, ['submitted', 'evaluating'], true) || $correctionEvaluation)
            && ! in_array($application->status, ['approved', 'rejected'], true), 403, 'Evaluation is read-only after endorsement.');
    }

    private function assertDocumentsReady(FranchiseApplication $application): void
    {
        abort_unless(User::whereKey($application->user_id)->where('status', 'approved')->exists(), 422, 'The cooperative account must be approved first.');
        abort_if(! $application->documents()->exists() || $application->documents()->whereNull('reviewed_at')->exists(), 422, 'Review every application document before endorsement or approval.');
        foreach ($application->documents as $document) {
            abort_unless(Storage::disk('local')->exists($document->path), 422, 'An application document is missing.');
        }
    }

    public function addUnit(Request $request, FranchiseApplication $application): JsonResponse
    {
        abort_unless($request->user()->hasAccessRole('admin'), 403, 'Evaluators can add existing operational units on active routes only.');
        foreach (['mv', 'plate'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => Str::upper(trim($request->input($field)))]);
            }
        }
        $rules = ['orcr' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120']];
        foreach (['mv', 'plate'] as $field) {
            $rules[$field] = ['required', 'string', 'max:100', Rule::unique('franchise_units', $field)->where('franchise_application_id', $application->id)];
        }
        $data = $request->validate($rules);
        $path = null;
        try {
            DB::transaction(function () use ($request, $application, $data, &$path): void {
                $record = FranchiseApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
                ApplicationReviewWorkflow::assertCanEdit($record);
                abort_unless(in_array($record->application_type, ['new', 'renewal'], true), 422, 'Units can be added to new or renewal franchise applications only.');
                abort_if(in_array($record->status, ['approved', 'rejected'], true), 422, 'Reopen the application review before adding a unit.');
                $limit = DB::table('franchise_routes')->where('code', $record->route_code)->value('authorized_units');
                abort_if($limit === null || $record->units()->count() >= min((int) $limit, (int) $record->authorized_units), 422, 'This franchise has reached its authorized unit limit.');
                $unit = $record->units()->create([...collect($data)->only(['mv', 'plate'])->all(), 'body' => $record->route_code.'-'.str_pad((string) ($record->units()->count() + 1), 3, '0', STR_PAD_LEFT)]);
                $file = $request->file('orcr');
                $path = $file->store('franchise-documents/'.$record->user_id, 'local');
                if (! $path) {
                    throw new \RuntimeException('Unable to store the unit OR/CR.');
                }
                $record->documents()->create([
                    'uuid' => (string) Str::uuid(), 'user_id' => $record->user_id, 'franchise_unit_id' => $unit->id,
                    'key' => 'orcr', 'path' => $path, 'original_name' => $file->getClientOriginalName(),
                    'mime_type' => $file->getMimeType(), 'size' => $file->getSize(),
                ]);
                $record->unit_count = $record->units()->count();
                $record->save();
                $record->events()->create(['actor_id' => $request->user()->id, 'action' => 'Franchise unit added', 'note' => 'Body '.$unit->body.' / plate '.$unit->plate.'. OR/CR requires document review.']);
            });
        } catch (\Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        return response()->json(['application' => $this->resource($application->fresh())->resolve($request)], 201);
    }

    public function update(Request $request, FranchiseApplication $application): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['pending', 'in_review', 'revision', 'approved', 'rejected'])], 'review_notes' => ['required_if:status,revision,rejected', 'nullable', 'string', 'max:5000']]);
        DB::transaction(function () use ($request, $application, $data): void {
            $application = FranchiseApplication::whereKey($application->id)->lockForUpdate()->firstOrFail();
            $this->assertEvaluationAllowed($request->user(), $application);
            abort_if($request->user()->hasAccessRole('evaluator') && ! in_array($data['status'], ['in_review', 'revision'], true), 403, 'Evaluators can evaluate and request corrections, but cannot approve or reject applications.');
            if ($data['status'] === 'approved') {
                $this->assertDocumentsReady($application);
            }
            abort_if(in_array($data['status'], ['approved', 'rejected'], true), 403, 'Record a Department Head final decision in Application review.');
            ApplicationReviewWorkflow::assertCanEdit($application);
            if (in_array($application->application_type, ['new', 'special_permit'], true) && $data['status'] === 'in_review' && in_array($application->processing_stage, ['submitted', 'complied', 'completed'], true)) {
                $application->processing_stage = 'evaluating';
                $application->evaluator_id = $request->user()->id;
                $application->processing_updated_at = now();
                $application->events()->create(['actor_id' => $request->user()->id, 'processing_stage' => 'evaluating', 'action' => 'Under evaluation']);
            }
            $application->completed_at = null;
            $application->status = $data['status'];
            $application->review_notes = $data['review_notes'] ?? null;
            $application->reviewed_by = $request->user()->id;
            $application->reviewed_at = now();
            $application->save();
            $application->events()->create(['actor_id' => $request->user()->id, 'action' => 'Status changed to '.$data['status'], 'note' => $data['review_notes'] ?? null]);
        });

        return response()->json(['application' => $this->resource($application->fresh())->resolve($request)]);
    }
}
