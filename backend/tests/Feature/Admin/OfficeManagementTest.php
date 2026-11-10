<?php

namespace Tests\Feature\Admin;

use App\Models\Barangay;
use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Models\User;

/** Office names here are clearly test data; no official LGU offices are assumed. */
class OfficeManagementTest extends AdminTestCase
{
    private function barangayId(string $name = 'Poblacion'): int
    {
        return Barangay::where('barangay_name', $name)->value('barangay_id');
    }

    public function test_only_administrators_may_manage_offices(): void
    {
        $office = Office::create(['office_name' => 'Test Office']);

        $this->assertOnlyAdministratorsMay('GET', '/api/v1/admin/offices');
        $this->assertOnlyAdministratorsMay('POST', '/api/v1/admin/offices', ['office_name' => 'Another Test Office']);
        $this->assertOnlyAdministratorsMay('PATCH', "/api/v1/admin/offices/{$office->office_id}", ['status' => 'inactive']);

        $this->assertSame(1, Office::count());
        $this->assertSame('active', $office->fresh()->status);
    }

    public function test_administrator_creates_municipal_and_barangay_offices(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/admin/offices', ['office_name' => '  Test Municipal Office  ', 'description' => 'Test data'])
            ->assertCreated()
            ->assertJsonPath('data.office_name', 'Test Municipal Office')
            ->assertJsonPath('data.level', 'municipal')
            ->assertJsonPath('data.barangay', null)
            ->assertJsonPath('data.status', 'active');

        $this->postJson('/api/v1/admin/offices', ['office_name' => 'Test Barangay Office', 'barangay_id' => $this->barangayId()])
            ->assertCreated()
            ->assertJsonPath('data.level', 'barangay')
            ->assertJsonPath('data.barangay.barangay_name', 'Poblacion')
            ->assertJsonPath('data.active_personnel_count', 0);

        $this->assertSame(2, Office::count());
    }

    public function test_office_names_are_unique_per_barangay_and_among_municipal_offices(): void
    {
        $this->actingAsAdmin();
        Office::create(['office_name' => 'Test Office']);
        Office::create(['office_name' => 'Test Office', 'barangay_id' => $this->barangayId()]);

        // MySQL's unique index allows this municipal duplicate (NULL barangay); validation must not.
        $this->postJson('/api/v1/admin/offices', ['office_name' => 'test office'])
            ->assertStatus(422)
            ->assertJsonPath('errors.office_name.0', 'A municipal office with this name already exists.');
        $this->postJson('/api/v1/admin/offices', ['office_name' => 'Test Office', 'barangay_id' => $this->barangayId()])
            ->assertStatus(422)
            ->assertJsonPath('errors.office_name.0', 'An office with this name already exists in the selected barangay.');

        // The same name in a different barangay is allowed.
        $this->postJson('/api/v1/admin/offices', ['office_name' => 'Test Office', 'barangay_id' => $this->barangayId('Labasan')])
            ->assertCreated();
    }

    public function test_validation_rejects_bad_input_and_inactive_barangays(): void
    {
        $this->actingAsAdmin();
        Barangay::where('barangay_name', 'Tawas')->update(['status' => 'inactive']);

        $this->postJson('/api/v1/admin/offices', [])->assertStatus(422)->assertJsonValidationErrors(['office_name']);
        $this->postJson('/api/v1/admin/offices', ['office_name' => 'X'])->assertStatus(422)->assertJsonValidationErrors(['office_name']);
        $this->postJson('/api/v1/admin/offices', ['office_name' => 'Test Office', 'barangay_id' => 9999])->assertStatus(422)->assertJsonValidationErrors(['barangay_id']);
        $this->postJson('/api/v1/admin/offices', ['office_name' => 'Test Office', 'barangay_id' => $this->barangayId('Tawas')])
            ->assertStatus(422)->assertJsonPath('errors.barangay_id.0', 'The selected barangay is inactive.');
        $this->postJson('/api/v1/admin/offices', ['office_name' => 'Test Office', 'status' => 'deleted'])->assertStatus(422)->assertJsonValidationErrors(['status']);

        $this->assertSame(0, Office::count());
    }

    public function test_administrator_edits_deactivates_and_reactivates_an_office(): void
    {
        $this->actingAsAdmin();
        $office = Office::create(['office_name' => 'Test Office']);

        $this->patchJson("/api/v1/admin/offices/{$office->office_id}", ['office_name' => 'Renamed Test Office', 'description' => 'Updated'])
            ->assertOk()->assertJsonPath('data.office_name', 'Renamed Test Office');
        $this->patchJson("/api/v1/admin/offices/{$office->office_id}", ['status' => 'inactive'])
            ->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->patchJson("/api/v1/admin/offices/{$office->office_id}", ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertSame(1, Office::count());
    }

    public function test_an_office_with_dependents_cannot_move_to_another_barangay(): void
    {
        $this->actingAsAdmin();
        $office = Office::create(['office_name' => 'Test Office', 'barangay_id' => $this->barangayId()]);
        $staff = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create();
        Personnel::create(['user_id' => $staff->user_id, 'office_id' => $office->office_id, 'position' => 'Test position']);

        $this->patchJson("/api/v1/admin/offices/{$office->office_id}", ['barangay_id' => $this->barangayId('Labasan')])
            ->assertStatus(422)->assertJsonValidationErrors(['barangay_id']);

        $empty = Office::create(['office_name' => 'Empty Test Office', 'barangay_id' => $this->barangayId()]);
        $this->patchJson("/api/v1/admin/offices/{$empty->office_id}", ['barangay_id' => $this->barangayId('Labasan')])->assertOk();
    }

    public function test_renaming_to_an_existing_name_is_rejected_but_keeping_the_name_is_allowed(): void
    {
        $this->actingAsAdmin();
        Office::create(['office_name' => 'First Test Office']);
        $second = Office::create(['office_name' => 'Second Test Office']);

        $this->patchJson("/api/v1/admin/offices/{$second->office_id}", ['office_name' => 'First Test Office'])->assertStatus(422);
        $this->patchJson("/api/v1/admin/offices/{$second->office_id}", ['office_name' => 'Second Test Office', 'description' => 'x'])->assertOk();
    }

    public function test_list_filters_search_and_counts(): void
    {
        $this->actingAsAdmin();
        $office = Office::create(['office_name' => 'Alpha Test Office', 'barangay_id' => $this->barangayId()]);
        Office::create(['office_name' => 'Beta Test Office']);
        Office::create(['office_name' => 'Gamma Test Office', 'status' => 'inactive']);
        RoutingDestination::create(['category_id' => ConcernCategory::value('category_id'), 'office_id' => $office->office_id, 'barangay_id' => $this->barangayId()]);

        $this->getJson('/api/v1/admin/offices')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.total', 3)
            ->assertJsonPath('data.0.active_routing_count', 1);
        $this->getJson('/api/v1/admin/offices?barangay=municipal')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/admin/offices?barangay='.$this->barangayId())->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/offices?status=inactive')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/offices?search=beta')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/offices?barangay=elsewhere')->assertStatus(422);
    }

    public function test_offices_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();
        $office = Office::create(['office_name' => 'Test Office']);

        $this->deleteJson("/api/v1/admin/offices/{$office->office_id}")->assertStatus(405);
        $this->assertSame(1, Office::count());
    }
}
