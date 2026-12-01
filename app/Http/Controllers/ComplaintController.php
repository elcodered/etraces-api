<?php

namespace App\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ComplaintController extends Controller
{
    private function resource(object $complaint, string $portal = 'admin'): array
    {
        $photos = json_decode($complaint->photos, true, flags: JSON_THROW_ON_ERROR);
        $identityDocument = $complaint->identity_document_path ? [
            'name' => $complaint->identity_document_name,
            'url' => '/api/'.$portal.'/complaints/'.$complaint->reference.'/identity-document',
        ] : null;
        $identityReviews = DB::table('complaint_identity_reviews')->where('complaint_id', $complaint->id)->orderByDesc('id')->get(['status', 'notes', 'reviewed_by', 'created_at']);
        unset($complaint->photos, $complaint->submission_key, $complaint->identity_document_path, $complaint->identity_document_name);

        return [...(array) $complaint, 'resolution_documents' => $this->resolutionDocuments($complaint), 'identity_document' => $identityDocument, 'identity_verification_status' => $identityDocument ? ($identityReviews->first()?->status ?? 'pending') : 'not_provided', 'identity_reviews' => $identityReviews, 'actions' => $this->trackingResource($complaint)['actions'], 'photos' => collect($photos)->map(fn (array $photo, int $index): array => ['name' => $photo['name'], 'url' => '/api/'.$portal.'/complaints/'.$complaint->reference.'/photos/'.$index])->all()];
    }

    private function trackingResource(object $complaint): array
    {
        return [
            'reference' => $complaint->reference, 'status' => $complaint->status,
            'created_at' => $complaint->created_at, 'updated_at' => $complaint->updated_at,
            'resolution_documents' => $complaint->status === 'done' ? $this->resolutionDocuments($complaint) : [],
            'details' => collect((array) $complaint)->only(['respondent_details', 'incident_date', 'incident_time', 'incident_location', 'narrative', 'relief_prayed'])->all(),
            'actions' => DB::table('complaint_actions')->where('complaint_id', $complaint->id)->orderBy('id')
                ->get(['status', 'notes', 'created_at'])->all(),
        ];
    }

