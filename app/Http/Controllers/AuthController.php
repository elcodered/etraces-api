<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    public function csrf(Request $request): JsonResponse
    {
        return response()->json(['token' => $request->session()->token()]);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required_without:email', 'nullable', 'string', 'max:255'],
            'email' => ['required_without:login', 'nullable', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);
        $login = strtolower(trim($data['login'] ?? $data['email']));
        $user = User::where(str_contains($login, '@') ? 'email' : 'username', $login)->first();
        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([$request->filled('login') ? 'login' : 'email' => ['The username, email, or password is incorrect.']]);
        }
        if ($user->status !== 'approved') {
            return response()->json(['message' => 'Your account is awaiting administrator approval or requires review. Please check the requirements below.', 'account_review' => $user->hasAccessRole('client') ? $this->accountReview($user) : null], 403);
        }
        Auth::login($user);
        $request->session()->regenerate();

        return response()->json(['user' => $user]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        foreach (['email', 'username'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => strtolower(trim($request->input($field)))]);
            }
        }
        $loginChanged = $request->input('email') !== $user->email
            || ($request->has('username') && $request->input('username') !== $user->username);
        $data = $request->validate([
            'name' => ['required_without:first_name', 'nullable', 'string', 'max:255'],
            'first_name' => ['required_without:name', 'required_with:last_name', 'nullable', 'string', 'max:80'],
            'middle_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['required_with:first_name', 'nullable', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'username' => ['sometimes', 'nullable', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9_.-]+$/', Rule::unique('users', 'username')->ignore($user->id)],
            'current_password' => [Rule::requiredIf($loginChanged), 'nullable', 'string', 'current_password:web'],
        ]);
        if (! empty($data['first_name'])) {
            foreach (['first_name', 'middle_name', 'last_name'] as $field) {
                $user->{$field} = $data[$field] ?? null;
            }
            $user->name = implode(' ', array_filter([$data['first_name'], $data['middle_name'] ?? null, $data['last_name']]));
        } else {
            $user->name = $data['name'];
        }
        $user->email = $data['email'];
        if (array_key_exists('username', $data)) {
            $user->username = $data['username'];
        }
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }
        $user->save();

        return response()->json(['user' => $user, 'message' => 'Your profile has been updated.']);
    }

    public function register(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required_without:first_name', 'nullable', 'string', 'max:255'],
            'first_name' => ['required_without:name', 'required_with:middle_name,last_name', 'nullable', 'string', 'max:80'],
            'middle_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['required_without:name', 'required_with:first_name,middle_name', 'nullable', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
            'cooperative_name' => ['required', 'string', 'max:255'],
            'registration_number' => ['nullable', 'string', 'max:255'],
            'contact_number' => ['required', 'string', 'max:40', 'regex:/^[+0-9\s().-]{7,40}$/'],
            'board_resolution' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'representative_id' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'cooperative_document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        if (! empty($data['first_name'])) {
            $data['name'] = implode(' ', array_filter([$data['first_name'], $data['middle_name'] ?? null, $data['last_name']], fn (?string $part): bool => $part !== null && $part !== ''));
        }
        $paths = [];
        try {
            DB::transaction(function () use ($data, $request, &$paths): void {
                $user = User::create(collect($data)->except(['board_resolution', 'representative_id', 'cooperative_document'])->all());
                foreach (['board_resolution', 'representative_id', 'cooperative_document'] as $field) {
                    $path = $request->file($field)->store('account-verifications/'.$user->id, 'local');
                    if (! $path) {
                        throw new \RuntimeException('Unable to store verification document.');
                    }
                    $paths[] = $path;
                    $user->{$field.'_path'} = $path;
                }
                $user->role = 'client';
                $user->status = 'pending';
                $user->recordAccountEvent('registered', $user, null, 'Registration and verification documents submitted.');
                $user->save();
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($paths);
            throw $exception;
        }

        return response()->json(['message' => 'Registration submitted. Your account must be approved by an administrator before you can sign in.'], 201);
    }

    private function accountReview(User $user): array
    {
        return $user->only(['status', 'review_notes', 'account_audit_trail']);
    }

    public function replaceRegistrationDocuments(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'], 'password' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:5000'],
            'board_resolution' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'representative_id' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
            'cooperative_document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $login = strtolower(trim($data['login']));
        $paths = [];
        try {
            $user = DB::transaction(function () use ($request, $data, $login, &$paths): User {
                $user = User::where(str_contains($login, '@') ? 'email' : 'username', $login)->lockForUpdate()->first();
                if (! $user || ! Hash::check($data['password'], $user->password)) {
                    throw ValidationException::withMessages(['login' => 'The username, email, or password is incorrect.']);
                }
                abort_unless($user->hasAccessRole('client') && $user->status === 'revision', 403, 'Documents can be replaced when corrections are requested.');
                $previous = $user->status;
                $user->status = 'pending';
                foreach (['board_resolution', 'representative_id', 'cooperative_document'] as $type) {
                    if (! $request->hasFile($type)) {
                        continue;
                    }
                    $path = $request->file($type)->store('account-verifications/'.$user->id, 'local');
                    if (! $path) {
                        throw new \RuntimeException('Unable to store verification document.');
                    }
                    $paths[] = $path;
                    $user->{$type.'_path'} = $path;
                    $reviews = $user->account_document_reviews ?? [];
                    $reviews[$type] = false;
                    $user->account_document_reviews = $reviews;
                    $user->recordAccountEvent('document_replaced', $user, $previous, $data['reason'], ['document' => $type, 'filename' => $request->file($type)->getClientOriginalName()]);
                    $previous = 'pending';
                }
                if ($paths === []) {
                    throw ValidationException::withMessages(['documents' => 'Select at least one replacement document.']);
                }
                $user->save();

                return $user;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($paths);
            throw $exception;
        }

        return response()->json(['message' => 'Replacement documents submitted for review.', 'account_review' => $this->accountReview($user)]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user()]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Signed out.']);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', Password::min(8)],
        ]);
        $user = $request->user();
        $user->password = $data['password'];
        $user->remember_token = Str::random(60);
        $user->save();

        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'Your password has been changed. Sign in again with your new password.']);
    }
}
