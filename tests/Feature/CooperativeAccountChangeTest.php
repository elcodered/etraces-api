<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class CooperativeAccountChangeTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function payload(User $user, array $overrides = []): array
    {
        return [...$user->only(['name', 'email', 'contact_number', 'cooperative_name', 'registration_number']),
            'current_password' => 'password', 'reason' => 'Updated cooperative records.', ...$overrides];
    }

    public function test_changes_and_documents_only_take_effect_after_admin_approval_with_complete_audit(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('original-id.pdf', 'original');
        $client = User::factory()->approved()->create(['name' => 'Original Liaison', 'representative_id_path' => 'original-id.pdf', 'contact_number' => '09123456789', 'cooperative_name' => 'Test Transport Cooperative']);
        $admin = User::factory()->admin()->create();
        $this->actingAs($client)->postJson('/api/client/account/change-request', $this->payload($client, [
            'name' => 'New Liaison', 'email' => 'new-liaison@example.com',
            'board_resolution' => UploadedFile::fake()->image('board.png'),
            'representative_id' => UploadedFile::fake()->image('new-id.png'),
            'status' => 'rejected', 'role' => 'admin',
        ]))->assertCreated()->assertJsonPath('user.name', 'Original Liaison')->assertJsonPath('user.status', 'approved')
            ->assertJsonMissingPath('user.cooperative_account_change')->assertJsonMissingPath('user.account_change.documents.0.path');
        $pending = $client->fresh();
        $id = $pending->account_change['id'];
        $this->assertSame('original-id.pdf', $pending->representative_id_path);
        $this->assertSame('client', $pending->role);
        $this->assertSame('Original Liaison', $pending->account_audit_trail[0]['actor']);
        $url = $pending->account_change['documents'][1]['url'];
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->actingAs($admin)->get($url)->assertOk();
        $this->patchJson('/api/admin/accounts/'.$client->id.'/change-request', [
            'request_id' => $id, 'decision' => 'approved', 'reason' => 'New liaison authority and ID verified.',
        ])->assertOk()->assertJsonPath('user.name', 'New Liaison')->assertJsonPath('user.email', 'new-liaison@example.com');
        $fresh = $client->fresh();
        $this->assertSame('approved', $fresh->status);
        $this->assertTrue($fresh->account_document_reviews['representative_id']);
        $this->assertNotSame('original-id.pdf', $fresh->representative_id_path);
        Storage::disk('local')->assertExists(['original-id.pdf', $fresh->representative_id_path]);
        $trail = $fresh->account_audit_trail;
        $this->assertSame(['account_change_requested', 'account_change_approved'], array_column($trail, 'action'));
        $this->assertSame($client->id, $trail[0]['actor_id']);
        $this->assertSame($admin->id, $trail[1]['actor_id']);
        $this->assertSame(['before' => 'Original Liaison', 'after' => 'New Liaison'], $trail[1]['changes']['name']);
        $this->assertSame('new-id.png', $trail[1]['documents']['representative_id']['filename']);
        $this->assertSame($id, $trail[1]['request_id']);
        $this->assertNotEmpty($trail[1]['at']);
        $this->patchJson('/api/admin/accounts/'.$client->id.'/change-request', ['request_id' => $id, 'decision' => 'approved', 'reason' => 'Repeat'])->assertConflict();
        $this->assertCount(2, $client->fresh()->account_audit_trail);
    }

    public function test_rejection_preserves_live_details_and_allows_a_new_request(): void
    {
        $client = User::factory()->approved()->create(['contact_number' => '09123456789', 'cooperative_name' => 'Test Transport Cooperative']);
        $this->actingAs($client)->postJson('/api/client/account/change-request', $this->payload($client, ['contact_number' => '09999999999']))->assertCreated();
        $id = $client->fresh()->account_change['id'];
        $this->postJson('/api/client/account/change-request', $this->payload($client, ['contact_number' => '09888888888']))->assertConflict();
        $this->actingAs(User::factory()->admin()->create())->patchJson('/api/admin/accounts/'.$client->id.'/change-request', [
            'request_id' => $id, 'decision' => 'rejected', 'reason' => 'Please confirm the contact number.',
        ])->assertOk();
        $this->assertSame('09123456789', $client->fresh()->contact_number);
        $this->assertSame('rejected', $client->fresh()->account_change['status']);
        $this->assertSame('account_change_rejected', $client->fresh()->account_audit_trail[1]['action']);
        $this->actingAs($client->fresh())->postJson('/api/client/account/change-request', $this->payload($client, ['contact_number' => '09888888888']))->assertCreated();
        $this->assertCount(3, $client->fresh()->account_audit_trail);
        $this->assertNotSame($id, $client->fresh()->account_change['id']);
    }

    public function test_validation_requires_password_real_changes_and_liaison_evidence(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create(['contact_number' => '09123456789', 'cooperative_name' => 'Test Transport Cooperative']);
        $this->actingAs($client);
        foreach ([['current_password' => 'wrong'], ['reason' => ''], ['name' => 'New Liaison'], ['email' => 'invalid'], ['contact_number' => 'invalid']] as $invalid) {
            $this->postJson('/api/client/account/change-request', $this->payload($client, $invalid))->assertUnprocessable()->assertJsonValidationErrors(match (array_key_first($invalid)) {
                'name' => 'documents', default => array_key_first($invalid)
            });
        }
        $this->postJson('/api/client/account/change-request', $this->payload($client))->assertUnprocessable();
        $this->postJson('/api/client/account/change-request', $this->payload($client, ['representative_id' => UploadedFile::fake()->create('bad.txt', 1, 'text/plain')]))->assertUnprocessable();
        $this->postJson('/api/client/account/change-request', $this->payload($client, ['representative_id' => UploadedFile::fake()->create('large.pdf', 5121, 'application/pdf')]))->assertUnprocessable();
        $this->assertNull($client->fresh()->account_change);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_document_only_request_is_supported_and_other_users_cannot_view_or_approve_it(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create(['contact_number' => '09123456789', 'cooperative_name' => 'Test Transport Cooperative']);
        $this->postJson('/api/client/account/change-request', $this->payload($client))->assertUnauthorized();
        $this->actingAs($client)->postJson('/api/client/account/change-request', $this->payload($client, [
            'board_resolution' => UploadedFile::fake()->image('board.png'),
        ]))->assertCreated();
        $change = $client->fresh()->account_change;
        $review = ['request_id' => $change['id'], 'decision' => 'approved', 'reason' => 'Verified'];
        $this->patchJson('/api/admin/accounts/'.$client->id.'/change-request', $review)->assertForbidden();
        $this->actingAs(User::factory()->approved()->create())->get($change['documents'][0]['url'])->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'evaluator', 'status' => 'approved']))->patchJson('/api/admin/accounts/'.$client->id.'/change-request', $review)->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->postJson('/api/client/account/change-request', $this->payload($client))->assertForbidden();
        $this->patchJson('/api/admin/accounts/'.$client->id.'/change-request', [...$review, 'reason' => ''])->assertUnprocessable();
        $this->patchJson('/api/admin/accounts/'.$client->id.'/change-request', [...$review, 'request_id' => (string) Str::uuid()])->assertConflict();
    }

    public function test_approval_rechecks_email_uniqueness_and_account_status(): void
    {
        $client = User::factory()->approved()->create(['contact_number' => '09123456789', 'cooperative_name' => 'Test Transport Cooperative']);
        $this->actingAs($client)->postJson('/api/client/account/change-request', $this->payload($client, ['email' => 'claimed@example.com']))->assertCreated();
        User::factory()->create(['email' => 'claimed@example.com']);
        $id = $client->fresh()->account_change['id'];
        $payload = ['request_id' => $id, 'decision' => 'approved', 'reason' => 'Verified'];
        $this->actingAs(User::factory()->admin()->create())->patchJson('/api/admin/accounts/'.$client->id.'/change-request', $payload)->assertUnprocessable();
        $this->assertSame($client->email, $client->fresh()->email);
        $this->assertSame('pending', $client->fresh()->account_change['status']);
        $client->status = 'revision';
        $client->save();
        $this->patchJson('/api/admin/accounts/'.$client->id.'/change-request', $payload)->assertUnprocessable();
        $this->assertCount(1, $client->fresh()->account_audit_trail);
    }

    public function test_failed_submission_rolls_back_audit_and_removes_new_uploads(): void
    {
        Storage::fake('local');
        $client = User::factory()->approved()->create(['contact_number' => '09123456789', 'cooperative_name' => 'Test Transport Cooperative']);
        User::saving(function (User $user) use ($client): void {
            if ($user->id === $client->id && $user->isDirty('cooperative_account_change')) {
                throw new \RuntimeException('Simulated failure.');
            }
        });
        try {
            $this->actingAs($client)->postJson('/api/client/account/change-request', $this->payload($client, [
                'representative_id' => UploadedFile::fake()->image('new.png'),
            ]))->assertStatus(500);
            $this->assertNull($client->fresh()->account_change);
            $this->assertNull($client->fresh()->account_audit_trail);
            $this->assertSame([], Storage::disk('local')->allFiles());
        } finally {
            User::flushEventListeners();
        }
    }

    public function test_failed_approval_rolls_back_changes_and_history_together(): void
    {
        $client = User::factory()->approved()->create(['contact_number' => '09123456789', 'cooperative_name' => 'Test Transport Cooperative']);
        $this->actingAs($client)->postJson('/api/client/account/change-request', $this->payload($client, ['contact_number' => '09999999999']))->assertCreated();
        $id = $client->fresh()->account_change['id'];
        $admin = User::factory()->admin()->create();
        User::saving(function (User $user) use ($client): void {
            if ($user->id === $client->id && $user->isDirty('cooperative_account_change')) {
                throw new \RuntimeException('Simulated failure.');
            }
        });
        try {
            $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$client->id.'/change-request', [
                'request_id' => $id, 'decision' => 'approved', 'reason' => 'Verified',
            ])->assertStatus(500);
            $this->assertSame('09123456789', $client->fresh()->contact_number);
            $this->assertSame('pending', $client->fresh()->account_change['status']);
            $this->assertCount(1, $client->fresh()->account_audit_trail);
        } finally {
            User::flushEventListeners();
        }
    }
}