    public function track(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:50']]);
        $complaint = DB::table('complaints')->where('reference', strtoupper(trim($data['reference'])))->first();
        abort_unless($complaint, 404, 'No complaint was found for this reference. Check the complete reference number and try again.');

        return response()->json(['complaint' => $this->trackingResource($complaint)])->header('Cache-Control', 'private, no-store');
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['complaints' => DB::table('complaints')->latest('id')->get()->map(fn (object $complaint): array => $this->resource($complaint, $request->user()->hasAccessRole('pacd') ? 'pacd' : 'admin'))]);
    }

    public function store(Request $request): JsonResponse
    {
        $today = now('Asia/Manila')->toDateString();
        $data = $request->validate([
            'submission_key' => ['required', 'uuid'],
            'consent' => ['required', 'accepted'],
            'identity_document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'address' => ['required', 'string', 'max:1000'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'sex' => ['required', Rule::in(['Female', 'Male', 'Intersex', 'Prefer not to say'])],
            'contact_number' => ['required', 'string', 'max:40'],
            'email' => ['required', 'email', 'max:255'],
            'respondent_details' => ['required', 'string', 'max:1000'],
            'incident_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_of_birth', 'before_or_equal:'.$today],
            'incident_time' => ['required', 'string', 'max:100'],
            'incident_location' => ['required', 'string', 'max:1000'],
            'narrative' => ['required', 'string', 'max:20000'],
            'relief_prayed' => ['required', 'string', 'max:10000'],
            'evidence_link' => ['nullable', 'url:https', 'max:2048', function (string $attribute, mixed $value, \Closure $fail): void {
                if (strtolower(parse_url($value, PHP_URL_HOST) ?? '') !== 'drive.google.com') {
                    $fail('Enter an HTTPS Google Drive link (drive.google.com).');
                }
            }],
            'photos' => ['nullable', 'array', 'max:5', function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                $total = collect($value)->sum(fn (mixed $file): int => $file instanceof UploadedFile ? (int) $file->getSize() : 0);
                $identity = $request->file('identity_document');
                $total += $identity instanceof UploadedFile ? (int) $identity->getSize() : 0;
                if ($total > 10 * 1024 * 1024) {
                    $fail('Keep the ID and supporting photos within 10 MB combined.');
                }
            }],
            'photos.*' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);
        $paths = [];
        try {
            $id = DB::transaction(function () use ($request, $data, &$paths): int {
                $existing = DB::table('complaints')->where('submission_key', $data['submission_key'])->first();
                if ($existing) {
                    return $existing->id;
                }
                $identity = $request->file('identity_document');
                $identityPath = $identity->store('complaint-identities', 'local');
                abort_unless($identityPath, 500, 'The ID could not be stored. Please try again.');
                $paths[] = $identityPath;
                $photos = [];
                foreach ($request->file('photos', []) as $file) {
                    $path = $file->store('complaint-evidence', 'local');
                    abort_unless($path, 500, 'The photo could not be stored. Please try again.');
                    $paths[] = $path;
                    $photos[] = ['path' => $path, 'name' => basename($file->getClientOriginalName())];
                }

                $id = DB::table('complaints')->insertGetId([
                    ...collect($data)->except(['consent', 'photos', 'identity_document'])->all(),
                    'reference' => 'CMP-'.Str::upper((string) Str::uuid()),
                    'user_id' => null,
                    'photos' => json_encode($photos, JSON_THROW_ON_ERROR),
                    'identity_document_path' => $identityPath, 'identity_document_name' => Str::limit(basename($identity->getClientOriginalName()), 250, ''),
                    'consented_at' => now(), 'consent_version' => 'e-sumbong-v2',
                    'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('complaint_actions')->insert([
                    'complaint_id' => $id, 'status' => 'pending',
                    'notes' => 'Complaint received by CTTMD-PACD.', 'created_at' => now(),
                ]);

                return $id;
            });
        } catch (UniqueConstraintViolationException $exception) {
            Storage::disk('local')->delete($paths);
            $id = DB::table('complaints')->where('submission_key', $data['submission_key'])->value('id');
            if (! $id) {
                throw $exception;
            }
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($paths);
            throw $exception;
        }

        return response()->json(['complaint' => $this->trackingResource(DB::table('complaints')->find($id))], 201);
    }

    public function photo(Request $request, string $reference, int $index): StreamedResponse
    {
        $complaint = DB::table('complaints')->where('reference', $reference)->first();
        abort_unless($complaint, 404);
        $photo = json_decode($complaint->photos, true, flags: JSON_THROW_ON_ERROR)[$index] ?? null;
        abort_unless($photo && Storage::disk('local')->exists($photo['path']), 404);

        return Storage::disk('local')->download($photo['path'], $photo['name'], ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function identityDocument(string $reference): StreamedResponse
    {
        $complaint = DB::table('complaints')->where('reference', $reference)->first();
        abort_unless($complaint && $complaint->identity_document_path && Storage::disk('local')->exists($complaint->identity_document_path), 404);

        return Storage::disk('local')->download($complaint->identity_document_path, $complaint->identity_document_name, ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }

    public function verifyIdentity(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'verified', 'rejected'])],
            'notes' => ['nullable', 'string', 'max:3000', 'required_if:status,rejected'],
        ]);
        $id = DB::transaction(function () use ($request, $reference, $data): int {
            $complaint = DB::table('complaints')->where('reference', $reference)->lockForUpdate()->first();
            abort_unless($complaint, 404);
            abort_unless($complaint->identity_document_path && Storage::disk('local')->exists($complaint->identity_document_path), 422, 'No ID is available for verification.');
            DB::table('complaint_identity_reviews')->insert([
                'complaint_id' => $complaint->id, 'status' => $data['status'], 'notes' => $data['notes'] ?? null,
                'reviewed_by' => $request->user()->id, 'created_at' => now(),
            ]);

            return $complaint->id;
        });

        return response()->json(['complaint' => $this->resource(DB::table('complaints')->find($id), $request->user()->hasAccessRole('pacd') ? 'pacd' : 'admin')]);
    }

    private function resolutionDocuments(object $complaint): array
    {
        return DB::table('complaint_resolution_documents')->where('complaint_id', $complaint->id)->orderBy('id')
            ->get(['uuid', 'kind', 'name', 'created_at'])->map(fn (object $document): array => [
                ...(array) $document,
                'url' => '/api/public/complaints/'.$complaint->reference.'/resolution-documents/'.$document->uuid,
            ])->all();
    }

    public function resolutionDocument(Request $request, string $reference, string $document): StreamedResponse
    {
        $complaint = DB::table('complaints')->where('reference', $reference)->first();
        $staff = $request->user()?->hasAccessRole('admin', 'pacd') && $request->user()?->status === 'approved';
        abort_unless($complaint && ($complaint->status === 'done' || $staff), 404);
        $file = DB::table('complaint_resolution_documents')->where('complaint_id', $complaint->id)->where('uuid', $document)->first();
        abort_unless($file && Storage::disk('local')->exists($file->path), 404);
        $mime = Storage::disk('local')->mimeType($file->path);
        abort_unless(in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);

        return Storage::disk('local')->response($file->path, $file->name, [
            'Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    public function update(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(config('complaints.stages')))],
            'upload_key' => ['required_with:resolution_report,attachments', 'nullable', 'uuid'],
            'resolution_report' => ['prohibited_unless:status,done', 'nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'attachments' => ['prohibited_unless:status,done', 'nullable', 'array', 'max:5', function (string $attribute, mixed $value, \Closure $fail) use ($request): void {
                $total = collect($value)->sum(fn (mixed $file): int => $file instanceof UploadedFile ? (int) $file->getSize() : 0);
                $report = $request->file('resolution_report');
                $total += $report instanceof UploadedFile ? (int) $report->getSize() : 0;
                if ($total > 15 * 1024 * 1024) {
                    $fail('Keep the report and attachments within 15 MB combined.');
                }
            }],
            'attachments.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $paths = [];
        try {
            $id = DB::transaction(function () use ($request, $reference, $data, &$paths): int {
                $complaint = DB::table('complaints')->where('reference', $reference)->lockForUpdate()->first();
                abort_unless($complaint, 404);
                if (! empty($data['upload_key']) && DB::table('complaint_resolution_documents')->where('complaint_id', $complaint->id)->where('upload_key', $data['upload_key'])->exists()) {
                    return $complaint->id;
                }
                $report = $request->file('resolution_report');
                if ($data['status'] === 'done' && ! $report && ! DB::table('complaint_resolution_documents')->where('complaint_id', $complaint->id)->where('kind', 'report')->exists()) {
                    throw ValidationException::withMessages(['resolution_report' => 'Upload the Formal Investigation Report/Resolution before marking this complaint Resolved.']);
                }
                $files = [];
                if ($report) {
                    $files[] = ['file' => $report, 'kind' => 'report'];
                }
                foreach ($request->file('attachments', []) as $file) {
                    $files[] = ['file' => $file, 'kind' => 'attachment'];
                }
                foreach ($files as $index => $entry) {
                    $file = $entry['file'];
                    $path = $file->store('complaint-resolutions', 'local');
                    abort_unless($path, 500, 'The resolution document could not be stored. Please try again.');
                    $paths[] = $path;
                    DB::table('complaint_resolution_documents')->insert([
                        'uuid' => (string) Str::uuid(), 'complaint_id' => $complaint->id,
                        'upload_key' => $data['upload_key'], 'position' => $index, 'kind' => $entry['kind'],
                        'name' => Str::limit(basename($file->getClientOriginalName()), 250, ''), 'path' => $path,
                        'uploaded_by' => $request->user()->id, 'created_at' => now(),
                    ]);
                }
                if ($complaint->status === $data['status'] && ! $files) {
                    return $complaint->id;
                }
                $note = $complaint->status === $data['status'] ? 'Resolution documents published.' : 'Complaint stage: '.config('complaints.stages.'.$data['status']).'.';
                DB::table('complaints')->where('id', $complaint->id)->update([
                    'status' => $data['status'], 'review_notes' => $note,
                    'reviewed_by' => $request->user()->id, 'updated_at' => now(),
                ]);
                DB::table('complaint_actions')->insert([
                    'complaint_id' => $complaint->id, 'status' => $data['status'], 'notes' => $note,
                    'recorded_by' => $request->user()->id, 'created_at' => now(),
                ]);

                return $complaint->id;
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($paths);
            throw $exception;
        }

        return response()->json(['complaint' => $this->resource(DB::table('complaints')->find($id), $request->user()->hasAccessRole('pacd') ? 'pacd' : 'admin')]);
    }
}
