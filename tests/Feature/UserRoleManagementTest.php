<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserRoleManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_approved_administrators_can_manage_roles(): void
    {
        $target = User::factory()->approved()->create();
        $path = '/api/admin/users/'.$target->id.'/role';
        $this->getJson('/api/admin/users')->assertUnauthorized();
        $this->patchJson($path, ['role' => 'admin'])->assertUnauthorized();
        foreach ([User::factory()->approved()->create(), User::factory()->pacd()->create(), User::factory()->admin()->create(['status' => 'pending'])] as $actor) {
            $this->actingAs($actor)->getJson('/api/admin/users')->assertForbidden();
            $this->patchJson($path, ['role' => 'admin'])->assertForbidden();
        }
        $this->assertSame('client', $target->fresh()->role);
    }

    public function test_user_directory_filters_paginates_and_excludes_private_fields(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->pacd()->create(['name' => 'PACD Searchable']);
        User::factory()->approved()->create(['name' => 'Client Searchable', 'board_resolution_path' => 'private/board.pdf']);
        $this->actingAs($admin)->getJson('/api/admin/users?search=Searchable&role=pacd')->assertOk()
            ->assertJsonPath('users.total', 1)->assertJsonPath('users.data.0.name', 'PACD Searchable')
            ->assertJsonCount(6, 'roles');
        User::factory()->count(21)->create();
        $this->getJson('/api/admin/users')->assertOk()->assertJsonCount(20, 'users.data')
            ->assertJsonMissingPath('users.data.0.password')->assertJsonMissingPath('users.data.0.board_resolution_path')
            ->assertJsonMissingPath('users.data.0.remember_token');
        $this->getJson('/api/admin/users?page=2')->assertOk()->assertJsonPath('users.current_page', 2);
        $this->getJson('/api/admin/users?role=unknown')->assertUnprocessable();
    }

    public function test_role_assignment_preserves_existing_account_and_changes_access(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->approved()->create(['cooperative_name' => 'Existing Cooperative']);
        $password = $target->password;
        $this->actingAs($admin)->patchJson('/api/admin/users/'.$target->id.'/role', [
            'role' => 'pacd', 'name' => 'Overwritten', 'password' => 'unexpected-password',
        ])->assertOk()->assertJsonPath('user.role', 'pacd')->assertJsonPath('user.status', 'approved');
        $this->assertSame($password, $target->fresh()->password);
        $this->assertSame('Existing Cooperative', $target->fresh()->cooperative_name);
        $this->assertNotSame('Overwritten', $target->fresh()->name);
        $this->actingAs($target->fresh())->getJson('/api/pacd/complaints')->assertOk();
        $this->getJson('/api/client/account')->assertForbidden();
        $this->actingAs($admin)->patchJson('/api/admin/users/'.$target->id.'/role', ['role' => 'admin'])->assertOk();
        $this->actingAs($target->fresh())->getJson('/api/admin/users')->assertOk();
        $this->getJson('/api/pacd/complaints')->assertForbidden();
    }

    public function test_self_changes_invalid_roles_and_unapproved_promotions_are_rejected(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->create();
        $this->actingAs($admin)->patchJson('/api/admin/users/'.$admin->id.'/role', ['role' => 'client'])->assertForbidden();
        $path = '/api/admin/users/'.$target->id.'/role';
        $this->patchJson($path, ['role' => 'superadmin'])->assertUnprocessable();
        $this->patchJson($path, [])->assertUnprocessable();
        $this->patchJson('/api/admin/users/999999/role', ['role' => 'admin'])->assertNotFound();
        foreach (['pending', 'in_review', 'revision', 'rejected'] as $status) {
            $target->status = $status;
            $target->save();
            $this->patchJson($path, ['role' => 'admin', 'status' => 'approved'])->assertUnprocessable();
            $this->patchJson($path, ['role' => 'pacd'])->assertUnprocessable();
            $this->assertSame('client', $target->fresh()->role);
            $this->assertSame($status, $target->fresh()->status);
        }
    }

    public function test_staff_demotion_requires_cooperative_review_and_same_role_is_a_noop(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->admin()->create();
        $path = '/api/admin/users/'.$target->id.'/role';
        $this->actingAs($admin)->patchJson($path, ['role' => 'client'])->assertOk()
            ->assertJsonPath('user.role', 'client')->assertJsonPath('user.status', 'pending');
        $this->patchJson($path, ['role' => 'client'])->assertOk()->assertJsonPath('user.status', 'pending');
        $this->assertSame('admin', $admin->fresh()->role);
        $this->actingAs($target->fresh())->getJson('/api/admin/users')->assertForbidden();
        $this->getJson('/api/client/account')->assertForbidden();
        $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$target->id, ['status' => 'approved'])->assertUnprocessable();
        $approved = User::factory()->approved()->create();
        $this->patchJson('/api/admin/users/'.$approved->id.'/role', ['role' => 'client'])->assertOk()->assertJsonPath('user.status', 'approved');
    }

    public function test_administrator_can_create_assign_and_sign_in_with_a_custom_role(): void
    {
        $admin = User::factory()->admin()->create();
        $target = User::factory()->approved()->create();
        $role = $this->actingAs($admin)->postJson('/api/admin/roles', [
            'label' => 'Inspection Team', 'description' => 'Inspect vehicles.', 'access_role' => 'inspector',
        ])->assertCreated()->assertJsonPath('role.access_role', 'inspector')->json('role.value');
        $this->patchJson('/api/admin/users/'.$target->id.'/role', ['role' => $role])->assertOk();
        $this->assertSame('inspector', $target->fresh()->access_role);
        $this->getJson('/api/admin/users?role='.$role)->assertOk()->assertJsonPath('users.total', 1);
        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/login', ['email' => $target->email, 'password' => 'password'])->assertOk()
            ->assertJsonPath('user.role', $role)->assertJsonPath('user.access_role', 'inspector');
        $this->getJson('/api/inspection/bookings')->assertOk();
        $this->getJson('/api/franchise/applications')->assertForbidden();
        $this->postJson('/api/admin/roles', ['label' => 'Escalated', 'access_role' => 'admin'])->assertForbidden();
        $this->patchJson('/api/admin/users/'.$target->id.'/role', ['role' => 'admin'])->assertForbidden();
    }

    public function test_role_creation_requires_admin_and_valid_unique_names_and_profiles(): void
    {
        $data = ['label' => 'Field Staff', 'access_role' => 'inspector'];
        $this->postJson('/api/admin/roles', $data)->assertUnauthorized();
        foreach (['client', 'pacd', 'inspector', 'evaluator'] as $role) {
            $this->actingAs(User::factory()->approved()->create(['role' => $role]))->postJson('/api/admin/roles', $data)->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create())->postJson('/api/admin/roles', $data)->assertCreated();
        $this->postJson('/api/admin/roles', $data)->assertUnprocessable();
        $this->postJson('/api/admin/roles', ['label' => 'Administrator', 'access_role' => 'admin'])->assertUnprocessable();
        $this->postJson('/api/admin/roles', ['label' => 'Other', 'access_role' => 'unknown'])->assertUnprocessable();
        $this->postJson('/api/admin/roles', ['label' => '  ', 'access_role' => 'client'])->assertUnprocessable();
        foreach (['inspector', 'evaluator'] as $role) {
            $user = User::factory()->approved()->create();
            $this->patchJson('/api/admin/users/'.$user->id.'/role', ['role' => $role])->assertOk()->assertJsonPath('user.role', $role);
        }
    }

    public function test_custom_profiles_keep_the_same_workspace_boundaries_as_builtin_roles(): void
    {
        $admin = User::factory()->admin()->create();
        foreach (['admin' => '/api/admin/users', 'client' => '/api/client/account', 'pacd' => '/api/pacd/complaints', 'evaluator' => '/api/franchise/applications'] as $profile => $path) {
            $role = $this->actingAs($admin)->postJson('/api/admin/roles', ['label' => 'Custom '.$profile, 'access_role' => $profile])->assertCreated()->json('role.value');
            $user = User::factory()->approved()->create(['role' => $role]);
            $this->actingAs($user)->getJson($path)->assertOk();
            $this->getJson('/api/inspection/bookings')->assertStatus($profile === 'admin' || $profile === 'client' ? 200 : 403);
            if ($profile !== 'admin') {
                $this->getJson('/api/admin/users')->assertForbidden();
            }
        }
    }

    private function staffPayload(string $role = 'inspector'): array
    {
        return [
            'first_name' => 'Maria', 'middle_name' => 'Santos', 'last_name' => 'Cruz',
            'email' => 'MARIA@example.test', 'username' => 'Maria.Cruz',
            'password' => 'Staff-password-123', 'password_confirmation' => 'Staff-password-123', 'role' => $role,
        ];
    }

    public function test_admin_can_create_a_staff_login_with_names_username_and_hashed_password(): void
    {
        $admin = User::factory()->admin()->create();
        $response = $this->actingAs($admin)->postJson('/api/admin/users', $this->staffPayload())->assertCreated()
            ->assertJsonPath('user.name', 'Maria Santos Cruz')->assertJsonPath('user.first_name', 'Maria')
            ->assertJsonPath('user.middle_name', 'Santos')->assertJsonPath('user.last_name', 'Cruz')
            ->assertJsonPath('user.username', 'maria.cruz')->assertJsonPath('user.email', 'maria@example.test')
            ->assertJsonPath('user.role', 'inspector')->assertJsonPath('user.status', 'approved')
            ->assertJsonMissingPath('user.password');
        $user = User::findOrFail($response->json('user.id'));
        $this->assertTrue(Hash::check('Staff-password-123', $user->password));
        $this->assertStringNotContainsString('Staff-password-123', $response->getContent());
        $this->getJson('/api/admin/users?search=maria.cruz')->assertOk()->assertJsonPath('users.total', 1);
        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/login', ['login' => ' MARIA.CRUZ ', 'password' => 'Staff-password-123'])->assertOk()
            ->assertJsonPath('user.id', $user->id)->assertJsonPath('user.access_role', 'inspector');
        $this->getJson('/api/inspection/bookings')->assertOk();
        $this->getJson('/api/admin/users')->assertForbidden();
        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/login', ['login' => 'MARIA@example.test', 'password' => 'Staff-password-123'])->assertOk();
    }

    public function test_staff_creation_supports_other_profiles_and_optional_middle_name(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);
        $custom = $this->postJson('/api/admin/roles', ['label' => 'Evaluation Team', 'access_role' => 'evaluator'])->assertCreated()->json('role.value');
        foreach (['admin', 'pacd', 'evaluator', $custom] as $index => $role) {
            $data = [...$this->staffPayload($role), 'middle_name' => null, 'username' => 'staff'.$index, 'email' => 'staff'.$index.'@example.test'];
            $created = $this->postJson('/api/admin/users', $data)->assertCreated()->assertJsonPath('user.name', 'Maria Cruz')->assertJsonPath('user.role', $role);
            $this->assertSame($role === $custom ? 'evaluator' : $role, User::findOrFail($created->json('user.id'))->access_role);
        }
    }

    public function test_only_approved_admins_can_create_staff_accounts(): void
    {
        $data = $this->staffPayload();
        $this->postJson('/api/admin/users', $data)->assertUnauthorized();
        foreach (['client', 'pacd', 'inspector', 'evaluator'] as $role) {
            $this->actingAs(User::factory()->approved()->create(['role' => $role]))->postJson('/api/admin/users', $data)->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create(['status' => 'pending']))->postJson('/api/admin/users', $data)->assertForbidden();
        $this->assertDatabaseMissing('users', ['username' => 'maria.cruz']);
    }

    public function test_staff_creation_validates_credentials_and_cannot_overwrite_existing_users(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $data = $this->staffPayload();
        $original = $this->postJson('/api/admin/users', $data)->assertCreated()->json('user.id');
        $this->postJson('/api/admin/users', $data)->assertUnprocessable()->assertJsonValidationErrors(['email', 'username']);
        foreach ([['username' => 'bad@username'], ['username' => 'a'], ['password' => 'short', 'password_confirmation' => 'short'], ['password_confirmation' => 'different'], ['first_name' => ''], ['last_name' => ''], ['role' => 'unknown'], ['role' => 'client']] as $invalid) {
            $this->postJson('/api/admin/users', [...$data, 'username' => 'another', 'email' => 'another@example.test', ...$invalid])->assertUnprocessable();
        }
        $this->assertSame('Maria Santos Cruz', User::findOrFail($original)->name);
        $this->assertDatabaseMissing('users', ['username' => 'another']);
    }
}
