<?php

namespace Tests\Feature\Admin;

use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\User;

class PersonnelManagementTest extends AdminTestCase
{
    private Office $office;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->office = Office::create(['office_name' => 'Test Office']);
        $this->staff = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create(['full_name' => 'Test Worker']);
    }

    private function link(array $overrides = []): array
    {
        return ['user_id' => $this->staff->user_id, 'office_id' => $this->office->office_id, 'position' => 'Test position', ...$overrides];
    }

    public function test_only_administrators_may_manage_personnel(): void
    {
        $record = Personnel::create($this->link());

        $this->assertOnlyAdministratorsMay('GET', '/api/v1/admin/personnel');
        $this->assertOnlyAdministratorsMay('POST', '/api/v1/admin/personnel', $this->link(['office_id' => Office::create(['office_name' => 'Other Test Office'])->office_id]));
        $this->assertOnlyAdministratorsMay('PATCH', "/api/v1/admin/personnel/{$record->personnel_id}", ['status' => 'inactive']);

        $this->assertSame(1, Personnel::count());
        $this->assertSame('active', $record->fresh()->status);
    }

    public function test_administrator_links_a_staff_account_to_an_office(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/admin/personnel', $this->link(['position' => '  Field coordinator  ']))
            ->assertCreated()
            ->assertJsonPath('data.position', 'Field coordinator')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.account.full_name', 'Test Worker')
            ->assertJsonPath('data.account.role_key', Role::ASSIGNED_PERSONNEL)
            ->assertJsonPath('data.office.office_name', 'Test Office')
            ->assertJsonMissingPath('data.account.password_hash');
    }

    public function test_one_account_can_belong_to_several_offices_but_not_twice_to_the_same_one(): void
    {
        $this->actingAsAdmin();
        $second = Office::create(['office_name' => 'Second Test Office']);

        $this->postJson('/api/v1/admin/personnel', $this->link())->assertCreated();
        $this->postJson('/api/v1/admin/personnel', $this->link(['office_id' => $second->office_id]))->assertCreated();
        $this->postJson('/api/v1/admin/personnel', $this->link())
            ->assertStatus(422)
            ->assertJsonPath('errors.office_id.0', 'This account is already linked to this office. Edit or reactivate the existing record instead.');

        $this->assertSame(2, Personnel::count());
    }

    public function test_only_active_staff_accounts_and_active_offices_can_be_linked(): void
    {
        $this->actingAsAdmin();
        $resident = User::factory()->role(Role::RESIDENT)->create();
        $inactiveStaff = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create(['account_status' => 'inactive']);
        $inactiveOffice = Office::create(['office_name' => 'Closed Test Office', 'status' => 'inactive']);

        $this->postJson('/api/v1/admin/personnel', $this->link(['user_id' => $resident->user_id]))
            ->assertStatus(422)->assertJsonPath('errors.user_id.0', 'Only staff accounts can be linked to an office.');
        $this->postJson('/api/v1/admin/personnel', $this->link(['user_id' => $inactiveStaff->user_id]))
            ->assertStatus(422)->assertJsonPath('errors.user_id.0', 'The staff account is not active.');
        $this->postJson('/api/v1/admin/personnel', $this->link(['office_id' => $inactiveOffice->office_id]))
            ->assertStatus(422)->assertJsonPath('errors.office_id.0', 'The office is inactive.');
        $this->postJson('/api/v1/admin/personnel', $this->link(['user_id' => 99999]))->assertStatus(422)->assertJsonValidationErrors(['user_id']);
        $this->postJson('/api/v1/admin/personnel', $this->link(['position' => '']))->assertStatus(422)->assertJsonValidationErrors(['position']);

        $this->assertSame(0, Personnel::count());
    }

    public function test_position_and_status_can_change_but_account_and_office_cannot(): void
    {
        $this->actingAsAdmin();
        $record = Personnel::create($this->link());
        $other = Office::create(['office_name' => 'Other Test Office']);

        $this->patchJson("/api/v1/admin/personnel/{$record->personnel_id}", ['position' => 'Team lead', 'status' => 'inactive'])
            ->assertOk()->assertJsonPath('data.position', 'Team lead')->assertJsonPath('data.status', 'inactive');

        $this->patchJson("/api/v1/admin/personnel/{$record->personnel_id}", ['office_id' => $other->office_id])
            ->assertStatus(422)->assertJsonValidationErrors(['office_id']);
        $this->patchJson("/api/v1/admin/personnel/{$record->personnel_id}", ['user_id' => User::factory()->create()->user_id])
            ->assertStatus(422)->assertJsonValidationErrors(['user_id']);

        $fresh = $record->fresh();
        $this->assertSame($this->office->office_id, $fresh->office_id);
        $this->assertSame($this->staff->user_id, $fresh->user_id);
    }

    public function test_reactivation_requires_an_active_account_and_office(): void
    {
        $this->actingAsAdmin();
        $record = Personnel::create($this->link(['status' => 'inactive']));

        $this->office->update(['status' => 'inactive']);
        $this->patchJson("/api/v1/admin/personnel/{$record->personnel_id}", ['status' => 'active'])
            ->assertStatus(422)->assertJsonPath('errors.status.0', 'The office is inactive.');

        $this->office->update(['status' => 'active']);
        $this->staff->update(['account_status' => 'locked']);
        $this->patchJson("/api/v1/admin/personnel/{$record->personnel_id}", ['status' => 'active'])
            ->assertStatus(422)->assertJsonPath('errors.status.0', 'The staff account is not active.');

        $this->staff->update(['account_status' => 'active']);
        $this->patchJson("/api/v1/admin/personnel/{$record->personnel_id}", ['status' => 'active'])->assertOk();
    }

    public function test_list_filters_and_search(): void
    {
        $this->actingAsAdmin();
        Personnel::create($this->link());
        $other = Office::create(['office_name' => 'Other Test Office']);
        $reviewer = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create(['full_name' => 'Searchable Reviewer']);
        Personnel::create(['user_id' => $reviewer->user_id, 'office_id' => $other->office_id, 'position' => 'Reviewer', 'status' => 'inactive']);

        $this->getJson('/api/v1/admin/personnel')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson("/api/v1/admin/personnel?office_id={$other->office_id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/personnel?status=inactive')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/personnel?search=searchable')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.account.full_name', 'Searchable Reviewer');
    }

    public function test_personnel_records_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();
        $record = Personnel::create($this->link());

        $this->deleteJson("/api/v1/admin/personnel/{$record->personnel_id}")->assertStatus(405);
        $this->assertSame(1, Personnel::count());
    }
}
