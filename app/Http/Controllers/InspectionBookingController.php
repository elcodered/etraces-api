<?php

namespace App\Http\Controllers;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InspectionBookingController extends Controller
{
    public function options(): JsonResponse
    {
        return response()->json([
            'purposes' => config('inspection.purposes'),
            'unit_types' => config('inspection.unit_types'),
            'pedicab_routes' => config('inspection.pedicab_routes'),
            'today' => now('Asia/Manila')->toDateString(),
            'weekdays' => config('inspection.weekdays'),
            'closed_dates' => config('inspection.closed_dates'),
            'times' => config('inspection.times'),
            'slot_capacity' => config('inspection.slot_capacity'),
            'half_load_weekdays' => config('inspection.half_load_weekdays'),
            'office' => config('inspection.office'),
        ]);
    }

    private function timesForDate(string $date): array
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Asia/Manila');
        $halfLoad = in_array($day->dayOfWeek, config('inspection.half_load_weekdays'), true);

        return array_values(array_filter(config('inspection.times'), fn (string $time): bool => ! $halfLoad || str_ends_with($time, ':00')));
    }

    private function validateSlot(string $date, string $time): void
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Asia/Manila');
        abort_unless(in_array($day->dayOfWeek, config('inspection.weekdays'), true) && ! in_array($date, config('inspection.closed_dates'), true), 422, 'Choose an inspection day from the appointment calendar.');
        abort_unless(in_array($time, $this->timesForDate($date), true) && CarbonImmutable::parse($date.' '.$time, 'Asia/Manila')->isFuture(), 422, 'Choose a future appointment time.');
    }

    public function availability(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Manila')->toDateString()]]);
        $date = $data['date'];
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, 'Asia/Manila');
        $open = in_array($day->dayOfWeek, config('inspection.weekdays'), true) && ! in_array($date, config('inspection.closed_dates'), true);
        $counts = DB::table('inspection_bookings')->where('requested_date', $date)->where(fn (Builder $query) => $query->whereIn('status', ['requested', 'confirmed'])->orWhere(fn (Builder $query) => $query->where('status', 'inspected')->whereNull('inspection_result')))->selectRaw('appointment_time, COUNT(*) as total')->groupBy('appointment_time')->pluck('total', 'appointment_time');

        return response()->json(['date' => $date, 'half_load' => in_array($day->dayOfWeek, config('inspection.half_load_weekdays'), true), 'slots' => collect(config('inspection.times'))->map(fn (string $time): array => ['time' => $time, 'available' => $open && in_array($time, $this->timesForDate($date), true) && CarbonImmutable::parse($date.' '.$time, 'Asia/Manila')->isFuture() && ($counts[$time] ?? 0) < config('inspection.slot_capacity')])->all()]);
    }

    private function reserveSlot(string $date, string $time, ?int $except = null): void
    {
        $this->validateSlot($date, $time);
        DB::table('inspection_appointment_slots')->insertOrIgnore(['date' => $date, 'time' => $time]);
        DB::table('inspection_appointment_slots')->where('date', $date)->where('time', $time)->lockForUpdate()->first();
        $count = DB::table('inspection_bookings')->where('requested_date', $date)->where('appointment_time', $time)->where(fn (Builder $query) => $query->whereIn('status', ['requested', 'confirmed'])->orWhere(fn (Builder $query) => $query->where('status', 'inspected')->whereNull('inspection_result')))->when($except, fn ($query) => $query->where('id', '!=', $except))->count();
        abort_if($count >= config('inspection.slot_capacity'), 409, 'This appointment slot was just reserved. Please choose another time.');
    }

    private function resource(object $booking): array
    {
        $documents = json_decode($booking->documents, true, flags: JSON_THROW_ON_ERROR);
        $certificate = $booking->roadworthiness_certificate ? json_decode($booking->roadworthiness_certificate, true, flags: JSON_THROW_ON_ERROR) : null;
        $history = $booking->reinspection_history ? json_decode($booking->reinspection_history, true, flags: JSON_THROW_ON_ERROR) : [];
        unset($booking->documents, $booking->submission_key, $booking->roadworthiness_certificate, $booking->reinspection_history);
        $extra = [
            'reinspection_history' => $history,
            'certificate' => $certificate ? ['name' => $certificate['name'], 'label' => 'Certificate of Roadworthiness', 'url' => '/api/inspection/bookings/'.$booking->reference.'/documents/certificate'] : null,
            'outcome_message' => $booking->inspection_result === 'pass' ? 'Inspected — Passed. You may now claim your Certificate of Roadworthiness (COR) at the CTTMD office.' : ($booking->inspection_result === 'fail' ? 'For reinspection. Please choose another schedule date and time. Your existing booking and unique code will be retained and returned for approval.' : ($history && $booking->status === 'requested' ? 'Your reinspection schedule has been submitted under the same unique code. Please wait for booking approval.' : null)),
        ];

        return [...(array) $booking, ...$extra, 'purpose_label' => config('inspection.purposes.'.$booking->purpose.'.label'), 'unit_type_label' => $booking->unit_type ? config('inspection.unit_types.'.$booking->unit_type, $booking->unit_type === 'modern' ? 'Modern' : 'Not recorded') : 'Not recorded', 'documents' => collect($documents)->map(fn (array $document, string $key): array => ['key' => $key, 'name' => $document['name'], 'label' => config('inspection.purposes.'.$booking->purpose.'.documents.'.$key), 'url' => '/api/inspection/bookings/'.$booking->reference.'/documents/'.$key])->values()->all()];
    }

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('inspection_bookings')->latest('id');
        if (! $request->user()->hasAccessRole('admin', 'inspector')) {
            $query->where('user_id', $request->user()->id);
        }

        return response()->json(['bookings' => $query->get()->map(fn (object $booking): array => $this->resource($booking))]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['purpose' => ['required', Rule::in(array_keys(config('inspection.purposes')))]]);
        $purpose = $request->string('purpose')->toString();
        $pedicab = $purpose === 'pedicab';
        if ($pedicab) {
            $request->merge(['unit_type' => 'pedicab']);
        }
        $operator = trim($request->user()->cooperative_name ?? '');
        abort_if($operator === '', 422, 'Your account must have a cooperative name before booking an inspection.');
        $rules = [
            'unit_type' => ['required', Rule::in(array_keys(config('inspection.unit_types')))],
            'submission_key' => ['required', 'uuid'], 'purpose' => ['required', 'string'],
            'route_code' => ['required', 'string', 'max:160'],
            'requesting_party' => ['required', 'string', 'max:160'],
            'body_number' => ['required', 'string', 'max:50'], 'address' => ['required', 'string', 'max:500'],
            'driver_name' => ['required', 'string', 'max:160'], 'contact_number' => ['required', 'string', 'max:40'],
            'plate_number' => [$pedicab ? 'nullable' : 'required', 'string', 'max:50'],
            'engine_number' => [$pedicab ? 'nullable' : 'required', 'string', 'max:100'],
            'chassis_number' => [$pedicab ? 'nullable' : 'required', 'string', 'max:100'],
            'requested_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Manila')->toDateString()],
            'appointment_time' => ['required', 'date_format:H:i'],
            'consent' => ['required', 'accepted'],
        ];
        foreach (config('inspection.purposes.'.$purpose.'.documents') as $key => $label) {
            $rules['documents.'.$key] = ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'];
        }
        $data = $request->validate($rules);
        $paths = [];
        try {
            $id = DB::transaction(function () use ($request, $purpose, $pedicab, $operator, $data, &$paths): int {
                User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                $existing = DB::table('inspection_bookings')->where('user_id', $request->user()->id)->where('submission_key', $data['submission_key'])->first();
                if ($existing) {
                    return $existing->id;
                }
                $this->reserveSlot($data['requested_date'], $data['appointment_time']);
                $routeName = trim($data['route_code']);
                if ($pedicab) {
                    $routes = collect(config('inspection.pedicab_routes'));
                    if ($routes->isNotEmpty()) {
                        $route = $routes->firstWhere('code', $data['route_code']);
                        abort_unless($route, 422, 'Select a valid pedicab route.');
                        $routeName = $route['name'];
                    }
                } else {
                    $query = DB::table($purpose === 'special_permit' ? 'special_permit_routes' : 'franchise_routes')->where('code', $data['route_code']);
                    if (in_array($purpose, ['mtop_new', 'mtop_renewal'], true)) {
                        $query->where('status', 'active');
                    }
                    if ($purpose === 'franchise') {
                        $query->where('status', 'inactive');
                    }
                    $route = $query->first();
                    abort_unless($route, 422, 'Select a valid route for this inspection purpose. Franchise inspections require an inactive route; MTOP requires an active route.');
                    $routeName = $route->name;
                }
                $documents = [];
                foreach (config('inspection.purposes.'.$purpose.'.documents') as $key => $label) {
                    $file = $request->file('documents.'.$key);
                    $path = $file->store('inspection-documents/'.$request->user()->id, 'local');
                    abort_unless($path, 500, 'The document could not be stored. Please try again.');
                    $paths[] = $path;
                    $documents[$key] = ['path' => $path, 'name' => basename($file->getClientOriginalName())];
                }

                return DB::table('inspection_bookings')->insertGetId([
                    ...collect($data)->only(['submission_key', 'purpose', 'unit_type', 'route_code', 'requesting_party', 'body_number', 'address', 'driver_name', 'contact_number', 'plate_number', 'engine_number', 'chassis_number', 'requested_date', 'appointment_time'])->all(),
                    'confirmation_code' => Str::random(8), 'operator' => $operator, 'registered_owner' => $operator, 'contact_email' => $request->user()->email,
                    'reference' => (string) Str::uuid(), 'user_id' => $request->user()->id, 'route_name' => $routeName,
                    'documents' => json_encode($documents, JSON_THROW_ON_ERROR), 'consented_at' => now(), 'consent_version' => config('inspection.consent_version'),
                    'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now(),
                ]);
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($paths);
            throw $exception;
        }

        return response()->json(['booking' => $this->resource(DB::table('inspection_bookings')->find($id))], 201);
    }

    public function document(Request $request, string $reference, string $key): StreamedResponse
    {
        $booking = DB::table('inspection_bookings')->where('reference', $reference)->first();
        abort_unless($booking && ($request->user()->hasAccessRole('admin', 'inspector') || $booking->user_id === $request->user()->id), 404);
        $document = $key === 'certificate' ? ($booking->roadworthiness_certificate ? json_decode($booking->roadworthiness_certificate, true, flags: JSON_THROW_ON_ERROR) : null) : (json_decode($booking->documents, true, flags: JSON_THROW_ON_ERROR)[$key] ?? null);
        abort_unless($document && Storage::disk('local')->exists($document['path']), 404);

        $mime = Storage::disk('local')->mimeType($document['path']);
        abort_unless(in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true), 415, 'This document type cannot be previewed.');

        return Storage::disk('local')->response($document['path'], $document['name'], [
            'Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ], 'inline');
    }

    public function reinspection(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'requested_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Manila')->toDateString()],
            'appointment_time' => ['required', 'date_format:H:i'],
            'consent' => ['required', 'accepted'],
        ]);
        $id = DB::transaction(function () use ($request, $reference, $data): int {
            $booking = DB::table('inspection_bookings')->where('reference', $reference)->where('user_id', $request->user()->id)->lockForUpdate()->first();
            abort_unless($booking, 404);
            $history = $booking->reinspection_history ? json_decode($booking->reinspection_history, true, flags: JSON_THROW_ON_ERROR) : [];
            $last = $history ? $history[array_key_last($history)] : null;
            if ($booking->status === 'requested' && $last && $last['rescheduled_date'] === $data['requested_date'] && $last['rescheduled_time'] === $data['appointment_time']) {
                return $booking->id;
            }
            abort_unless($booking->status === 'inspected' && $booking->inspection_result === 'fail', 422, 'Only an inspection marked for reinspection can be rescheduled.');
            $this->reserveSlot($data['requested_date'], $data['appointment_time'], $booking->id);
            $history[] = [
                'requested_date' => $booking->requested_date, 'appointment_time' => $booking->appointment_time,
                'inspection_result' => $booking->inspection_result, 'review_notes' => $booking->review_notes,
                'reviewed_by' => $booking->reviewed_by, 'completed_at' => $booking->completed_at,
                'rescheduled_date' => $data['requested_date'], 'rescheduled_time' => $data['appointment_time'],
                'rescheduled_at' => now()->toIso8601String(),
            ];
            DB::table('inspection_bookings')->where('id', $booking->id)->update([
                'requested_date' => $data['requested_date'], 'appointment_time' => $data['appointment_time'],
                'status' => 'requested', 'inspection_result' => null, 'completed_at' => null,
                'review_notes' => null, 'reviewed_by' => null,
                'reinspection_history' => json_encode($history, JSON_THROW_ON_ERROR),
                'consented_at' => now(), 'consent_version' => config('inspection.consent_version'), 'updated_at' => now(),
            ]);

            return $booking->id;
        });

        return response()->json(['booking' => $this->resource(DB::table('inspection_bookings')->find($id))]);
    }

    public function update(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['requested', 'confirmed', 'completed', 'cancelled', 'forfeited', 'inspected'])],
            'appointment_time' => ['required_if:status,confirmed,requested', 'nullable', 'date_format:H:i'],
            'review_notes' => ['nullable', 'string', 'max:3000'],
            'inspection_result' => ['nullable', Rule::in(['pass', 'fail'])],
            'certificate' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $data['inspection_result'] = $data['status'] === 'inspected' ? ($data['inspection_result'] ?? null) : null;
        unset($data['certificate']);
        $storedPath = null;
        try {
            DB::transaction(function () use ($reference, $data, $request, &$storedPath): void {
                $booking = DB::table('inspection_bookings')->where('reference', $reference)->lockForUpdate()->first();
                abort_unless($booking, 404);
                abort_if($booking->inspection_result === 'pass' && ($data['status'] !== 'inspected' || $data['inspection_result'] !== 'pass' || ($request->hasFile('certificate') && $booking->roadworthiness_certificate)), 422, 'This inspection has passed and is complete.');
                abort_if($booking->inspection_result === 'fail' && ($data['status'] !== 'inspected' || $data['inspection_result'] !== 'fail'), 422, 'Reschedule this booking for reinspection.');
                abort_if($data['status'] === 'inspected' && ! in_array($booking->status, ['requested', 'confirmed', 'inspected', 'completed'], true), 422, 'Approve the inspection booking before recording inspection remarks.');
                abort_if($data['inspection_result'] !== null && $booking->status !== 'inspected', 422, 'Mark the booking Approved for Inspection before recording its outcome.');
                abort_if($data['status'] === 'completed' && $booking->status !== 'confirmed', 422, 'Confirm an appointment before marking it completed.');
                if (in_array($data['status'], ['requested', 'confirmed'], true) || ($data['status'] === 'inspected' && $data['inspection_result'] === null && ($booking->status !== 'inspected' || (isset($data['appointment_time']) && $data['appointment_time'] !== $booking->appointment_time)))) {
                    $this->reserveSlot($booking->requested_date, $data['appointment_time'] ?? $booking->appointment_time, $booking->id);
                }
                abort_if($data['inspection_result'] === 'pass' && ! $request->hasFile('certificate') && ! $booking->roadworthiness_certificate, 422, 'Upload the Certificate of Roadworthiness before marking the inspection as passed.');
                abort_if($request->hasFile('certificate') && $data['inspection_result'] !== 'pass', 422, 'A Certificate of Roadworthiness can only be uploaded for a passed inspection.');
                $updates = $data;
                if ($data['status'] === 'inspected' && $data['inspection_result'] === null) {
                    $updates['appointment_time'] = $data['appointment_time'] ?? $booking->appointment_time;
                }
                if ($request->hasFile('certificate')) {
                    $file = $request->file('certificate');
                    $storedPath = $file->store('inspection-certificates/'.$booking->user_id, 'local');
                    abort_unless($storedPath, 500, 'The certificate could not be stored. Please try again.');
                    $updates['roadworthiness_certificate'] = json_encode(['path' => $storedPath, 'name' => basename($file->getClientOriginalName())], JSON_THROW_ON_ERROR);
                }
                $sameOutcome = $booking->status === $data['status'] && $booking->inspection_result === $data['inspection_result'];
                $completedAt = ($data['status'] === 'inspected' && $data['inspection_result'] !== null) || $data['status'] === 'completed' ? ($sameOutcome ? $booking->completed_at : now()) : null;
                DB::table('inspection_bookings')->where('id', $booking->id)->update([...$updates, 'completed_at' => $completedAt, 'reviewed_by' => $request->user()->id, 'updated_at' => now()]);
            });
        } catch (\Throwable $exception) {
            if ($storedPath) {
                Storage::disk('local')->delete($storedPath);
            }
            throw $exception;
        }

        return response()->json(['booking' => $this->resource(DB::table('inspection_bookings')->where('reference', $reference)->first())]);
    }
}
