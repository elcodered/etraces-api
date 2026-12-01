<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountApprovalAuditTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_decisions_keep_the_complete_history_with_actor_statuses_and_reasons(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create([
            'board_resolution_path' => 'board.pdf', 'representative_id_path' => 'id.pdf', 'cooperative_document_path' => 'coop.pdf',
        ]);
        $path = '/api/admin/accounts/'.$client->id;
        $this->actingAs($admin);
        foreach ([['in_review', 'Checking documents.'], ['revision', 'Replace the blurred ID.'], ['rejected', 'Invalid registration.'], ['pending', 'New evidence received.'], ['approved', 'All documents verified.']] as [$status, $reason]) {
            $this->patchJson($path, ['status' => $status, 'review_notes' => $reason])->assertOk();
        }
        $trail = $client->fresh()->account_audit_trail;
        $this->assertCount(5, $trail);
        $this->assertSame(['reviewed', 'corrections_requested', 'rejected', 'reopened', 'approved'], array_column($trail, 'action'));
        $this->assertSame(['pending', 'in_review', 'revision', 'rejected', 'pending'], array_column($trail, 'previous_status'));
        $this->assertSame($admin->id, $trail[4]['actor_id']);
        $this->assertSame($admin->name, $trail[4]['actor']);
        $this->assertSame('All documents verified.', $trail[4]['reason']);
        $this->assertNotEmpty($trail[4]['at']);
        $this->getJson('/api/admin/accounts')->assertOk()->assertJsonCount(5, 'users.0.account_audit_trail');
        $this->patchJson($path, ['status' => 'pending'])->assertUnprocessable()->assertJsonValidationErrors('review_notes');
        $this->assertSame('approved', $client->fresh()->status);
        $this->assertCount(5, $client->fresh()->account_audit_trail);
    }

    public function test_document_reviews_persist_and_replacements_reset_review_and_return_to_pending(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('old-id.pdf', 'original');
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create(['representative_id_path' => 'old-id.pdf']);
        $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$client->id.'/documents/representative_id', ['reviewed' => true])->assertOk();
        $this->getJson('/api/admin/accounts')->assertJsonPath('users.0.documents.1.reviewed', true);
        $this->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'revision', 'review_notes' => 'Replace the ID.'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/registration/documents', [
            'login' => $client->email, 'password' => 'password', 'reason' => 'Attached a clearer ID.',
            'representative_id' => UploadedFile::fake()->image('clear-id.png'),
            'status' => 'approved', 'account_audit_trail' => [],
        ])->assertOk()->assertJsonPath('account_review.status', 'pending');
        $fresh = $client->fresh();
        $this->assertFalse($fresh->account_document_reviews['representative_id']);
        $this->assertSame('document_replaced', $fresh->account_audit_trail[2]['action']);
        $this->assertSame('revision', $fresh->account_audit_trail[2]['previous_status']);
        $this->assertSame($client->id, $fresh->account_audit_trail[2]['actor_id']);
        $this->assertSame('Replace the ID.', $fresh->review_notes);
        Storage::disk('local')->assertExists(['old-id.pdf', $fresh->representative_id_path]);
        $this->assertGuest();
        $this->postJson('/api/auth/login', ['email' => $client->email, 'password' => 'password'])->assertForbidden()
            ->assertJsonPath('account_review.review_notes', 'Replace the ID.')->assertJsonCount(3, 'account_review.account_audit_trail')
            ->assertJsonMissingPath('account_review.representative_id_path');
        $this->postJson('/api/auth/login', ['email' => $client->email, 'password' => 'incorrect'])->assertUnprocessable()->assertJsonMissingPath('account_review');
    }

    public function test_replacements_require_correct_credentials_revision_status_and_a_file(): void
    {
        Storage::fake('local');
        $client = User::factory()->create(['status' => 'revision']);
        $payload = ['login' => $client->email, 'password' => 'wrong', 'reason' => 'Clearer copy.', 'representative_id' => UploadedFile::fake()->image('id.png')];
        $this->postJson('/api/auth/registration/documents', $payload)->assertUnprocessable();
        $payload['password'] = 'password';
        $this->postJson('/api/auth/registration/documents', array_diff_key($payload, ['representative_id' => true]))->assertUnprocessable();
        $client->status = 'approved';
        $client->save();
        $this->postJson('/api/auth/registration/documents', $payload)->assertForbidden();
        $this->assertNull($client->fresh()->account_audit_trail);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a_failed_save_rolls_back_the_decision_and_history_together(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create();
        User::saving(function (User $user) use ($client): void {
            if ($user->id === $client->id && $user->isDirty('account_audit_trail')) {
                throw new \RuntimeException('Simulated persistence failure.');
            }
        });
        try {
            $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'revision', 'review_notes' => 'Clearer ID needed.'])->assertStatus(500);
            $this->assertSame('pending', $client->fresh()->status);
            $this->assertNull($client->fresh()->account_audit_trail);
            $this->assertNull($client->fresh()->reviewed_at);
        } finally {
            User::flushEventListeners();
        }
    }

    public function test_failed_replacement_cleans_up_new_files_and_preserves_previous_requirements(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('old-id.pdf', 'original');
        $client = User::factory()->create(['status' => 'revision', 'review_notes' => 'Replace the ID.', 'representative_id_path' => 'old-id.pdf']);
        User::saving(function (User $user) use ($client): void {
            if ($user->id === $client->id && $user->isDirty('account_audit_trail')) {
                throw new \RuntimeException('Simulated persistence failure.');
            }
        });
        try {
            $this->postJson('/api/auth/registration/documents', [
                'login' => $client->email, 'password' => 'password', 'reason' => 'Clearer ID.',
                'representative_id' => UploadedFile::fake()->image('id.png'),
            ])->assertStatus(500);
            $this->assertSame('revision', $client->fresh()->status);
            $this->assertSame('old-id.pdf', $client->fresh()->representative_id_path);
            $this->assertNull($client->fresh()->account_audit_trail);
            $this->assertSame(['old-id.pdf'], Storage::disk('local')->allFiles());
        } finally {
            User::flushEventListeners();
        }
    }

    public function test_document_review_is_admin_only_and_cannot_review_missing_or_closed_documents(): void
    {
        $client = User::factory()->create();
        $path = '/api/admin/accounts/'.$client->id.'/documents/representative_id';
        $this->patchJson($path, ['reviewed' => true])->assertUnauthorized();
        $this->actingAs(User::factory()->approved()->create())->patchJson($path, ['reviewed' => true])->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->patchJson($path, ['reviewed' => true])->assertUnprocessable();
        $client->status = 'approved';
        $client->representative_id_path = 'id.pdf';
        $client->save();
        $this->patchJson($path, ['reviewed' => true])->assertUnprocessable();
        $this->assertNull($client->fresh()->account_audit_trail);
    }

    public function test_migration_preserves_the_known_legacy_review_without_inventing_previous_status(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->approved()->create(['reviewed_by' => $admin->id, 'reviewed_at' => now()->subDay(), 'review_notes' => 'Original verification.']);
        $migration = require database_path('migrations/2026_12_01_051931_add_account_audit_trail_to_users_table.php');
        $migration->down();
        $migration->up();
        $trail = $client->fresh()->account_audit_trail;
        $this->assertCount(1, $trail);
        $this->assertSame('legacy_review', $trail[0]['action']);
        $this->assertSame($admin->id, $trail[0]['actor_id']);
        $this->assertSame($admin->name, $trail[0]['actor']);
        $this->assertNull($trail[0]['previous_status']);
        $this->assertSame('approved', $trail[0]['new_status']);
        $this->assertSame('Original verification.', $trail[0]['reason']);
    }
}
