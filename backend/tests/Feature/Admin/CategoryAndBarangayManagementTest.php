<?php

namespace Tests\Feature\Admin;

use App\Models\Barangay;
use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\RoutingDestination;

class CategoryAndBarangayManagementTest extends AdminTestCase
{
    public function test_only_administrators_may_manage_categories_and_barangays(): void
    {
        $category = ConcernCategory::where('category_name', 'Sanitation')->sole();
        $barangay = Barangay::where('barangay_name', 'Tawas')->sole();

        $this->assertOnlyAdministratorsMay('GET', '/api/v1/admin/categories');
        $this->assertOnlyAdministratorsMay('POST', '/api/v1/admin/categories', ['category_name' => 'Test Category']);
        $this->assertOnlyAdministratorsMay('PATCH', "/api/v1/admin/categories/{$category->category_id}", ['status' => 'inactive']);
        $this->assertOnlyAdministratorsMay('GET', '/api/v1/admin/barangays');
        $this->assertOnlyAdministratorsMay('POST', '/api/v1/admin/barangays', ['barangay_name' => 'Test Barangay']);
        $this->assertOnlyAdministratorsMay('PATCH', "/api/v1/admin/barangays/{$barangay->barangay_id}", ['status' => 'inactive']);

        $this->assertSame(5, ConcernCategory::count());
        $this->assertSame(36, Barangay::count());
        $this->assertSame('active', $category->fresh()->status);
        $this->assertSame('active', $barangay->fresh()->status);
    }

    public function test_category_list_create_rename_and_deactivate(): void
    {
        $this->actingAsAdmin();

        $this->getJson('/api/v1/admin/categories')->assertOk()->assertJsonCount(5, 'data')
            ->assertJsonStructure(['data' => [['category_id', 'category_name', 'description', 'status', 'active_routing_count', 'concern_count']]]);

        $id = $this->postJson('/api/v1/admin/categories', ['category_name' => '  Test Category ', 'description' => 'Test data'])
            ->assertCreated()->assertJsonPath('data.category_name', 'Test Category')->assertJsonPath('data.status', 'active')
            ->json('data.category_id');

        $this->patchJson("/api/v1/admin/categories/{$id}", ['category_name' => 'Renamed Test Category', 'description' => ''])
            ->assertOk()->assertJsonPath('data.category_name', 'Renamed Test Category')->assertJsonPath('data.description', null);
        $this->patchJson("/api/v1/admin/categories/{$id}", ['status' => 'inactive'])->assertOk()->assertJsonPath('data.status', 'inactive');

        $this->getJson('/api/v1/admin/categories?status=inactive')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/categories?search=infra')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_category_names_are_unique_regardless_of_case(): void
    {
        $this->actingAsAdmin();
        $sanitation = ConcernCategory::where('category_name', 'Sanitation')->value('category_id');

        $this->postJson('/api/v1/admin/categories', ['category_name' => 'sanitation'])
            ->assertStatus(422)->assertJsonPath('errors.category_name.0', 'A category with this name already exists.');
        $this->patchJson("/api/v1/admin/categories/{$sanitation}", ['category_name' => 'INFRASTRUCTURE'])->assertStatus(422);
        $this->patchJson("/api/v1/admin/categories/{$sanitation}", ['category_name' => 'Sanitation', 'description' => 'Updated'])->assertOk();
        $this->postJson('/api/v1/admin/categories', ['category_name' => ''])->assertStatus(422)->assertJsonValidationErrors(['category_name']);
    }

    public function test_deactivated_categories_stop_counting_as_routing_coverage(): void
    {
        $this->actingAsAdmin();
        $category = ConcernCategory::where('category_name', 'Infrastructure')->sole();
        $office = Office::create(['office_name' => 'Test Office']);
        RoutingDestination::create(['category_id' => $category->category_id, 'office_id' => $office->office_id]);

        $this->patchJson("/api/v1/admin/categories/{$category->category_id}", ['status' => 'inactive'])->assertOk();

        $coverage = collect($this->getJson('/api/v1/admin/routing-destinations/coverage')->json('data'))->keyBy('category_name');
        $this->assertFalse($coverage['Infrastructure']['covered']);
        $this->assertSame('inactive', $coverage['Infrastructure']['category_status']);
    }

    public function test_barangay_list_create_rename_and_deactivate(): void
    {
        $this->actingAsAdmin();

        $this->getJson('/api/v1/admin/barangays')->assertOk()->assertJsonCount(36, 'data')
            ->assertJsonStructure(['data' => [['barangay_id', 'barangay_name', 'status', 'office_count', 'concern_count']]]);

        $id = $this->postJson('/api/v1/admin/barangays', ['barangay_name' => 'Test Barangay'])
            ->assertCreated()->assertJsonPath('data.status', 'active')->json('data.barangay_id');
        $this->postJson('/api/v1/admin/barangays', ['barangay_name' => 'POBLACION'])
            ->assertStatus(422)->assertJsonPath('errors.barangay_name.0', 'A barangay with this name already exists.');

        $this->patchJson("/api/v1/admin/barangays/{$id}", ['barangay_name' => 'Renamed Test Barangay'])->assertOk();
        $this->patchJson("/api/v1/admin/barangays/{$id}", ['status' => 'inactive'])->assertOk()->assertJsonPath('data.status', 'inactive');

        // An inactive barangay disappears from the public resident forms.
        $public = collect($this->getJson('/api/v1/public/barangays')->json('data'))->pluck('barangay_name');
        $this->assertNotContains('Renamed Test Barangay', $public);
        $this->assertCount(36, $public);
    }

    public function test_categories_and_barangays_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();
        $category = ConcernCategory::value('category_id');
        $barangay = Barangay::value('barangay_id');

        $this->deleteJson("/api/v1/admin/categories/{$category}")->assertStatus(405);
        $this->deleteJson("/api/v1/admin/barangays/{$barangay}")->assertStatus(405);
        $this->assertSame(5, ConcernCategory::count());
        $this->assertSame(36, Barangay::count());
    }
}
