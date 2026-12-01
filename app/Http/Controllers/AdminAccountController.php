<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\RoleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAccountController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['users' => User::whereIn('role', RoleCatalog::valuesForAccess('client'))->latest()->get()->map(function (User $user): array {
            return [...$user->toArray(), 'documents' => collect(['board_resolution' => 'Cooperative board resolution', 'representative_id' => 'Authorized representative’s valid ID', 'cooperative_document' => 'Cooperative registration / accreditation'])->map(function (string $label, string $key) use ($user): array {
                $path = $user->{$key.'_path'};

                return ['key' => $key, 'label' => $label, 'available' => (bool) $path, 'reviewed' => (bool) (($user->account_document_reviews ?? [])[$key] ?? ($user->status === 'approved')), 'url' => $path ? '/api/admin/accounts/'.$user->id.'/documents/'.$key : null];
            })->values()->all()];
        })]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        abort_unless($user->hasAccessRole('client'), 403);
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'pending', 'in_review', 'revision', 'rejected'])], 'review_notes' => ['required_if:status,revision,rejected', 'nullable', 'string', 'max:5000']]);
        $user = DB::transaction(function () use ($request, $user, $data): User {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->hasAccessRole('client'), 403);
            if ($data['status'] === 'approved' && (! $user->board_resolution_path || ! $user->representative_id_path || ! $user->cooperative_document_path)) {
                abort(422, 'All three verification documents must be provided before this account can be approved.');
            }
            $previous = $user->status;
            $action = match ($data['status']) {
                'approved' => 'approved', 'rejected' => 'rejected', 'revision' => 'corrections_requested',
                default => in_array($previous, ['approved', 'rejected'], true) ? 'reopened' : 'reviewed',
            };
            $reason = trim($data['review_notes'] ?? '');
            if ($reason === '' && in_array($action, ['approved', 'reopened'], true)) {
                throw ValidationException::withMessages(['review_notes' => 'Explain the reason for this decision.']);
            }
            $user->status = $data['status'];
            $user->review_notes = $reason ?: null;
            $user->reviewed_by = $request->user()->id;
            $user->reviewed_at = now();
            $user->recordAccountEvent($action, $request->user(), $previous, $reason ?: 'Account review started.');
            $user->save();

            return $user;
        });

        return response()->json(['user' => $user, 'message' => 'Account review saved.']);
    }

    public function reviewDocument(Request $request, User $user, string $type): JsonResponse
    {
        abort_unless(in_array($type, ['board_resolution', 'representative_id', 'cooperative_document'], true), 404);
        $data = $request->validate(['reviewed' => ['required', 'boolean']]);
        DB::transaction(function () use ($request, $user, $type, $data): void {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->hasAccessRole('client'), 403);
            abort_if(in_array($user->status, ['approved', 'rejected'], true), 422, 'Reopen the account before reviewing documents.');
            abort_unless($user->{$type.'_path'}, 422, 'This document has not been supplied.');
            $reviews = $user->account_document_reviews ?? [];
            if (($reviews[$type] ?? false) === $data['reviewed']) {
                return;
            }
            $reviews[$type] = $data['reviewed'];
            $user->account_document_reviews = $reviews;
            $user->recordAccountEvent('document_reviewed', $request->user(), $user->status, $data['reviewed'] ? 'Document marked reviewed.' : 'Document review reopened.', ['document' => $type, 'reviewed' => $data['reviewed']]);
            $user->save();
        });

        return response()->json(['message' => 'Document review saved.']);
    }

    public function document(User $user, string $type): StreamedResponse
    {
        abort_unless($user->hasAccessRole('client') && in_array($type, ['board_resolution', 'representative_id', 'cooperative_document'], true), 404);
        $path = $user->{$type.'_path'};
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        $mimeType = Storage::disk('local')->mimeType($path);
        abort_unless(in_array($mimeType, ['application/pdf', 'image/jpeg', 'image/png'], true), 415, 'This document type cannot be previewed.');

        return Storage::disk('local')->response($path, $type.'.'.pathinfo($path, PATHINFO_EXTENSION), [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
