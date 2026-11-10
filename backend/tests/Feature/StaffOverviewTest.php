<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffOverviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/v1/staff/overview')->assertUnauthorized();
    }

    public function test_residents_are_forbidden(): void
    {
        Sanctum::actingAs(User::factory()->role(Role::RESIDENT)->create());

        $this->getJson('/api/v1/staff/overview')->assertForbidden();
    }

    public function test_administrator_sees_counts_and_configuration_readiness(): void
    {
        Sanctum::actingAs(User::factory()->role(Role::ADMINISTRATOR)->create());

        $this->getJson('/api/v1/staff/overview')
            ->assertOk()
            ->assertJsonPath('data.scope', 'all')
            ->assertJsonPath('data.concerns.total', 0)
            ->assertJsonPath('data.concerns.by_status.submitted', 0)
            ->assertJsonPath('data.event_requests.total', 0)
            ->assertJsonPath('data.configuration.barangays', 36)
            ->assertJsonPath('data.configuration.categories', 5)
            ->assertJsonPath('data.configuration.offices', 0)
            ->assertJsonPath('data.configuration.routing_destinations', 0);
    }

    public function test_authorized_personnel_do_not_see_configuration(): void
    {
        Sanctum::actingAs(User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create());

        $this->getJson('/api/v1/staff/overview')
            ->assertOk()
            ->assertJsonPath('data.scope', 'all')
            ->assertJsonPath('data.configuration', null);
    }

    public function test_assigned_personnel_only_see_their_own_scope(): void
    {
        Sanctum::actingAs(User::factory()->role(Role::ASSIGNED_PERSONNEL)->create());

        $this->getJson('/api/v1/staff/overview')
            ->assertOk()
            ->assertJsonPath('data.scope', 'assigned')
            ->assertJsonPath('data.concerns.total', 0)
            ->assertJsonPath('data.event_requests', null)
            ->assertJsonPath('data.configuration', null);
    }
}
