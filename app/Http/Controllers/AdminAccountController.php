<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\RoleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminAccountController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['users' => User::whereIn('role', RoleCatalog::valuesForAccess('client'))->latest()->get()->map(function (User $user): array {
            return [...$user->toArray(), 'documents' => collect(['board_resolution' => 'Cooperative board resolution', 'representative_id' => 'Authorized representative’s valid ID', 'cooperative_document' => 'Cooperative registration / accreditation'])->map(function (string $label, string $key) use ($user): array {
                $path = $user->{$key.'_path'};

                return ['key' => $key, 'label' => $label, 'available' => (bool) $path, 'url' => $path ? '/api/admin/accounts/'.$user->id.'/documents/'.$key : null];
            })->values()->all()];
        })]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        abort_unless($user->hasAccessRole('client'), 403);
        $data = $request->validate(['status' => ['required', Rule::in(['approved', 'pending', 'in_review', 'revision', 'rejected'])], 'review_notes' => ['required_if:status,revision,rejected', 'nullable', 'string', 'max:5000']]);
        if ($data['status'] === 'approved' && (! $user->board_resolution_path || ! $user->representative_id_path || ! $user->cooperative_document_path)) {
            return response()->json(['message' => 'All three verification documents must be provided before this account can be approved.'], 422);
        }
        $user->status = $data['status'];
        $user->review_notes = $data['review_notes'] ?? null;
        $user->reviewed_by = $request->user()->id;
        $user->reviewed_at = now();
        $user->save();

        return response()->json(['user' => $user, 'message' => 'Account review saved.']);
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
