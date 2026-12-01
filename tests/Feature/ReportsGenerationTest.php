<?php

namespace Tests\Feature;

use App\Models\FranchiseApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

class ReportsGenerationTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_approved_administrators_can_view_and_export_reports(): void
    {
        foreach (['/api/admin/reports/franchise', '/api/admin/reports/franchise/export'] as $path) {
            $this->getJson($path)->assertUnauthorized();
        }
        foreach (['client', 'pacd', 'inspector', 'evaluator'] as $role) {
            $this->actingAs(User::factory()->approved()->create(['role' => $role]));
            $this->getJson('/api/admin/reports/franchise')->assertForbidden();
            $this->getJson('/api/admin/reports/franchise/export')->assertForbidden();
        }
        $this->actingAs(User::factory()->admin()->create(['status' => 'pending']))->getJson('/api/admin/reports/franchise')->assertForbidden();
    }

    public function test_report_lists_requested_columns_totals_and_excludes_special_permits(): void
    {
        $coop = User::factory()->approved()->create(['cooperative_name' => 'Test Cooperative']);
        $applicant = User::factory()->approved()->create(['cooperative_name' => null, 'name' => 'Individual Applicant']);
        FranchiseApplication::factory()->create(['application_type' => 'new', 'status' => 'approved', 'user_id' => $coop->id, 'unit_count' => 3, 'created_at' => '2026-11-05 16:30:00', 'route_code' => 'B6', 'route_name' => 'Applied route name']);
        FranchiseApplication::factory()->create(['application_type' => 'renewal', 'status' => 'approved', 'user_id' => $coop->id, 'unit_count' => 2]);
        FranchiseApplication::factory()->create(['application_type' => 'dropping_substitution', 'status' => 'approved', 'user_id' => $applicant->id, 'unit_count' => 1]);
        FranchiseApplication::factory()->create(['application_type' => 'special_permit', 'status' => 'approved', 'unit_count' => 99]);
        $response = $this->actingAs(User::factory()->admin()->create())->getJson('/api/admin/reports/franchise')->assertOk()
            ->assertJsonPath('totals.applications', 3)->assertJsonPath('totals.operational_units', 6)->assertJsonPath('totals.cooperatives', 2)
            ->assertJsonPath('rows.total', 3)->assertHeader('Cache-Control', 'no-store, private');
        $rows = collect($response->json('rows.data'));
        $this->assertSame('Individual Applicant', $rows->firstWhere('applicant', 'Individual Applicant')['applicant']);
        $this->assertSame('2026-11-06', $rows->firstWhere('route', 'B6 — Applied route name')['application_date']);
        $this->assertIsInt($rows->first()['operational_units']);
        $response->assertJsonMissingPath('rows.data.0.email')->assertJsonMissingPath('rows.data.0.documents');
    }

    public function test_filters_use_inclusive_philippine_dates_and_matching_route_type_and_status(): void
    {
        $coop = User::factory()->approved()->create();
        foreach (['2026-11-05 15:59:59', '2026-11-05 16:00:00', '2026-11-06 15:59:59', '2026-11-06 16:00:00'] as $time) {
            FranchiseApplication::factory()->create(['user_id' => $coop->id, 'application_type' => 'new', 'created_at' => $time, 'unit_count' => 2, 'route_code' => 'B6', 'status' => 'approved']);
        }
        FranchiseApplication::factory()->create(['application_type' => 'renewal', 'created_at' => '2026-11-06 04:00:00', 'route_code' => 'B6', 'status' => 'approved', 'unit_count' => 8]);
        FranchiseApplication::factory()->create(['application_type' => 'new', 'created_at' => '2026-11-06 04:00:00', 'route_code' => 'B8', 'status' => 'approved', 'unit_count' => 8]);
        FranchiseApplication::factory()->create(['application_type' => 'new', 'created_at' => '2026-11-06 04:00:00', 'route_code' => 'B6', 'status' => 'pending', 'unit_count' => 8]);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/admin/reports/franchise?date_from=2026-11-06&date_to=2026-11-06&route_code=B6&application_type=new&status=approved')->assertOk()
            ->assertJsonPath('rows.total', 2)->assertJsonPath('totals.operational_units', 4)->assertJsonPath('rows.data.0.application_date', '2026-11-06');
        $this->getJson('/api/admin/reports/franchise?date_to=2026-11-05')->assertOk()->assertJsonPath('rows.total', 1);
    }

    public function test_invalid_filters_are_rejected_and_empty_results_have_zero_totals(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach (['date_from=not-a-date', 'date_from=2026-11-07&date_to=2026-11-06', 'status=unknown', 'report_type=unknown', 'status=pending', 'application_type=special_permit', 'page=0'] as $filter) {
            $this->getJson('/api/admin/reports/franchise?'.$filter)->assertUnprocessable();
            $this->getJson('/api/admin/reports/franchise/export?'.$filter)->assertUnprocessable();
        }
        $this->getJson('/api/admin/reports/franchise')->assertOk()->assertJsonCount(0, 'rows.data')
            ->assertJsonPath('totals.applications', 0)->assertJsonPath('totals.operational_units', 0)->assertJsonPath('totals.cooperatives', 0);
    }

    public function test_xlsx_is_a_real_workbook_with_numeric_counts_dates_and_all_filtered_pages(): void
    {
        $coop = User::factory()->approved()->create(['cooperative_name' => '=HYPERLINK("https://example.test","Coop & José")']);
        FranchiseApplication::factory()->count(27)->create(['application_type' => 'new', 'user_id' => $coop->id, 'unit_count' => 2, 'route_name' => 'Route & <Terminal>', 'status' => 'approved']);
        FranchiseApplication::factory()->create(['application_type' => 'new', 'unit_count' => 100, 'status' => 'pending']);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/admin/reports/franchise?status=approved')->assertOk()
            ->assertJsonCount(25, 'rows.data')->assertJsonPath('rows.total', 27)->assertJsonPath('totals.operational_units', 54);
        $response = $this->get('/api/admin/reports/franchise/export?status=approved&page=2')->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition'));
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', 'xl/worksheets/sheet1.xml'] as $entry) {
                $this->assertNotFalse(simplexml_load_string($zip->getFromName($entry)));
            }
            $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $sheet->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertCount(27, $sheet->xpath('//s:c[@s="2"]'));
            $this->assertSame('n', (string) $sheet->xpath('//s:c[@r="D6"]')[0]['t']);
            $this->assertSame('2', (string) $sheet->xpath('//s:c[@r="D6"]/s:v')[0]);
            $this->assertSame('54', (string) $sheet->xpath('//s:c[@r="D33"]/s:v')[0]);
            $this->assertSame($coop->cooperative_name, (string) $sheet->xpath('//s:c[@r="C6"]/s:is/s:t')[0]);
            $this->assertCount(0, $sheet->xpath('//s:f'));
            $this->assertSame('Route code and name applied', (string) $sheet->xpath('//s:c[@r="B5"]/s:is/s:t')[0]);
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    public function test_empty_export_is_valid_and_custom_admin_roles_can_generate_reports(): void
    {
        $admin = User::factory()->admin()->create();
        $role = $this->actingAs($admin)->postJson('/api/admin/roles', ['label' => 'Reports Administrator', 'access_role' => 'admin'])->assertCreated()->json('role.value');
        $this->actingAs(User::factory()->approved()->create(['role' => $role]))->getJson('/api/admin/reports/franchise')->assertOk();
        $response = $this->get('/api/admin/reports/franchise/export')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $sheet->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame('0', (string) $sheet->xpath('//s:c[@r="D6"]/s:v')[0]);
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    private function inspection(User $user, array $overrides = []): int
    {
        return DB::table('inspection_bookings')->insertGetId([
            'reference' => fake()->uuid(), 'submission_key' => fake()->uuid(), 'user_id' => $user->id,
            'purpose' => 'pedicab', 'unit_type' => 'pedicab', 'route_code' => 'Barangay Area', 'route_name' => 'Barangay Area',
            'requesting_party' => 'Inspection Applicant', 'registered_owner' => 'Inspection Cooperative', 'operator' => 'Inspection Cooperative',
            'driver_name' => 'Driver', 'contact_number' => '09123456789', 'requested_date' => '2026-11-06',
            'appointment_time' => '09:00', 'status' => 'inspected', 'inspection_result' => 'pass',
            'documents' => '[]', 'consented_at' => now(), 'consent_version' => 'inspection-booking-v2',
            'created_at' => '2026-11-01 00:00:00', 'updated_at' => now(), ...$overrides,
        ]);
    }

    public function test_report_categories_include_only_approved_applications_or_passed_inspections(): void
    {
        $user = User::factory()->approved()->create();
        FranchiseApplication::factory()->create(['user_id' => $user->id, 'application_type' => 'new', 'status' => 'approved', 'unit_count' => 4]);
        FranchiseApplication::factory()->create(['user_id' => $user->id, 'application_type' => 'new', 'status' => 'pending', 'unit_count' => 50]);
        FranchiseApplication::factory()->create(['user_id' => $user->id, 'application_type' => 'special_permit', 'status' => 'approved', 'route_code' => null, 'special_permit_route_code' => 'G12', 'route_name' => 'Special permit route', 'unit_count' => 3]);
        FranchiseApplication::factory()->create(['user_id' => $user->id, 'application_type' => 'special_permit', 'status' => 'in_review', 'unit_count' => 60]);
        $this->inspection($user);
        $this->inspection($user, ['inspection_result' => 'fail']);
        $this->inspection($user, ['status' => 'confirmed']);
        $this->inspection($user, ['status' => 'cancelled']);
        $this->inspection($user, ['status' => 'completed', 'inspection_result' => null]);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/admin/reports/franchise')->assertOk()
            ->assertJsonPath('totals.applications', 1)->assertJsonPath('totals.operational_units', 4);
        $this->getJson('/api/admin/reports/franchise?report_type=special_permit&route_code=G12')->assertOk()
            ->assertJsonPath('totals.applications', 1)->assertJsonPath('totals.operational_units', 3)
            ->assertJsonPath('rows.data.0.route', 'G12 — Special permit route');
        $this->getJson('/api/admin/reports/franchise?report_type=inspection&route_code=Barangay%20Area')->assertOk()
            ->assertJsonPath('totals.applications', 1)->assertJsonPath('totals.operational_units', 1)
            ->assertJsonPath('rows.data.0.applicant', 'Inspection Cooperative')->assertJsonPath('rows.data.0.application_date', '2026-11-06');
    }

    public function test_passed_inspection_report_filters_scheduled_dates_and_exports_numeric_unit_counts(): void
    {
        $user = User::factory()->approved()->create();
        foreach (['2026-11-05', '2026-11-06', '2026-11-07'] as $date) {
            $this->inspection($user, ['requested_date' => $date]);
        }
        $this->actingAs(User::factory()->admin()->create());
        $filters = 'report_type=inspection&date_from=2026-11-06&date_to=2026-11-06';
        $this->getJson('/api/admin/reports/franchise?'.$filters)->assertOk()->assertJsonPath('rows.total', 1)->assertJsonPath('totals.operational_units', 1);
        $response = $this->get('/api/admin/reports/franchise/export?'.$filters)->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $sheet->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame('Passed Inspection Report', (string) $sheet->xpath('//s:c[@r="A1"]/s:is/s:t')[0]);
            $this->assertSame('Inspection Date', (string) $sheet->xpath('//s:c[@r="A5"]/s:is/s:t')[0]);
            $this->assertSame('1', (string) $sheet->xpath('//s:c[@r="D6"]/s:v')[0]);
            $this->assertSame('1', (string) $sheet->xpath('//s:c[@r="D7"]/s:v')[0]);
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    public function test_turnaround_measures_elapsed_time_and_xlsx_exports_numeric_hours(): void
    {
        $application = FranchiseApplication::factory()->create(['application_type' => 'new', 'status' => 'approved', 'created_at' => '2026-11-03 01:00:00']);
        DB::table('franchise_applications')->where('id', $application->id)->update(['completed_at' => '2026-11-05 04:15:00']);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/admin/reports/franchise')->assertOk()
            ->assertJsonPath('rows.data.0.submitted_at', '2026-11-03T09:00:00+08:00')
            ->assertJsonPath('rows.data.0.completed_at', '2026-11-05T12:15:00+08:00')
            ->assertJsonPath('rows.data.0.turnaround', '2d 3h 15m')->assertJsonPath('rows.data.0.turnaround_hours', 51.25)
            ->assertJsonPath('rows.data.0.turnaround_seconds', 184500);
        $response = $this->get('/api/admin/reports/franchise/export')->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($path));
            $sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
            $sheet->registerXPathNamespace('s', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');
            $this->assertSame('n', (string) $sheet->xpath('//s:c[@r="H6"]')[0]['t']);
            $this->assertSame('51.25', (string) $sheet->xpath('//s:c[@r="H6"]/s:v')[0]);
            $this->assertSame('3', (string) $sheet->xpath('//s:c[@r="F6"]')[0]['s']);
        } finally {
            $zip->close();
            @unlink($path);
        }
    }

    public function test_missing_or_invalid_completion_dates_do_not_produce_guessed_or_negative_durations(): void
    {
        $application = FranchiseApplication::factory()->create(['application_type' => 'special_permit', 'status' => 'approved', 'created_at' => '2026-11-03 01:00:00']);
        $this->actingAs(User::factory()->admin()->create())->getJson('/api/admin/reports/franchise?report_type=special_permit')->assertOk()
            ->assertJsonPath('rows.data.0.completed_at', null)->assertJsonPath('rows.data.0.turnaround_hours', null)->assertJsonPath('rows.data.0.turnaround', 'Not recorded');
        DB::table('franchise_applications')->where('id', $application->id)->update(['completed_at' => '2026-11-02 01:00:00']);
        $this->getJson('/api/admin/reports/franchise?report_type=special_permit')->assertOk()->assertJsonPath('rows.data.0.turnaround_hours', null);
        $user = User::factory()->approved()->create();
        $this->inspection($user, ['created_at' => '2026-11-01 01:00:00', 'completed_at' => '2026-11-02 02:30:00']);
        $this->getJson('/api/admin/reports/franchise?report_type=inspection')->assertOk()->assertJsonPath('rows.data.0.turnaround_hours', 25.5)
            ->assertJsonPath('rows.data.0.turnaround', '1d 1h 30m');
    }
}
