<?php

namespace Tests\Feature\Admin;

use App\Models\Role;

class AdminLookupTest extends AdminTestCase
{
    public function test_only_administrators_can_load_configuration_lookups(): void
    {
        $this->assertOnlyAdministratorsMay('GET', '/api/v1/admin/lookups');
    }

    public function test_lookups_list_roles_with_only_staff_roles_assignable(): void
    {
        $this->actingAsAdmin();

        $roles = collect($this->getJson('/api/v1/admin/lookups')->assertOk()->json('data.roles'))->keyBy('role_key');

        $this->assertTrue($roles[Role::AUTHORIZED_PERSONNEL]['assignable']);
        $this->assertTrue($roles[Role::ASSIGNED_PERSONNEL]['assignable']);
        $this->assertFalse($roles[Role::ADMINISTRATOR]['assignable']);
        $this->assertFalse($roles[Role::RESIDENT]['assignable']);
    }

    public function test_lookups_include_all_reference_records_with_status_and_no_secrets(): void
    {
        $this->actingAsAdmin();

        $response = $this->getJson('/api/v1/admin/lookups')
            ->assertOk()
            ->assertJsonCount(36, 'data.barangays')
            ->assertJsonCount(5, 'data.categories')
            ->assertJsonStructure(['data' => ['barangays' => [['barangay_id', 'barangay_name', 'status']], 'staff_accounts', 'offices', 'personnel']]);

        $this->assertStringNotContainsString('password', $response->getContent());
    }
}
