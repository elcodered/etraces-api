<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AccountAuthenticationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_registration_is_pending_stores_private_documents_and_ignores_privileged_fields(): void
    {
        Storage::fake('local');
        $response = $this->postJson('/api/auth/register', [
            'name' => 'Client Representative', 'email' => 'CLIENT@example.test',
            'password' => 'Client-pass-123', 'password_confirmation' => 'Client-pass-123',
            'cooperative_name' => 'Test Cooperative', 'registration_number' => 'REG-01', 'contact_number' => '09123456789',
            'board_resolution' => UploadedFile::fake()->create('board-resolution.pdf', 30, 'application/pdf'),
            'representative_id' => UploadedFile::fake()->image('identity.png'),
            'cooperative_document' => UploadedFile::fake()->create('registration.pdf', 30, 'application/pdf'),
            'role' => 'admin', 'status' => 'approved',
        ]);
        $response->assertCreated();
        $user = User::where('email', 'client@example.test')->firstOrFail();
        $this->assertSame('client', $user->role);
        $this->assertSame('pending', $user->status);
        $this->assertTrue(Hash::check('Client-pass-123', $user->password));
        Storage::disk('local')->assertExists([$user->board_resolution_path, $user->representative_id_path, $user->cooperative_document_path]);
        $this->assertGuest();
        $this->assertSame('registered', $user->account_audit_trail[0]['action']);
        $this->assertSame($user->id, $user->account_audit_trail[0]['actor_id']);
        $this->assertNull($user->account_audit_trail[0]['previous_status']);
        $this->assertSame('pending', $user->account_audit_trail[0]['new_status']);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'cooperative_name' => 'Test Cooperative']);
    }

    public function test_registration_stores_separate_names_and_exposes_them_in_the_account_api(): void
    {
        Storage::fake('local');
        foreach ([null, ' Santos '] as $index => $middleName) {
            $email = 'split-name-'.$index.'@example.test';
            $this->postJson('/api/auth/register', [
                'name' => 'Ignored full name',
                'first_name' => ' Maria Clara ', 'middle_name' => $middleName, 'last_name' => ' Dela Cruz ',
                'email' => $email,
                'password' => 'Client-pass-123', 'password_confirmation' => 'Client-pass-123',
                'cooperative_name' => 'Test Cooperative', 'contact_number' => '09123456789',
                'board_resolution' => UploadedFile::fake()->create('board.pdf', 30, 'application/pdf'),
                'representative_id' => UploadedFile::fake()->create('identity.pdf', 30, 'application/pdf'),
                'cooperative_document' => UploadedFile::fake()->create('registration.pdf', 30, 'application/pdf'),
            ])->assertCreated();

            $user = User::where('email', $email)->firstOrFail();
            $expectedName = $middleName === null ? 'Maria Clara Dela Cruz' : 'Maria Clara Santos Dela Cruz';
            $this->assertDatabaseHas('users', [
                'id' => $user->id, 'name' => $expectedName,
                'first_name' => 'Maria Clara', 'middle_name' => $middleName === null ? null : 'Santos', 'last_name' => 'Dela Cruz',
            ]);
            $user->status = 'approved';
            $user->save();
            $this->actingAs($user)->getJson('/api/client/account')->assertOk()
                ->assertJsonPath('user.name', $expectedName)
                ->assertJsonPath('user.first_name', 'Maria Clara')
                ->assertJsonPath('user.middle_name', $middleName === null ? null : 'Santos')
                ->assertJsonPath('user.last_name', 'Dela Cruz');
            auth()->forgetGuards();
        }
    }

    public function test_registration_accepts_separate_names_without_a_full_name(): void
    {
        Storage::fake('local');
        $this->postJson('/api/auth/register', [
            'first_name' => 'Juan', 'middle_name' => '', 'last_name' => 'Dela Cruz',
            'email' => 'juan@example.test',
            'password' => 'Client-pass-123', 'password_confirmation' => 'Client-pass-123',
            'cooperative_name' => 'Test Cooperative', 'contact_number' => '09123456789',
            'board_resolution' => UploadedFile::fake()->create('board.pdf', 30, 'application/pdf'),
            'representative_id' => UploadedFile::fake()->create('identity.pdf', 30, 'application/pdf'),
            'cooperative_document' => UploadedFile::fake()->create('registration.pdf', 30, 'application/pdf'),
        ])->assertCreated();
        $this->assertDatabaseHas('users', [
            'email' => 'juan@example.test', 'name' => 'Juan Dela Cruz',
            'first_name' => 'Juan', 'middle_name' => null, 'last_name' => 'Dela Cruz',
        ]);
    }

    public function test_registration_rejects_partial_and_overlong_separate_names(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        foreach ([
            [['name' => 'Legacy Name', 'first_name' => 'Juan'], ['last_name']],
            [['name' => 'Legacy Name', 'last_name' => 'Dela Cruz'], ['first_name']],
            [['name' => 'Legacy Name', 'middle_name' => 'Santos'], ['first_name', 'last_name']],
            [['first_name' => str_repeat('a', 81), 'middle_name' => str_repeat('b', 81), 'last_name' => str_repeat('c', 81)], ['first_name', 'middle_name', 'last_name']],
        ] as [$names, $errors]) {
            $this->postJson('/api/auth/register', $names)->assertUnprocessable()->assertJsonValidationErrors($errors);
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_registration_rejects_missing_fields_and_documents(): void
    {
        $this->postJson('/api/auth/register', [])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'password', 'cooperative_name', 'contact_number', 'board_resolution', 'representative_id', 'cooperative_document']);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_registration_rejects_duplicate_email_mismatched_password_and_invalid_files(): void
    {
        $user = User::factory()->create();
        $this->postJson('/api/auth/register', [
            'name' => 'Representative', 'email' => $user->email,
            'password' => 'Client-pass-123', 'password_confirmation' => 'different',
            'cooperative_name' => 'Cooperative', 'contact_number' => '09123456789',
            'representative_id' => UploadedFile::fake()->create('script.php', 1, 'application/x-php'),
            'cooperative_document' => UploadedFile::fake()->create('large.pdf', 5121, 'application/pdf'),
        ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'password', 'representative_id', 'cooperative_document']);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_approved_client_can_login_and_password_and_storage_paths_are_hidden(): void
    {
        $user = User::factory()->approved()->create(['representative_id_path' => 'private/id.pdf']);
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertOk()->assertJsonPath('user.role', 'client')->assertJsonMissingPath('user.password')->assertJsonMissingPath('user.representative_id_path');
        $this->assertAuthenticatedAs($user);
        $this->getJson('/api/client/account')->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_pending_client_cannot_login(): void
    {
        $user = User::factory()->create();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertForbidden();
        $this->assertGuest();
    }

    public function test_wrong_password_does_not_login(): void
    {
        $user = User::factory()->approved()->create();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong-password'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertGuest();
    }

    public function test_guests_cannot_access_account_or_administration(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized();
        $this->getJson('/api/admin/accounts')->assertUnauthorized();
    }

    public function test_clients_cannot_list_accounts_change_approval_or_download_documents(): void
    {
        $client = User::factory()->approved()->create();
        $other = User::factory()->create();
        $this->actingAs($client)->getJson('/api/admin/accounts')->assertForbidden();
        $this->patchJson('/api/admin/accounts/'.$other->id, ['status' => 'approved'])->assertForbidden();
        $this->getJson('/api/admin/accounts/'.$other->id.'/documents/representative_id')->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $other->id, 'status' => 'pending']);
    }

    public function test_admin_can_review_and_approve_a_client_with_documents(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create(['board_resolution_path' => 'account-verifications/board.pdf', 'representative_id_path' => 'account-verifications/id.pdf', 'cooperative_document_path' => 'account-verifications/registration.pdf']);
        $this->actingAs($admin)->getJson('/api/admin/accounts')->assertOk()->assertJsonCount(1, 'users')->assertJsonPath('users.0.id', $client->id)->assertJsonMissingPath('users.0.password');
        $this->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'approved', 'review_notes' => 'Checked documents.', 'role' => 'admin'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $client->id, 'role' => 'client', 'status' => 'approved', 'reviewed_by' => $admin->id, 'review_notes' => 'Checked documents.']);
        $this->assertNotNull($client->fresh()->reviewed_at);
        $this->getJson('/api/client/account')->assertForbidden();
    }

    public function test_admin_cannot_approve_missing_documents_or_reject_without_notes(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create();
        $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'approved'])->assertUnprocessable();
        $this->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'rejected'])->assertUnprocessable()->assertJsonValidationErrors('review_notes');
        $this->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'admin'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertDatabaseHas('users', ['id' => $client->id, 'status' => 'pending']);
    }

    public function test_admin_can_request_corrections_but_cannot_change_an_admin_account(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create();
        $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'revision', 'review_notes' => 'Please attach a clear ID.'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $client->id, 'status' => 'revision', 'review_notes' => 'Please attach a clear ID.']);
        $this->patchJson('/api/admin/accounts/'.$admin->id, ['status' => 'rejected', 'review_notes' => 'No'])->assertForbidden();
    }

    public function test_admin_can_save_in_review_status(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create();
        $this->actingAs($admin)->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'in_review'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $client->id, 'status' => 'in_review', 'reviewed_by' => $admin->id]);
    }

    public function test_document_preview_is_inline_and_requires_an_admin_and_a_valid_document_type(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('account-verifications/example.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF");
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create(['representative_id_path' => 'account-verifications/example.pdf']);
        $this->actingAs($admin)->getJson('/api/admin/accounts/'.$client->id.'/documents/representative_id')->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename=representative_id.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->getJson('/api/admin/accounts/'.$client->id.'/documents/password')->assertNotFound();
        $this->getJson('/api/admin/accounts/'.$client->id.'/documents/cooperative_document')->assertNotFound();
        Storage::disk('local')->assertExists('account-verifications/example.pdf');
    }

    public function test_uploaded_image_is_served_inline_with_its_image_type(): void
    {
        Storage::fake('local');
        $path = UploadedFile::fake()->image('identity.png')->store('account-verifications', 'local');
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create(['representative_id_path' => $path]);
        $this->actingAs($admin)->getJson('/api/admin/accounts/'.$client->id.'/documents/representative_id')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Disposition', 'inline; filename=representative_id.png');
        Storage::disk('local')->assertExists($path);
    }

    public function test_unsupported_stored_file_cannot_be_rendered_inline(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('account-verifications/unsafe.html', '<html><script>alert(1)</script></html>');
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create(['representative_id_path' => 'account-verifications/unsafe.html']);
        $this->actingAs($admin)->getJson('/api/admin/accounts/'.$client->id.'/documents/representative_id')->assertStatus(415);
        Storage::disk('local')->assertExists('account-verifications/unsafe.html');
    }

    public function test_logout_removes_access_to_protected_endpoints(): void
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user)->postJson('/api/auth/logout')->assertOk();
        $this->assertGuest();
        $this->getJson('/api/admin/accounts')->assertUnauthorized();
    }

    public function test_board_resolution_is_private_previewable_by_admin_and_required_for_approval(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('account-verifications/board.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF");
        $client = User::factory()->create(['representative_id_path' => 'account-verifications/id.pdf', 'cooperative_document_path' => 'account-verifications/registration.pdf']);
        $path = '/api/admin/accounts/'.$client->id.'/documents/board_resolution';
        $this->getJson($path)->assertUnauthorized();
        $this->actingAs($client)->getJson($path)->assertForbidden();
        $this->actingAs(User::factory()->pacd()->create())->getJson($path)->assertForbidden();
        $this->actingAs(User::factory()->admin()->create());
        $this->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'approved'])->assertUnprocessable();
        $client->board_resolution_path = 'account-verifications/board.pdf';
        $client->save();
        $this->getJson('/api/admin/accounts')->assertOk()->assertJsonPath('users.0.documents.0.key', 'board_resolution')
            ->assertJsonPath('users.0.documents.0.available', true)->assertJsonMissingPath('users.0.board_resolution_path');
        $this->getJson($path)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename=board_resolution.pdf');
        $this->patchJson('/api/admin/accounts/'.$client->id, ['status' => 'approved', 'review_notes' => 'Verified all registration documents.'])->assertOk()->assertJsonMissingPath('user.board_resolution_path');
    }

    public function test_registration_rejects_invalid_or_oversized_board_resolutions(): void
    {
        foreach ([UploadedFile::fake()->create('unsafe.html', 1, 'text/html'), UploadedFile::fake()->create('large.pdf', 5121, 'application/pdf')] as $document) {
            $this->postJson('/api/auth/register', ['board_resolution' => $document])->assertUnprocessable()->assertJsonValidationErrors('board_resolution');
        }
        $this->assertDatabaseCount('users', 0);
    }

    public function test_username_login_requires_correct_password_and_approved_status(): void
    {
        $user = User::factory()->approved()->create(['username' => 'inspection.officer', 'role' => 'inspector']);
        $this->postJson('/api/auth/login', ['login' => $user->username, 'password' => 'wrong-password'])->assertUnprocessable()->assertJsonValidationErrors('login');
        $this->assertGuest();
        $this->postJson('/api/auth/login', ['login' => 'missing.username', 'password' => 'password'])->assertUnprocessable()->assertJsonValidationErrors('login');
        $this->assertGuest();
        $user->status = 'pending';
        $user->save();
        $this->postJson('/api/auth/login', ['login' => $user->username, 'password' => 'password'])->assertForbidden();
        $this->assertGuest();
    }
}
