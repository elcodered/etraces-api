<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfilePhotoTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function accountPayload(User $user, array $overrides = []): array
    {
        return [...$user->only(['name', 'email', 'cooperative_name', 'contact_number', 'registration_number']),
            'current_password' => 'password', 'reason' => 'Update our cooperative picture.', ...$overrides];
    }

    private function client(): User
    {
        return User::factory()->approved()->create(['cooperative_name' => 'Butuan Transport Cooperative', 'contact_number' => '09123456789']);
    }

    public function test_admin_can_upload_replace_and_remove_a_private_profile_picture(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->postJson('/api/auth/profile-photo', ['profile_photo' => UploadedFile::fake()->image('first.png')])
            ->assertOk()->assertJsonMissingPath('user.profile_photo_path');
        $first = $admin->fresh();
        $firstPath = $first->profile_photo_path;
        $firstUrl = $first->profile_photo_url;
        $this->get($firstUrl)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->actingAs($first)->getJson('/api/auth/me')->assertJsonPath('user.profile_photo_url', $firstUrl);
        $this->postJson('/api/auth/profile-photo', ['profile_photo' => UploadedFile::fake()->image('second.jpg')])->assertOk();
        $second = $admin->fresh();
        $this->assertNotSame($firstUrl, $second->profile_photo_url);
        Storage::disk('local')->assertMissing($firstPath);
        Storage::disk('local')->assertExists($second->profile_photo_path);
        $this->get($firstUrl)->assertNotFound();
        $this->deleteJson('/api/auth/profile-photo')->assertOk()->assertJsonPath('user.profile_photo_url', null);
        Storage::disk('local')->assertMissing($second->profile_photo_path);
        $this->assertSame(['profile_photo_updated', 'profile_photo_updated', 'profile_photo_removed'], array_column($admin->fresh()->account_audit_trail, 'action'));
        $this->deleteJson('/api/auth/profile-photo')->assertOk();
        $this->assertCount(3, $admin->fresh()->account_audit_trail);
    }

    public function test_photos_require_authentication_and_cannot_be_read_by_other_cooperatives(): void
    {
        Storage::fake('local');
        $client = $this->client();
        $client->profile_photo_path = UploadedFile::fake()->image('current.png')->store('profile-photos', 'local');
        $client->save();
        $url = $client->profile_photo_url;
        $this->getJson($url)->assertUnauthorized();
        $this->postJson('/api/auth/profile-photo', [])->assertUnauthorized();
        $this->actingAs($this->client())->get($url)->assertForbidden();
        $this->actingAs($client)->get($url)->assertOk();
        $this->postJson('/api/auth/profile-photo', ['profile_photo' => UploadedFile::fake()->image('bypass.png')])->assertForbidden();
        $this->deleteJson('/api/auth/profile-photo')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get($url)->assertOk();
    }

    public function test_cooperative_photo_upload_waits_for_admin_approval_and_keeps_an_audit(): void
    {
        Storage::fake('local');
        $client = $this->client();
        $this->actingAs($client)->postJson('/api/client/account/change-request', $this->accountPayload($client, [
            'profile_photo' => UploadedFile::fake()->image('cooperative.png'),
        ]))->assertCreated()->assertJsonPath('user.profile_photo_url', null)->assertJsonMissingPath('user.account_change.documents.0.path');
        $pending = $client->fresh();
        $this->assertNull($pending->profile_photo_path);
        $change = $pending->account_change;
        $this->get($change['documents'][0]['url'])->assertOk()->assertHeader('Content-Type', 'image/png');
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$client->id.'/change-request', [
            'request_id' => $change['id'], 'decision' => 'approved', 'reason' => 'Cooperative picture verified.',
        ])->assertOk();
        $fresh = $client->fresh();
        $this->assertNotNull($fresh->profile_photo_url);
        $this->get($fresh->profile_photo_url)->assertOk();
        $this->assertArrayNotHasKey('profile_photo', $fresh->account_document_reviews);
        $this->assertSame('account_change_requested', $fresh->account_audit_trail[0]['action']);
        $this->assertSame('account_change_approved', $fresh->account_audit_trail[1]['action']);
        $this->assertSame('cooperative.png', $fresh->account_audit_trail[1]['documents']['profile_photo']['filename']);
        $this->assertSame($admin->id, $fresh->account_audit_trail[1]['actor_id']);
    }

    public function test_rejected_photo_is_not_applied_and_removal_also_requires_approval(): void
    {
        Storage::fake('local');
        $client = $this->client();
        $oldPath = UploadedFile::fake()->image('original.png')->store('profile-photos', 'local');
        $client->profile_photo_path = $oldPath;
        $client->save();
        $admin = User::factory()->admin()->create();
        $this->actingAs($client)->postJson('/api/client/account/change-request', $this->accountPayload($client, [
            'profile_photo' => UploadedFile::fake()->image('replacement.png'),
        ]))->assertCreated();
        $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$client->id.'/change-request', [
            'request_id' => $client->fresh()->account_change['id'], 'decision' => 'rejected', 'reason' => 'Use a clearer picture.',
        ])->assertOk();
        $this->assertSame($oldPath, $client->fresh()->profile_photo_path);
        $this->actingAs($client->fresh())->postJson('/api/client/account/change-request', $this->accountPayload($client, ['remove_profile_photo' => true]))->assertCreated();
        $this->assertSame($oldPath, $client->fresh()->profile_photo_path);
        $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$client->id.'/change-request', [
            'request_id' => $client->fresh()->account_change['id'], 'decision' => 'approved', 'reason' => 'Removal approved.',
        ])->assertOk()->assertJsonPath('user.profile_photo_url', null);
        Storage::disk('local')->assertMissing($oldPath);
        $this->assertSame('Initials', $client->fresh()->account_audit_trail[3]['changes']['profile_photo']['after']);
    }

    public function test_invalid_oversized_or_extreme_dimension_images_are_rejected_for_both_flows(): void
    {
        Storage::fake('local');
        $client = $this->client();
        $admin = User::factory()->admin()->create();
        foreach (['admin', 'client'] as $kind) {
            foreach ([UploadedFile::fake()->create('file.pdf', 5, 'application/pdf'), UploadedFile::fake()->image('large.png')->size(2049), UploadedFile::fake()->image('wide.png', 4097, 1), UploadedFile::fake()->create('photo.svg', 1, 'image/svg+xml')] as $file) {
                if ($kind === 'admin') {
                    $this->actingAs($admin)->postJson('/api/auth/profile-photo', ['profile_photo' => $file])->assertUnprocessable()->assertJsonValidationErrors('profile_photo');
                } else {
                    $this->actingAs($client)->postJson('/api/client/account/change-request', $this->accountPayload($client, ['profile_photo' => $file]))->assertUnprocessable()->assertJsonValidationErrors('profile_photo');
                }
            }
        }
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_photo_removal_and_upload_cannot_be_requested_together(): void
    {
        Storage::fake('local');
        $client = $this->client();
        $this->actingAs($client)->postJson('/api/client/account/change-request', $this->accountPayload($client, ['remove_profile_photo' => true]))->assertUnprocessable();
        $client->profile_photo_path = UploadedFile::fake()->image('original.png')->store('profile-photos', 'local');
        $client->save();
        $this->actingAs($client)->postJson('/api/client/account/change-request', $this->accountPayload($client, [
            'remove_profile_photo' => true, 'profile_photo' => UploadedFile::fake()->image('new.png'),
        ]))->assertUnprocessable();
        $this->assertCount(1, Storage::disk('local')->allFiles());
    }

    public function test_failed_upload_rolls_back_the_photo_and_audit_and_cleans_up_the_new_file(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        $oldPath = UploadedFile::fake()->image('original.png')->store('profile-photos', 'local');
        $admin->profile_photo_path = $oldPath;
        $admin->save();
        User::saving(function (User $user) use ($admin): void {
            if ($user->id === $admin->id && $user->isDirty('profile_photo_path')) {
                throw new \RuntimeException('Simulated failure.');
            }
        });
        try {
            $this->actingAs($admin)->postJson('/api/auth/profile-photo', ['profile_photo' => UploadedFile::fake()->image('new.png')])->assertStatus(500);
            $this->assertSame($oldPath, $admin->fresh()->profile_photo_path);
            $this->assertNull($admin->fresh()->account_audit_trail);
            $this->assertSame([$oldPath], Storage::disk('local')->allFiles());
        } finally {
            User::flushEventListeners();
        }
    }

    public function test_failed_cooperative_photo_approval_preserves_existing_picture_and_pending_history(): void
    {
        Storage::fake('local');
        $client = $this->client();
        $oldPath = UploadedFile::fake()->image('original.png')->store('profile-photos', 'local');
        $client->profile_photo_path = $oldPath;
        $client->save();
        $this->actingAs($client)->postJson('/api/client/account/change-request', $this->accountPayload($client, [
            'profile_photo' => UploadedFile::fake()->image('new.png'),
        ]))->assertCreated();
        $pending = $client->fresh()->cooperative_account_change;
        $admin = User::factory()->admin()->create();
        User::saving(function (User $user) use ($client): void {
            if ($user->id === $client->id && $user->isDirty('profile_photo_path')) {
                throw new \RuntimeException('Simulated failure.');
            }
        });
        try {
            $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$client->id.'/change-request', [
                'request_id' => $pending['id'], 'decision' => 'approved', 'reason' => 'Verified.',
            ])->assertStatus(500);
            $this->assertSame($oldPath, $client->fresh()->profile_photo_path);
            $this->assertSame('pending', $client->fresh()->account_change['status']);
            $this->assertCount(1, $client->fresh()->account_audit_trail);
            Storage::disk('local')->assertExists([$oldPath, $pending['documents']['profile_photo']['path']]);
        } finally {
            User::flushEventListeners();
        }
    }
}
