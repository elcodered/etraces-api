<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\RoleCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AdminUserRoleController extends Controller
{
    public function createUser(Request $request): JsonResponse
    {
        foreach (['username', 'email'] as $field) {
            if (is_string($request->input($field))) {
                $request->merge([$field => strtolower(trim($request->input($field)))]);
            }
        }
        $staffRoles = array_column(array_filter(RoleCatalog::all(), fn (array $role): bool => $role['access_role'] !== 'client'), 'value');
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:80'],
            'middle_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'username' => ['required', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9_.-]+$/', 'unique:users,username'],
            'password' => ['required', 'string', 'confirmed', 'max:255', Password::min(8)],
            'role' => ['required', Rule::in($staffRoles)],
        ]);
        $user = new User;
        foreach (['first_name', 'middle_name', 'last_name', 'email', 'username', 'password', 'role'] as $field) {
            $user->{$field} = $data[$field] ?? null;
        }
        $user->name = implode(' ', array_filter([$data['first_name'], $data['middle_name'] ?? null, $data['last_name']], fn (?string $part): bool => $part !== null && $part !== ''));
        $user->status = 'approved';
        $user->save();

        return response()->json([
            'user' => $user->only(['id', 'name', 'first_name', 'middle_name', 'last_name', 'email', 'username', 'role', 'status']),
            'message' => 'Staff account created. They can now sign in using their username or email and password.',
        ], 201);
    }

    public function store(Request $request): JsonResponse
    {
        $request->merge(['label' => trim((string) $request->input('label'))]);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:80', 'unique:user_roles,label', function (string $attribute, mixed $value, \Closure $fail): void {
                if (strtolower($value) === 'administrator' || in_array(strtolower($value), array_map('strtolower', array_column(RoleCatalog::PROFILES, 'label')), true)
                    || in_array(strtolower($value), array_column(RoleCatalog::PROFILES, 'value'), true)) {
                    $fail('This name is reserved for a built-in role.');
                }
            }],
            'description' => ['nullable', 'string', 'max:500'],
            'access_role' => ['required', Rule::in(array_column(RoleCatalog::PROFILES, 'value'))],
        ]);
        $role = [
            'value' => 'custom_'.Str::lower(Str::random(12)),
            'label' => $data['label'],
            'description' => $data['description'] ?? null,
            'access_role' => $data['access_role'],
        ];
        DB::table('user_roles')->insert([...$role, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['role' => [...$role, 'system' => false], 'message' => 'Role created. You can now assign it to existing users.'], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', Rule::in(array_column(RoleCatalog::all(), 'value'))],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $users = User::query()->select(['id', 'name', 'email', 'username', 'cooperative_name', 'role', 'status'])
            ->when($data['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('name', 'like', '%'.$search.'%')
                        ->orWhere('username', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%')
                        ->orWhere('cooperative_name', 'like', '%'.$search.'%');
                });
            })
            ->when($data['role'] ?? null, fn ($query, string $role) => $query->where('role', $role))
            ->orderBy('name')->orderBy('id')->paginate(20);

        return response()->json(['users' => $users, 'roles' => RoleCatalog::all()]);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate(['role' => ['required', Rule::in(array_column(RoleCatalog::all(), 'value'))]]);
        abort_if($user->id === $request->user()->id, 403, 'Ask another administrator to change your role.');

        $updated = DB::transaction(function () use ($request, $user, $data): User {
            $locked = User::whereIn('id', [$request->user()->id, $user->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $actor = $locked->get($request->user()->id);
            abort_unless($actor?->hasAccessRole('admin') && $actor?->status === 'approved', 403);
            $target = $locked->get($user->id);
            abort_unless($target, 404);
            if ($target->role === $data['role']) {
                return $target;
            }
            if ($target->status !== 'approved' && RoleCatalog::accessRole($data['role']) !== 'client') {
                throw ValidationException::withMessages(['role' => 'Approve this account in Cooperatives before assigning a staff role.']);
            }
            $wasClient = $target->hasAccessRole('client');
            $target->role = $data['role'];
            if ($target->hasAccessRole('client') && ! $wasClient) {
                $previousStatus = $target->status;
                $target->status = 'pending';
                $target->account_document_reviews = null;
                $target->recordAccountEvent('reopened', $actor, $previousStatus, 'Role changed to client; cooperative verification is required.');
                $target->reviewed_by = null;
                $target->reviewed_at = null;
                $target->review_notes = null;
            }
            $target->save();

            return $target;
        });

        return response()->json([
            'user' => $updated->only(['id', 'name', 'email', 'cooperative_name', 'role', 'status']),
            'message' => $updated->hasAccessRole('client') && $updated->status !== 'approved' ? 'Client role saved. The account must pass cooperative review before signing in.' : 'User role saved. Access changes apply to the next request.',
        ]);
    }
}
