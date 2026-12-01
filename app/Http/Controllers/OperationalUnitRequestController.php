<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class OperationalUnitRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'route_code' => ['nullable', 'string', 'max:8'],
            'status' => ['nullable', Rule::in(['pending', 'approved', 'rejected'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $requests = DB::table('operational_unit_change_requests as changes')
            ->join('users as requester', 'requester.id', '=', 'changes.requested_by')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'changes.reviewed_by')
            ->select(['changes.*', 'requester.name as requester', 'reviewer.name as reviewer'])
            ->when(! $request->user()->hasAccessRole('admin'), fn ($query) => $query->where('changes.requested_by', $request->user()->id))
            ->when($data['route_code'] ?? null, fn ($query, string $code) => $query->where('changes.route_code', $code))
            ->when($data['status'] ?? null, fn ($query, string $status) => $query->where('changes.status', $status))
            ->orderByDesc('changes.id')->paginate(20);
        $requests->through(fn (object $change): array => [...(array) $change,
            'before' => json_decode($change->before, true), 'after' => $change->after ? json_decode($change->after, true) : null,
        ]);

        return response()->json(['requests' => $requests]);
    }

    public function store(Request $request, string $code, int $unit): JsonResponse
    {
        abort_unless($request->user()->hasAccessRole('evaluator'), 403);
        $data = $request->validate([
            'action' => ['required', Rule::in(['edit', 'remove'])],
            'reason' => ['required', 'string', 'max:2000'],
            'plate' => ['required_if:action,edit', 'nullable', 'string', 'max:100'],
            'body' => ['required_if:action,edit', 'nullable', 'string', 'max:100'],
            'mv' => ['required_if:action,edit', 'nullable', 'string', 'max:100'],
        ]);
        $id = DB::transaction(function () use ($request, $code, $unit, $data): int {
            $current = DB::table('existing_route_units')->where('route_code', $code)->where('id', $unit)->lockForUpdate()->first(['plate', 'body', 'mv']);
            abort_unless($current, 404);
            abort_if(DB::table('operational_unit_change_requests')->where('unit_id', $unit)->where('status', 'pending')->exists(), 409, 'This unit already has a pending change request.');
            $after = $data['action'] === 'edit' ? array_map(fn (string $value): string => strtoupper(trim($value)), array_intersect_key($data, array_flip(['plate', 'body', 'mv']))) : null;
            if ($after) {
                $this->validateUnit($after, $code, $unit);
                abort_if((array) $current == $after, 422, 'Change at least one unit detail before requesting an edit.');
            }

            return DB::table('operational_unit_change_requests')->insertGetId([
                'route_code' => $code, 'unit_id' => $unit, 'requested_by' => $request->user()->id,
                'action' => $data['action'], 'before' => json_encode($current), 'after' => $after ? json_encode($after) : null,
                'reason' => $data['reason'], 'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['id' => $id, 'message' => 'Change requested. The operational unit remains unchanged until an administrator approves it.'], 201);
    }

    public function update(Request $request, int $change): JsonResponse
    {
        abort_unless($request->user()->hasAccessRole('admin'), 403);
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'review_notes' => ['required_if:status,rejected', 'nullable', 'string', 'max:2000'],
        ]);
        DB::transaction(function () use ($request, $change, $data): void {
            $record = DB::table('operational_unit_change_requests')->where('id', $change)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless($record->status === 'pending', 409, 'This request has already been reviewed.');
            if ($data['status'] === 'approved') {
                $query = DB::table('existing_route_units')->where('route_code', $record->route_code)->where('id', $record->unit_id);
                $current = (clone $query)->lockForUpdate()->first(['plate', 'body', 'mv']);
                $before = json_decode($record->before, true);
                abort_unless($current && (array) $current == $before, 409, 'The unit changed after this request. Reject this request and ask the evaluator to submit a new one.');
                $after = $record->after ? json_decode($record->after, true) : null;
                if ($record->action === 'edit') {
                    $this->validateUnit($after, $record->route_code, $record->unit_id);
                    $query->update([...$after, 'updated_by' => $request->user()->id, 'updated_at' => now()]);
                } else {
                    $query->delete();
                }
                DB::table('existing_route_unit_events')->insert([
                    'route_code' => $record->route_code, 'unit_id' => $record->unit_id, 'actor_id' => $request->user()->id,
                    'action' => $record->action === 'edit' ? 'updated' : 'removed', 'before' => $record->before,
                    'after' => $record->after, 'created_at' => now(),
                ]);
            }
            DB::table('operational_unit_change_requests')->where('id', $change)->update([
                'status' => $data['status'], 'reviewed_by' => $request->user()->id, 'review_notes' => $data['review_notes'] ?? null,
                'reviewed_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['message' => $data['status'] === 'approved' ? 'Request approved and operational unit updated.' : 'Request rejected. The operational unit was not changed.']);
    }

    /** @param array<string, string> $data */
    private function validateUnit(array $data, string $code, int $unit): void
    {
        Validator::make($data, [
            'plate' => ['required', Rule::unique('existing_route_units', 'plate')->ignore($unit)],
            'mv' => ['required', Rule::unique('existing_route_units', 'mv')->ignore($unit)],
            'body' => ['required', Rule::unique('existing_route_units', 'body')->where('route_code', $code)->ignore($unit)],
        ])->validate();
    }
}
