<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class PublicTransportRoutesTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_guests_can_explore_separate_route_catalogs_and_authorized_allocations(): void
    {
        $response = $this->getJson('/api/public/transport-routes')->assertOk()
            ->assertJsonCount(2, 'catalogs')
            ->assertJsonPath('catalogs.0.id', 'franchise')
            ->assertJsonPath('catalogs.1.id', 'special_permit')
            ->assertJsonCount(60, 'catalogs.0.routes')
            ->assertJsonCount(72, 'catalogs.1.routes');
        $franchise = collect($response->json('catalogs.0.routes'))->keyBy('code');
        $permits = collect($response->json('catalogs.1.routes'))->keyBy('code');
        $this->assertStringContainsString('Buhangin', $franchise['B1']['name']);
        $this->assertStringContainsString('Mahay', $permits['B1']['name']);
        $this->assertSame(10, $franchise['B1']['authorizedUnits']);
        $this->assertSame(22, $permits['B1']['authorizedUnits']);
        $this->assertSame(82, $permits['B8']['authorizedUnits']);
        $this->assertSame(264, $permits['R24']['authorizedUnits']);
        $this->assertCount(5, $permits->where('status', 'dissolved'));
        $this->assertNull($permits['R14']['authorizedUnits']);
        foreach ($franchise as $route) {
            $this->assertEqualsCanonicalizing(['code', 'name', 'authorizedUnits', 'approvedOperationalUnits', 'existingUnitCount', 'status'], array_keys($route));
        }
        foreach ($permits as $route) {
            $this->assertEqualsCanonicalizing(['code', 'name', 'authorizedUnits', 'status'], array_keys($route));
        }
    }

    public function test_guest_exploration_does_not_grant_access_to_private_records_or_writes(): void
    {
        $this->getJson('/api/public/transport-routes')->assertOk();
        foreach (['/api/auth/me', '/api/franchise/applications', '/api/franchise/drafts', '/api/admin/accounts', '/api/special-permit/routes'] as $path) {
            $this->getJson($path)->assertUnauthorized();
        }
        $this->postJson('/api/franchise/applications', [])->assertUnauthorized();
        $this->postJson('/api/public/transport-routes', [])->assertStatus(405);
        $this->assertDatabaseCount('franchise_applications', 0);
        $this->assertDatabaseCount('franchise_documents', 0);
    }
}
