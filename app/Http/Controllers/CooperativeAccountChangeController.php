<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CooperativeAccountChangeController extends Controller
{
    private const FIELDS = ['name', 'email', 'contact_number', 'cooperative_name', 'registration_number'];

    private const DOCUMENTS = ['board_resolution', 'representative_id', 'cooperative_document', 'profile_photo'];

    public function store(Request $request): JsonResponse
    {
        foreach (self::FIELDS as $field) {
            if (is_string($request->input($field))) {
                $value = trim($request->input($field));
                $request->merge([$field => $field === 'email' ? strtolower($value) : $value]);
            }
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($request->user()->id)],
            'contact_number' => ['required', 'string', 'max:40', 'regex:/^[+0-9\s().-]{7,40}$/'],
            'cooperative_name' => ['required', 'string', 'max:255'],
            'registration_number' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'max:5000'],
            'current_password' => ['required', 'string', 'current_password:web'],
            ...array_fill_keys(self::DOCUMENTS, ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120']),
            'profile_photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png', 'max:2048', 'dimensions:max_width=4096,max_height=4096'],
            'remove_profile_photo' => ['sometimes', 'boolean'],
        ]);
        $paths = [];
        try {
            $user = DB::transaction(function () use ($request, $data, &$paths): User {
                $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                abort_unless($user->hasAccessRole('client') && $user->status === 'approved', 403);
                abort_if(($user->cooperative_account_change['status'] ?? null) === 'pending', 409, 'An account change is already awaiting administrator approval.');
                $changes = [];
                foreach (self::FIELDS as $field) {
                    $value = $data[$field] ?? null;
                    if ($value !== $user->{$field}) {
                        $changes[$field] = ['before' => $user->{$field}, 'after' => $value];
                    }
                }
                if (isset($changes['name']) && (! $request->hasFile('board_resolution') || ! $request->hasFile('representative_id'))) {
                    throw ValidationException::withMessages(['documents' => 'A liaison change requires an updated board resolution and the new representative’s valid ID.']);
                }
                if (trim($data['reason']) === '') {
                    throw ValidationException::withMessages(['reason' => 'Explain why the account needs to be updated.']);
                }
                $removePhoto = $request->boolean('remove_profile_photo');
                if ($removePhoto && ($request->hasFile('profile_photo') || ! $user->profile_photo_path)) {
                    throw ValidationException::withMessages(['profile_photo' => 'Choose either a replacement picture or removal of your current picture.']);
                }
                if ($removePhoto || $request->hasFile('profile_photo')) {
                    $changes['profile_photo'] = ['before' => $user->profile_photo_path ? 'Current profile picture' : 'Initials', 'after' => $removePhoto ? 'Initials' : 'New profile picture'];
                }
                $documents = [];
                foreach (self::DOCUMENTS as $type) {
                    if (! $request->hasFile($type)) {
                        continue;
                    }
                    $path = $request->file($type)->store('account-verifications/'.$user->id.'/change-requests', 'local');
                    if (! $path) {
                        throw new \RuntimeException('Unable to store verification document.');
                    }
                    $paths[] = $path;
                    $documents[$type] = ['path' => $path, 'filename' => $request->file($type)->getClientOriginalName()];
                }
                if ($changes === [] && $documents === []) {
                    throw ValidationException::withMessages(['changes' => 'Change an account detail or select a replacement document.']);
                }
                $id = (string) Str::uuid();
                $user->cooperative_account_change = [
                    'id' => $id, 'status' => 'pending', 'changes' => $changes, 'documents' => $documents,
                    'reason' => trim($data['reason']), 'submitted_at' => now()->toIso8601String(),
                    'submitted_by' => $user->id, 'submitted_by_name' => $user->name,
                    'remove_profile_photo' => $removePhoto, 'photo_before' => hash('sha256', $user->profile_photo_path ?? ''),
                ];
                $user->recordAccountEvent('account_change_requested', $user, $user->status, trim($data['reason']), [
                    'request_id' => $id, 'changes' => $changes,
                    'documents' => array_map(fn (array $document): array => ['filename' => $document['filename']], $documents),
                ]);
                $user->save();

                return $user;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($paths);
            throw $exception;
        }

        return response()->json(['user' => $user, 'message' => 'Changes submitted for administrator approval. Your current account details remain active.'], 201);
    }

    public function review(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'uuid'], 'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'reason' => ['required', 'string', 'max:5000'],
        ]);
        $oldPhotoPath = null;
        $user = DB::transaction(function () use ($request, $user, $data, &$oldPhotoPath): User {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->hasAccessRole('client'), 403);
            $change = $user->cooperative_account_change;
            abort_unless(($change['id'] ?? null) === $data['request_id'] && ($change['status'] ?? null) === 'pending', 409, 'This change request is no longer awaiting review. Refresh the account.');
            if (trim($data['reason']) === '') {
                throw ValidationException::withMessages(['reason' => 'Explain your decision.']);
            }
            if ($data['decision'] === 'approved') {
                abort_unless($user->status === 'approved', 422, 'The cooperative account must be approved before its changes can be approved.');
                foreach ($change['changes'] as $field => $values) {
                    if ($field === 'profile_photo') {
                        abort_unless(hash_equals($change['photo_before'], hash('sha256', $user->profile_photo_path ?? '')), 409, 'The profile picture changed after submission. Reject this request and ask for a new one.');
                        $oldPhotoPath = $user->profile_photo_path;

                        continue;
                    }
                    abort_unless(in_array($field, self::FIELDS, true) && $user->{$field} === $values['before'], 409, 'Account details changed after submission. Reject this request and ask the cooperative to submit a new one.');
                }
                if (isset($change['changes']['email'])) {
                    validator(['email' => $change['changes']['email']['after']], ['email' => [Rule::unique('users', 'email')->ignore($user->id)]])->validate();
                }
                foreach ($change['documents'] as $document) {
                    abort_unless(Storage::disk('local')->exists($document['path']), 422, 'A replacement document is unavailable. Reject this request and ask for a new upload.');
                }
                foreach ($change['changes'] as $field => $values) {
                    if ($field !== 'profile_photo') {
                        $user->{$field} = $values['after'];
                    }
                }
                if ($change['remove_profile_photo'] ?? false) {
                    $user->profile_photo_path = null;
                }
                if (isset($change['changes']['name'])) {
                    $user->first_name = null;
                    $user->middle_name = null;
                    $user->last_name = null;
                }
                if (isset($change['changes']['email'])) {
                    $user->email_verified_at = null;
                }
                $reviews = $user->account_document_reviews ?? [];
                foreach ($change['documents'] as $type => $document) {
                    $user->{$type.'_path'} = $document['path'];
                    if ($type !== 'profile_photo') {
                        $reviews[$type] = true;
                    }
                }
                $user->account_document_reviews = $reviews;
            }
            $change['status'] = $data['decision'];
            $change['review_reason'] = trim($data['reason']);
            $change['reviewed_by'] = $request->user()->id;
            $change['reviewed_by_name'] = $request->user()->name;
            $change['reviewed_at'] = now()->toIso8601String();
            $user->cooperative_account_change = $change;
            $user->recordAccountEvent('account_change_'.$data['decision'], $request->user(), $user->status, trim($data['reason']), [
                'request_id' => $change['id'], 'changes' => $change['changes'],
                'documents' => array_map(fn (array $document): array => ['filename' => $document['filename']], $change['documents']),
            ]);
            $user->save();

            return $user;
        });

        if ($oldPhotoPath) {
            Storage::disk('local')->delete($oldPhotoPath);
        }

        return response()->json(['user' => $user, 'message' => $data['decision'] === 'approved' ? 'Account changes approved and applied.' : 'Account changes rejected. Current details remain active.']);
    }

    public function document(Request $request, User $user, string $change, string $type): StreamedResponse
    {
        abort_unless($request->user()->hasAccessRole('admin') || $request->user()->id === $user->id, 403);
        abort_unless($user->hasAccessRole('client') && in_array($type, self::DOCUMENTS, true), 404);
        $pending = $user->cooperative_account_change;
        abort_unless(($pending['id'] ?? null) === $change, 404);
        $path = $pending['documents'][$type]['path'] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        $mime = Storage::disk('local')->mimeType($path);
        abort_unless(in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);

        return Storage::disk('local')->response($path, $type.'.'.pathinfo($path, PATHINFO_EXTENSION), [
            'Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }
}
