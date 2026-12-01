<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class InspectionBookingTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-04 08:00:00', 'UTC'));
        Storage::fake('local');
        DB::table('franchise_routes')->where('code', 'B1')->update(['status' => 'inactive']);
    }

    private function payload(string $purpose = 'franchise'): array
    {
        $documents = [];
        foreach (config('inspection.purposes.'.$purpose.'.documents') as $key => $label) {
            $documents[$key] = UploadedFile::fake()->createWithContent($key.'.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n%%EOF");
        }

        return ['submission_key' => (string) Str::uuid(), 'purpose' => $purpose, 'unit_type' => $purpose === 'pedicab' ? 'pedicab' : 'tricycle', 'route_code' => $purpose === 'pedicab' ? 'Barangay operating area' : 'B1', 'requesting_party' => 'Test Requester', 'body_number' => 'BODY123', 'address' => 'Test address, Butuan City', 'driver_name' => 'Test Driver', 'contact_number' => '09123456789', 'plate_number' => 'TEST123', 'engine_number' => 'ENGINE1', 'chassis_number' => 'CHASSIS1', 'requested_date' => '2026-11-05', 'appointment_time' => '09:00', 'consent' => '1', 'documents' => $documents];
    }

    private function book(array $data): TestResponse
    {
        return $this->post('/api/inspection/bookings', $data, ['Accept' => 'application/json']);
    }

    public function test_booking_is_saved_with_private_documents_and_slot_is_reserved(): void
    {
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        $data = $this->payload();
        $response = $this->book($data)->assertCreated()->assertJsonPath('booking.status', 'confirmed')->assertJsonPath('booking.unit_type', 'tricycle')->assertJsonPath('booking.unit_type_label', 'Tricycle')->assertJsonPath('booking.appointment_time', '09:00')->assertJsonCount(2, 'booking.documents');
        $this->assertStringNotContainsString('inspection-documents/', $response->getContent());
        $this->assertDatabaseHas('inspection_bookings', ['consent_version' => 'inspection-booking-v2', 'route_name' => DB::table('franchise_routes')->where('code', 'B1')->value('name')]);
        $this->get($response->json('booking.documents.0.url'))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename=orcr.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $slots = $this->getJson('/api/inspection/availability?date=2026-11-05')->assertOk()->json('slots');
        $this->assertFalse(collect($slots)->firstWhere('time', '09:00')['available']);
        $this->book($data)->assertCreated()->assertJsonPath('booking.reference', $response->json('booking.reference'));
        $this->assertDatabaseCount('inspection_bookings', 1);
        $this->book([...$this->payload(), 'submission_key' => (string) Str::uuid()])->assertConflict();
    }

    public function test_purpose_controls_requirements_and_route_eligibility(): void
    {
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        $this->getJson('/api/inspection/options')->assertOk()->assertJsonCount(5, 'purposes')->assertJsonPath('purposes.mtop_new.documents.franchise', 'Franchise')->assertJsonPath('purposes.mtop_renewal.documents.existing_mtop', 'Existing MTOP');
        DB::table('franchise_routes')->where('code', 'B1')->update(['status' => 'inactive']);
        $this->book($this->payload('mtop_new'))->assertUnprocessable();
        $missing = $this->payload('mtop_renewal');
        unset($missing['documents']['existing_mtop']);
        $this->book($missing)->assertUnprocessable()->assertJsonValidationErrors('documents.existing_mtop');
        $this->book([...$this->payload('franchise'), 'route_code' => 'B2'])->assertUnprocessable();
        $this->book($this->payload('franchise'))->assertCreated();
        $this->book([...$this->payload('special_permit'), 'appointment_time' => '09:30'])->assertCreated();
        $this->book([...$this->payload('pedicab'), 'appointment_time' => '10:00', 'plate_number' => null, 'engine_number' => null, 'chassis_number' => null])->assertCreated()->assertJsonCount(0, 'booking.documents');
        $this->assertDatabaseCount('inspection_bookings', 3);
    }

    public function test_dates_times_consent_and_uploads_are_validated(): void
    {
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        foreach ([['consent' => '0'], ['requested_date' => '2026-11-03'], ['requested_date' => '2026-11-07'], ['appointment_time' => '16:30'], ['route_code' => 'NO-ROUTE'], ['documents' => []]] as $invalid) {
            $this->book([...$this->payload(), ...$invalid])->assertUnprocessable();
        }
        $this->book([...$this->payload(), 'documents' => ['orcr' => UploadedFile::fake()->create('script.html', 1, 'text/html')]])->assertUnprocessable();
        $this->book([...$this->payload(), 'documents' => ['orcr' => UploadedFile::fake()->create('large.pdf', 5121, 'application/pdf')]])->assertUnprocessable();
        $this->assertDatabaseCount('inspection_bookings', 0);
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $slots = $this->getJson('/api/inspection/availability?date=2026-11-07')->assertOk()->json('slots');
        $this->assertTrue(collect($slots)->every(fn (array $slot): bool => ! $slot['available']));
    }

    public function test_bookings_and_documents_are_visible_only_to_owner_or_administrator(): void
    {
        $this->getJson('/api/inspection/options')->assertUnauthorized();
        $this->getJson('/api/inspection/bookings')->assertUnauthorized();
        $this->book($this->payload())->assertUnauthorized();
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        $booking = $this->book($this->payload())->assertCreated()->json('booking');
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        $this->getJson('/api/inspection/bookings')->assertOk()->assertJsonCount(0, 'bookings');
        $this->get($booking['documents'][0]['url'])->assertNotFound();
        $this->patchJson('/api/admin/inspection/bookings/'.$booking['reference'], ['status' => 'cancelled'])->assertForbidden();
        $this->actingAs(User::factory()->admin()->create());
        $this->getJson('/api/inspection/bookings')->assertOk()->assertJsonCount(1, 'bookings');
        $this->get($booking['documents'][0]['url'])->assertOk();
    }

    public function test_admin_confirmation_and_cancellation_update_client_history_and_release_slots(): void
    {
        $client = User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']);
        $this->actingAs($client);
        $booking = $this->book($this->payload())->assertCreated()->json('booking');
        $this->actingAs(User::factory()->admin()->create());
        $path = '/api/admin/inspection/bookings/'.$booking['reference'];
        $this->patchJson($path, ['status' => 'requested', 'appointment_time' => '09:00'])->assertOk();
        $this->patchJson($path, ['status' => 'completed'])->assertUnprocessable();
        $this->patchJson($path, ['status' => 'confirmed', 'appointment_time' => '09:00', 'review_notes' => 'Bring original documents.'])->assertOk()->assertJsonPath('booking.status', 'confirmed');
        $this->actingAs($client)->getJson('/api/inspection/bookings')->assertJsonPath('bookings.0.review_notes', 'Bring original documents.');
        $this->actingAs(User::factory()->admin()->create())->patchJson($path, ['status' => 'cancelled'])->assertOk();
        $this->actingAs($client);
        $this->book($this->payload())->assertCreated();
        $this->assertDatabaseCount('inspection_bookings', 2);
    }

    public function test_holidays_and_pending_accounts_cannot_reserve_appointments(): void
    {
        $this->actingAs(User::factory()->create());
        $this->book($this->payload())->assertForbidden();
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        config(['inspection.closed_dates' => ['2026-11-05']]);
        $this->book($this->payload())->assertUnprocessable();
        $this->assertDatabaseCount('inspection_bookings', 0);
    }

    public function test_half_load_days_have_half_the_available_slots_and_are_enforced_when_booking(): void
    {
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        foreach (['2026-11-06' => 7, '2026-11-09' => 7, '2026-11-10' => 14] as $date => $count) {
            $slots = $this->getJson('/api/inspection/availability?date='.$date)->assertOk()->json('slots');
            $this->assertCount($count, array_filter($slots, fn (array $slot): bool => $slot['available']));
        }
        $this->book([...$this->payload(), 'requested_date' => '2026-11-06', 'appointment_time' => '10:30'])->assertUnprocessable();
        $this->book([...$this->payload(), 'requested_date' => '2026-11-06', 'appointment_time' => '10:00'])->assertCreated()->assertJsonPath('booking.status', 'confirmed');
    }

    public function test_operator_and_email_come_from_the_account_and_new_details_are_required(): void
    {
        $user = User::factory()->approved()->create(['cooperative_name' => 'Actual Cooperative', 'email' => 'operator@example.test']);
        $this->actingAs($user);
        foreach (['address', 'body_number'] as $field) {
            $data = $this->payload();
            unset($data[$field]);
            $this->book($data)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $response = $this->book([...$this->payload(), 'operator' => 'Spoofed Operator', 'contact_email' => 'wrong@example.test'])->assertCreated()->assertJsonPath('booking.operator', 'Actual Cooperative')->assertJsonPath('booking.contact_email', 'operator@example.test')->assertJsonPath('booking.body_number', 'BODY123')->assertJsonPath('booking.address', 'Test address, Butuan City');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{8}$/', $response->json('booking.confirmation_code'));
    }

    public function test_approved_for_inspection_can_be_saved_without_a_result(): void
    {
        $client = User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']);
        $this->actingAs($client);
        $booking = $this->book($this->payload())->assertCreated()->json('booking');
        $path = '/api/admin/inspection/bookings/'.$booking['reference'];
        $this->patchJson($path, ['status' => 'inspected', 'inspection_result' => 'pass'])->assertForbidden();
        $this->actingAs(User::factory()->admin()->create());
        $this->patchJson($path, ['status' => 'confirmed', 'appointment_time' => '10:00'])->assertOk();
        $this->patchJson($path, ['status' => 'inspected'])->assertOk()->assertJsonPath('booking.status', 'inspected')->assertJsonPath('booking.inspection_result', null);
        $this->assertDatabaseHas('inspection_bookings', ['reference' => $booking['reference'], 'status' => 'inspected', 'inspection_result' => null]);
        $this->patchJson($path, ['status' => 'inspected', 'inspection_result' => 'unknown'])->assertUnprocessable();
        $this->actingAs($client)->getJson('/api/inspection/bookings')->assertOk()->assertJsonPath('bookings.0.inspection_result', null);
    }

    public function test_forfeiting_clears_inspection_result_and_releases_the_reserved_slot(): void
    {
        $client = User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']);
        $this->actingAs($client);
        $booking = $this->book($this->payload())->assertCreated()->json('booking');
        $this->actingAs(User::factory()->admin()->create());
        $path = '/api/admin/inspection/bookings/'.$booking['reference'];
        $this->patchJson($path, ['status' => 'inspected'])->assertOk();
        $this->patchJson($path, ['status' => 'forfeited', 'inspection_result' => 'pass'])->assertOk()->assertJsonPath('booking.status', 'forfeited')->assertJsonPath('booking.inspection_result', null);
        $this->patchJson($path, ['status' => 'inspected', 'inspection_result' => 'fail'])->assertUnprocessable();
        $this->actingAs($client);
        $slots = $this->getJson('/api/inspection/availability?date=2026-11-05')->assertOk()->json('slots');
        $this->assertTrue(collect($slots)->firstWhere('time', '09:00')['available']);
        $this->book($this->payload())->assertCreated();
    }

    public function test_inspection_documents_preview_images_inline_and_reject_unsafe_stored_content(): void
    {
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        $data = $this->payload();
        $data['documents']['orcr'] = UploadedFile::fake()->image('orcr.png');
        $booking = $this->book($data)->assertCreated()->json('booking');
        $url = $booking['documents'][0]['url'];
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Content-Disposition', 'inline; filename=orcr.png');
        $documents = json_decode(DB::table('inspection_bookings')->value('documents'), true);
        Storage::disk('local')->put($documents['orcr']['path'], '<html><script>alert(1)</script></html>');
        $this->getJson($url)->assertStatus(415);
    }

    public function test_inspection_officer_can_review_all_bookings_but_cannot_access_other_modules(): void
    {
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        $booking = $this->book($this->payload())->assertCreated()->json('booking');
        $officer = User::factory()->approved()->create(['role' => 'inspector']);
        $this->actingAs($officer)->getJson('/api/inspection/bookings')->assertOk()->assertJsonCount(1, 'bookings');
        $this->get($booking['documents'][0]['url'])->assertOk();
        $path = '/api/admin/inspection/bookings/'.$booking['reference'];
        $this->patchJson($path, ['status' => 'inspected'])->assertOk();
        $this->post($path, ['_method' => 'PATCH', 'status' => 'inspected', 'inspection_result' => 'pass', 'certificate' => UploadedFile::fake()->createWithContent('cor.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('booking.inspection_result', 'pass');
        foreach (['/api/admin/users', '/api/admin/accounts', '/api/admin/complaints', '/api/admin/gis/routes', '/api/admin/planning/scenarios', '/api/franchise/applications', '/api/franchise/routes'] as $path) {
            $this->getJson($path)->assertForbidden();
        }
        $this->patchJson('/api/admin/applications/999', ['status' => 'approved'])->assertNotFound();
        $this->postJson('/api/admin/transport-routes/B1/units', [])->assertForbidden();
        $this->actingAs(User::factory()->approved()->create(['role' => 'evaluator']))->getJson('/api/inspection/bookings')->assertForbidden();
        $this->patchJson('/api/admin/inspection/bookings/'.$booking['reference'], ['status' => 'inspected', 'inspection_result' => 'pass'])->assertForbidden();
    }

    public function test_inspection_requires_and_saves_all_supported_unit_types(): void
    {
        $client = User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']);
        $this->actingAs($client);
        $this->getJson('/api/inspection/options')->assertOk()->assertJsonCount(5, 'unit_types')
            ->assertJsonPath('unit_types.modern_fuel', 'Modern - Fuel-based')->assertJsonPath('unit_types.modern_electric_vehicle', 'Modern - Electric Vehicle')->assertJsonPath('unit_types.electric_vehicle', 'Electric Vehicle');
        $data = $this->payload();
        unset($data['unit_type']);
        $this->book($data)->assertUnprocessable()->assertJsonValidationErrors('unit_type');
        $this->book([...$data, 'unit_type' => 'unsupported'])->assertUnprocessable()->assertJsonValidationErrors('unit_type');
        foreach (['modern_fuel' => 'Modern - Fuel-based', 'modern_electric_vehicle' => 'Modern - Electric Vehicle', 'tricycle' => 'Tricycle', 'electric_vehicle' => 'Electric Vehicle', 'pedicab' => 'Pedicab'] as $type => $label) {
            $this->book([...$this->payload(), 'unit_type' => $type])->assertCreated()->assertJsonPath('booking.unit_type', $type)->assertJsonPath('booking.unit_type_label', $label);
            DB::table('inspection_bookings')->where('user_id', $client->id)->update(['status' => 'cancelled']);
        }
        $this->actingAs(User::factory()->approved()->create(['role' => 'inspector']))->getJson('/api/inspection/bookings')->assertOk()
            ->assertJsonPath('bookings.0.unit_type', 'pedicab')->assertJsonPath('bookings.0.unit_type_label', 'Pedicab');
    }

    public function test_older_bookings_without_a_unit_type_remain_readable(): void
    {
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        $booking = $this->book($this->payload())->assertCreated()->json('booking');
        DB::table('inspection_bookings')->where('reference', $booking['reference'])->update(['unit_type' => null]);
        $this->getJson('/api/inspection/bookings')->assertOk()->assertJsonPath('bookings.0.unit_type_label', 'Not recorded');
        DB::table('inspection_bookings')->where('reference', $booking['reference'])->update(['unit_type' => 'modern']);
        $this->getJson('/api/inspection/bookings')->assertOk()->assertJsonPath('bookings.0.unit_type_label', 'Modern');
    }

    public function test_pedicab_purpose_automatically_uses_pedicab_unit_type(): void
    {
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        $data = $this->payload('pedicab');
        unset($data['unit_type']);
        $this->book($data)->assertCreated()->assertJsonPath('booking.unit_type', 'pedicab')->assertJsonPath('booking.unit_type_label', 'Pedicab');
        $this->book([...$this->payload('pedicab'), 'unit_type' => 'modern_fuel', 'appointment_time' => '09:30'])->assertCreated()->assertJsonPath('booking.unit_type', 'pedicab');
    }

    public function test_passed_inspection_keeps_completion_time_and_cannot_be_reopened(): void
    {
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        $booking = $this->book($this->payload())->assertCreated()->json('booking');
        $this->actingAs(User::factory()->admin()->create());
        $path = '/api/admin/inspection/bookings/'.$booking['reference'];
        $this->travel(1)->hours();
        $this->patchJson($path, ['status' => 'inspected'])->assertOk();
        $completed = $this->post($path, ['_method' => 'PATCH', 'status' => 'inspected', 'inspection_result' => 'pass', 'certificate' => UploadedFile::fake()->createWithContent('cor.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])->assertOk()->json('booking.completed_at');
        $this->assertNotNull($completed);
        $this->travel(1)->hours();
        $this->patchJson($path, ['status' => 'inspected', 'inspection_result' => 'pass', 'review_notes' => 'Notes updated.'])->assertOk()->assertJsonPath('booking.completed_at', $completed);
        $this->patchJson($path, ['status' => 'confirmed', 'appointment_time' => '09:00'])->assertUnprocessable();
        $this->assertDatabaseHas('inspection_bookings', ['reference' => $booking['reference'], 'inspection_result' => 'pass']);
    }

    public function test_franchise_inspection_requires_orcr_and_dep_id_and_staff_can_preview_both(): void
    {
        $this->actingAs(User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']));
        $this->getJson('/api/inspection/options')->assertOk()->assertJsonPath('purposes.franchise.documents.dep_id', 'Driver Education Program I.D. (DEP I.D.)');
        $data = $this->payload();
        unset($data['documents']['dep_id']);
        $this->book($data)->assertUnprocessable()->assertJsonValidationErrors('documents.dep_id');
        $booking = $this->book($this->payload())->assertCreated()->assertJsonCount(2, 'booking.documents')->json('booking');
        $document = collect($booking['documents'])->firstWhere('key', 'dep_id');
        $this->get($document['url'])->assertOk();
        $this->actingAs(User::factory()->approved()->create(['role' => 'inspector']))->get($document['url'])->assertOk();
        $this->actingAs(User::factory()->approved()->create())->getJson($document['url'])->assertNotFound();
    }
}
