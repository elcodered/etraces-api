<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class InspectionOutcomeTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-04 08:00:00', 'UTC'));
        Storage::fake('local');
    }

    private function book(User $client): array
    {
        return $this->actingAs($client)->post('/api/inspection/bookings', [
            'submission_key' => (string) Str::uuid(), 'purpose' => 'pedicab', 'route_code' => 'Test area',
            'requesting_party' => 'Test Requester', 'body_number' => 'BODY1', 'address' => 'Butuan', 'driver_name' => 'Test Driver', 'contact_number' => '09123456789',
            'requested_date' => '2026-11-05', 'appointment_time' => '09:00', 'consent' => '1',
        ], ['Accept' => 'application/json'])->assertCreated()->json('booking');
    }

    public function test_pass_requires_cor_and_finishes_with_private_certificate_and_claim_notice(): void
    {
        $client = User::factory()->approved()->create(['cooperative_name' => 'Test Coop']);
        $booking = $this->book($client);
        $path = '/api/admin/inspection/bookings/'.$booking['reference'];
        $officer = User::factory()->approved()->create(['role' => 'inspector']);
        $this->actingAs($officer)->patchJson($path, ['status' => 'inspected', 'inspection_result' => 'pass'])->assertUnprocessable();
        $this->patchJson($path, ['status' => 'inspected'])->assertOk()->assertJsonPath('booking.completed_at', null);
        $slots = $this->actingAs($client)->getJson('/api/inspection/availability?date=2026-11-05')->assertOk()->json('slots');
        $this->assertFalse(collect($slots)->firstWhere('time', '09:00')['available']);
        $this->actingAs($officer)->patchJson($path, ['status' => 'inspected', 'inspection_result' => 'pass'])->assertUnprocessable();
        $this->post($path, ['_method' => 'PATCH', 'status' => 'inspected', 'inspection_result' => 'pass', 'certificate' => UploadedFile::fake()->create('cor.html', 1, 'text/html')], ['Accept' => 'application/json'])->assertUnprocessable();
        $response = $this->post($path, ['_method' => 'PATCH', 'status' => 'inspected', 'inspection_result' => 'pass', 'certificate' => UploadedFile::fake()->createWithContent('cor.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('booking.inspection_result', 'pass');
        $this->assertStringContainsString('claim your Certificate of Roadworthiness', $response->json('booking.outcome_message'));
        $this->assertStringNotContainsString('inspection-certificates/', $response->getContent());
        $url = $response->json('booking.certificate.url');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($client)->get($url)->assertOk();
        $this->getJson('/api/inspection/bookings')->assertOk()->assertJsonPath('bookings.0.certificate.name', 'cor.pdf');
        $this->actingAs(User::factory()->approved()->create())->getJson($url)->assertNotFound();
        $this->actingAs($officer)->patchJson($path, ['status' => 'forfeited'])->assertUnprocessable();
        $this->assertCount(1, Storage::disk('local')->allFiles('inspection-certificates'));
    }

    public function test_reinspection_checks_capacity_and_reuses_the_original_unit_documents(): void
    {
        $client = User::factory()->approved()->create(['cooperative_name' => 'Test Coop']);
        $booking = $this->book($client);
        Storage::disk('local')->put('inspection-documents/original.pdf', "%PDF-1.4\n%%EOF");
        DB::table('inspection_bookings')->where('reference', $booking['reference'])->update(['documents' => json_encode(['orcr' => ['path' => 'inspection-documents/original.pdf', 'name' => 'original.pdf']])]);
        $other = User::factory()->approved()->create(['cooperative_name' => 'Other Coop']);
        $this->actingAs($other)->post('/api/inspection/bookings', [
            'submission_key' => (string) Str::uuid(), 'purpose' => 'pedicab', 'route_code' => 'Other area',
            'requesting_party' => 'Other', 'body_number' => 'BODY2', 'address' => 'Butuan', 'driver_name' => 'Driver', 'contact_number' => '09123456789',
            'requested_date' => '2026-11-06', 'appointment_time' => '10:00', 'consent' => '1',
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->actingAs(User::factory()->approved()->create(['role' => 'inspector']));
        $path = '/api/admin/inspection/bookings/'.$booking['reference'];
        $this->patchJson($path, ['status' => 'inspected'])->assertOk();
        $this->patchJson($path, ['status' => 'inspected', 'inspection_result' => 'fail'])->assertOk();
        $this->actingAs($client);
        $rebook = '/api/inspection/bookings/'.$booking['reference'].'/reinspection';
        $data = ['requested_date' => '2026-11-06', 'appointment_time' => '10:00', 'consent' => true];
        $this->postJson($rebook, $data)->assertConflict();
        $next = $this->postJson($rebook, [...$data, 'appointment_time' => '11:00'])->assertOk()->json('booking');
        $this->assertSame($booking['body_number'], $next['body_number']);
        $this->assertSame($booking['confirmation_code'], $next['confirmation_code']);
        $this->assertSame($booking['reference'], $next['reference']);
        $this->assertDatabaseCount('inspection_bookings', 2);
        $this->get($next['documents'][0]['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->actingAs($other)->getJson($next['documents'][0]['url'])->assertNotFound();
    }

    public function test_reinspection_requires_new_schedule_approval_and_can_then_pass_with_cor(): void
    {
        $client = User::factory()->approved()->create(['cooperative_name' => 'Test Coop']);
        $original = $this->book($client);
        $submissionKey = DB::table('inspection_bookings')->where('id', $original['id'])->value('submission_key');
        $officer = User::factory()->approved()->create(['role' => 'inspector']);
        $path = '/api/admin/inspection/bookings/'.$original['reference'];
        $this->actingAs($officer)->patchJson($path, ['status' => 'inspected'])->assertOk();
        $this->patchJson($path, ['status' => 'inspected', 'inspection_result' => 'fail'])->assertOk();
        $rebook = '/api/inspection/bookings/'.$original['reference'].'/reinspection';
        $data = ['requested_date' => '2026-11-06', 'appointment_time' => '10:00', 'consent' => true];
        $this->postJson($rebook, $data)->assertForbidden();
        $this->actingAs(User::factory()->approved()->create())->postJson($rebook, $data)->assertNotFound();
        $this->actingAs($client)->postJson($rebook, [...$data, 'requested_date' => '2026-11-07'])->assertUnprocessable();
        $this->postJson($rebook, [...$data, 'consent' => false])->assertUnprocessable();
        $next = $this->postJson($rebook, $data)->assertOk()->assertJsonPath('booking.status', 'requested')->assertJsonPath('booking.inspection_result', null)->assertJsonPath('booking.certificate', null)->assertJsonPath('booking.completed_at', null)->json('booking');
        $this->postJson($rebook, $data)->assertOk()->assertJsonPath('booking.reference', $next['reference']);
        $this->assertDatabaseCount('inspection_bookings', 1);
        $this->assertSame($original['id'], $next['id']);
        $this->assertSame($original['reference'], $next['reference']);
        $this->assertSame($original['confirmation_code'], $next['confirmation_code']);
        $this->assertSame($original['created_at'], $next['created_at']);
        $this->assertSame($submissionKey, DB::table('inspection_bookings')->where('id', $original['id'])->value('submission_key'));
        $this->getJson('/api/inspection/bookings')->assertOk()->assertJsonCount(1, 'bookings')->assertJsonCount(1, 'bookings.0.reinspection_history')->assertJsonPath('bookings.0.reinspection_history.0.inspection_result', 'fail');
        $nextPath = '/api/admin/inspection/bookings/'.$next['reference'];
        $this->actingAs($officer)->patchJson($nextPath, ['status' => 'inspected', 'inspection_result' => 'pass'])->assertUnprocessable();
        $this->patchJson($nextPath, ['status' => 'confirmed', 'appointment_time' => '10:00'])->assertOk();
        $this->patchJson($nextPath, ['status' => 'inspected'])->assertOk();
        $this->patchJson($nextPath, ['status' => 'inspected', 'inspection_result' => 'pass'])->assertUnprocessable();
        $this->post($nextPath, ['_method' => 'PATCH', 'status' => 'inspected', 'inspection_result' => 'pass', 'certificate' => UploadedFile::fake()->createWithContent('reinspection-cor.pdf', "%PDF-1.4\n%%EOF")], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('booking.inspection_result', 'pass');
        $this->assertDatabaseHas('inspection_bookings', ['reference' => $original['reference'], 'inspection_result' => 'pass']);
        $this->actingAs($client)->postJson('/api/inspection/bookings/'.$next['reference'].'/reinspection', $data)->assertUnprocessable();
        $this->assertDatabaseHas('inspection_bookings', ['reference' => $original['reference'], 'id' => $original['id'], 'reinspection_of' => null]);
        $this->assertDatabaseCount('inspection_bookings', 1);
    }
}
