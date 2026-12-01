<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminChangePasswordTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guest_cannot_change_password(): void
    {
        $this->patchJson('/api/admin/password', [])->assertUnauthorized();
    }

    public function test_client_cannot_use_the_admin_password_endpoint(): void
    {
        $client = User::factory()->approved()->create();
        $this->actingAs($client)->patchJson('/api/admin/password', [
            'current_password' => 'password', 'password' => 'New-client-123', 'password_confirmation' => 'New-client-123',
        ])->assertForbidden();
        $this->assertTrue(Hash::check('password', $client->fresh()->password));
    }

    public function test_incorrect_current_password_leaves_password_unchanged(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->patchJson('/api/admin/password', [
            'current_password' => 'incorrect', 'password' => 'New-admin-123', 'password_confirmation' => 'New-admin-123',
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
        $this->assertAuthenticatedAs($admin);
    }

    public function test_confirmation_must_match_and_new_password_must_be_long_enough(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->patchJson('/api/admin/password', [
            'current_password' => 'password', 'password' => 'short', 'password_confirmation' => 'different',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }

    public function test_new_password_cannot_equal_current_password(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->patchJson('/api/admin/password', [
            'current_password' => 'password', 'password' => 'password', 'password_confirmation' => 'password',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }

    public function test_success_changes_only_current_admin_and_invalidates_their_sessions(): void
    {
        $admin = User::factory()->admin()->create();
        $otherAdmin = User::factory()->admin()->create();
        $oldRememberToken = $admin->remember_token;
        config(['session.driver' => 'database']);
        DB::table('sessions')->insert([
            ['id' => 'other-admin-session', 'user_id' => $otherAdmin->id, 'payload' => '', 'last_activity' => time()],
            ['id' => 'same-admin-other-device', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()],
        ]);
        $this->actingAs($admin)->patchJson('/api/admin/password', [
            'current_password' => 'password', 'password' => 'New-admin-123', 'password_confirmation' => 'New-admin-123',
            'user_id' => $otherAdmin->id,
        ])->assertOk()->assertJsonPath('message', 'Your password has been changed. Sign in again with your new password.');
        $this->assertTrue(Hash::check('New-admin-123', $admin->fresh()->password));
        $this->assertFalse(Hash::check('password', $admin->fresh()->password));
        $this->assertNotSame($oldRememberToken, $admin->fresh()->remember_token);
        $this->assertTrue(Hash::check('password', $otherAdmin->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'same-admin-other-device']);
        $this->assertDatabaseHas('sessions', ['id' => 'other-admin-session']);
        $this->assertGuest();
        $this->getJson('/api/admin/accounts')->assertUnauthorized();
    }

    public function test_new_password_can_be_used_for_login_after_change(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->patchJson('/api/admin/password', [
            'current_password' => 'password', 'password' => 'New-admin-123', 'password_confirmation' => 'New-admin-123',
        ])->assertOk();
        $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'New-admin-123'])->assertOk()->assertJsonPath('user.id', $admin->id);
        $this->assertAuthenticatedAs($admin);
    }
}
