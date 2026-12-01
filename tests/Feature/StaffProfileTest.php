<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class StaffProfileTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_every_administration_role_can_edit_their_own_profile_without_changing_access(): void
    {
        $other = User::factory()->admin()->create();
        foreach (['admin', 'inspector', 'evaluator', 'pacd'] as $role) {
            $user = User::factory()->approved()->create(['role' => $role]);
            $originalPassword = $user->password;
            $this->actingAs($user)->patchJson('/api/auth/profile', [
                'name' => 'Updated Staff', 'email' => $user->email, 'username' => null,
                'role' => 'admin', 'status' => 'rejected', 'id' => $other->id, 'password' => 'Changed-password',
            ])->assertOk()->assertJsonPath('user.name', 'Updated Staff')->assertJsonPath('user.id', $user->id)
                ->assertJsonPath('user.role', $role)->assertJsonPath('user.status', 'approved')->assertJsonMissingPath('user.password');
            $this->assertSame($originalPassword, $user->fresh()->password);
            $this->assertAuthenticatedAs($user);
        }
        $this->assertNotSame('Updated Staff', $other->fresh()->name);
    }

    public function test_structured_names_and_credentials_are_saved_and_new_login_works(): void
    {
        $user = User::factory()->admin()->create(['first_name' => 'Old', 'middle_name' => 'Middle', 'last_name' => 'Name', 'username' => 'old.username']);
        $this->actingAs($user)->patchJson('/api/auth/profile', [
            'first_name' => 'New', 'middle_name' => null, 'last_name' => 'Name',
            'email' => 'NEW@example.test', 'username' => 'NEW.Username', 'current_password' => 'password',
        ])->assertOk()->assertJsonPath('user.name', 'New Name')->assertJsonPath('user.middle_name', null)
            ->assertJsonPath('user.email', 'new@example.test')->assertJsonPath('user.username', 'new.username')
            ->assertJsonPath('user.email_verified_at', null);
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.name', 'New Name');
        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/login', ['login' => 'new.username', 'password' => 'password'])->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/login', ['login' => 'new@example.test', 'password' => 'password'])->assertOk();
        $this->postJson('/api/auth/logout')->assertOk();
        $this->postJson('/api/auth/login', ['login' => 'old.username', 'password' => 'password'])->assertUnprocessable();
    }

    public function test_login_changes_need_current_password_and_duplicate_identifiers_are_rejected(): void
    {
        $user = User::factory()->admin()->create(['username' => 'my.username']);
        $other = User::factory()->admin()->create(['username' => 'taken.username']);
        $this->actingAs($user);
        $data = ['name' => $user->name, 'email' => 'updated@example.test', 'username' => 'updated.username'];
        $this->patchJson('/api/auth/profile', $data)->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->patchJson('/api/auth/profile', [...$data, 'current_password' => 'incorrect'])->assertUnprocessable();
        $this->patchJson('/api/auth/profile', [...$data, 'email' => $other->email, 'username' => $other->username, 'current_password' => 'password'])
            ->assertUnprocessable()->assertJsonValidationErrors(['email', 'username']);
        $this->assertSame('my.username', $user->fresh()->username);
        $this->patchJson('/api/auth/profile', ['name' => $user->name, 'email' => $user->email, 'username' => $user->username])->assertOk();
    }

    public function test_profiles_validate_names_email_and_username_and_allow_legacy_email_only_accounts(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);
        $data = ['name' => 'Administrator Name', 'email' => $user->email];
        $this->patchJson('/api/auth/profile', ['name' => '', 'email' => $user->email])->assertUnprocessable();
        $this->patchJson('/api/auth/profile', [...$data, 'email' => 'invalid'])->assertUnprocessable();
        $this->patchJson('/api/auth/profile', [...$data, 'username' => 'bad@username', 'current_password' => 'password'])->assertUnprocessable();
        $this->patchJson('/api/auth/profile', ['first_name' => 'Only', 'email' => $user->email])->assertUnprocessable()->assertJsonValidationErrors('last_name');
        $this->patchJson('/api/auth/profile', [...$data, 'username' => null])->assertOk()->assertJsonPath('user.username', null);
    }

    public function test_guests_clients_and_unapproved_staff_cannot_edit_administration_profiles(): void
    {
        $this->patchJson('/api/auth/profile', [])->assertUnauthorized();
        foreach ([User::factory()->approved()->create(), User::factory()->admin()->create(['status' => 'pending'])] as $user) {
            $this->actingAs($user)->patchJson('/api/auth/profile', ['name' => 'Updated', 'email' => $user->email])->assertForbidden();
        }
    }

    public function test_custom_staff_roles_can_edit_profiles_and_keep_their_role(): void
    {
        $admin = User::factory()->admin()->create();
        $role = $this->actingAs($admin)->postJson('/api/admin/roles', ['label' => 'Evaluation Team', 'access_role' => 'evaluator'])->assertCreated()->json('role.value');
        $staff = User::factory()->approved()->create(['role' => $role]);
        $this->actingAs($staff)->patchJson('/api/auth/profile', ['name' => 'My Updated Name', 'email' => $staff->email])->assertOk()
            ->assertJsonPath('user.role', $role)->assertJsonPath('user.access_role', 'evaluator');
        $this->getJson('/api/admin/users')->assertForbidden();
    }
}
