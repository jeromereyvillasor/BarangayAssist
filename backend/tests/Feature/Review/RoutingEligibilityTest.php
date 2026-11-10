<?php

namespace Tests\Feature\Review;

use App\Models\Barangay;
use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Services\RoutingConfigurationService;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Phase 6 additions to RoutingConfigurationService: destination checks and
 * assignment eligibility (active personnel, office, and account, an
 * assignable role, and membership of the destination office).
 */
class RoutingEligibilityTest extends AdminTestCase
{
    use ReviewFixtures;

    private RoutingConfigurationService $routing;

    private int $infrastructure;

    private int $poblacion;

    private int $labasan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->routing = app(RoutingConfigurationService::class);
        $this->infrastructure = $this->categoryId('Infrastructure');
        $this->poblacion = $this->barangayId('Poblacion');
        $this->labasan = $this->barangayId('Labasan');
    }

    public function test_assignable_personnel_require_active_record_office_account_and_assignable_role(): void
    {
        $office = $this->office();
        $other = $this->office('Test Other Office');
        $assigned = $this->personnelIn($office, Role::ASSIGNED_PERSONNEL, ['full_name' => 'Zed Assigned']);
        $authorized = $this->personnelIn($office, Role::AUTHORIZED_PERSONNEL, ['full_name' => 'Ana Authorized']);
        $this->personnelIn($office, Role::ADMINISTRATOR, ['full_name' => 'Admin Linked']);
        $this->personnelIn($office, Role::ASSIGNED_PERSONNEL, ['full_name' => 'Inactive Record'], ['status' => 'inactive']);
        $this->personnelIn($office, Role::ASSIGNED_PERSONNEL, ['full_name' => 'Inactive Account', 'account_status' => 'inactive']);
        $this->personnelIn($office, Role::ASSIGNED_PERSONNEL, ['full_name' => 'Locked Account', 'account_status' => 'locked']);
        $this->personnelIn($other, Role::ASSIGNED_PERSONNEL, ['full_name' => 'Other Office']);

        $ids = $this->routing->assignablePersonnel($office->office_id)->pluck('personnel_id')->all();
        $this->assertSame([$authorized->personnel_id, $assigned->personnel_id], $ids, 'sorted by name');

        $office->update(['status' => 'inactive']);
        $this->assertCount(0, $this->routing->assignablePersonnel($office->office_id));
    }

    public function test_assignment_problem_explains_each_failed_check(): void
    {
        $office = $this->office();
        $other = $this->office('Test Other Office');
        $personnel = $this->personnelIn($office);

        $this->assertNull(RoutingConfigurationService::assignmentProblem($personnel->fresh(), $office->office_id));
        $this->assertSame('Select personnel from the list.', RoutingConfigurationService::assignmentProblem(null, $office->office_id));
        $this->assertSame('The selected personnel do not belong to the selected office.', RoutingConfigurationService::assignmentProblem($personnel->fresh(), $other->office_id));

        $personnel->update(['status' => 'inactive']);
        $this->assertSame('The selected personnel record is inactive.', RoutingConfigurationService::assignmentProblem($personnel->fresh(), $office->office_id));
        $personnel->update(['status' => 'active']);

        $office->update(['status' => 'inactive']);
        $this->assertSame("The selected personnel's office is inactive.", RoutingConfigurationService::assignmentProblem($personnel->fresh(), $office->office_id));
        $office->update(['status' => 'active']);

        $personnel->user->update(['account_status' => 'locked']);
        $this->assertSame("The selected personnel's account is not active.", RoutingConfigurationService::assignmentProblem($personnel->fresh(), $office->office_id));

        $admin = $this->personnelIn($office, Role::ADMINISTRATOR);
        $this->assertStringContainsString('Only personnel with an Authorized Personnel or Assigned Personnel account', RoutingConfigurationService::assignmentProblem($admin->fresh(), $office->office_id));
    }

    public function test_usable_destination_respects_scope_and_status(): void
    {
        $municipal = $this->office();
        $barangayOffice = $this->office('Test Barangay Office', ['barangay_id' => $this->poblacion]);
        $this->rule($this->infrastructure, $municipal);
        $scoped = $this->rule($this->infrastructure, $barangayOffice, $this->poblacion);

        $this->assertTrue($this->routing->isUsableDestination($this->infrastructure, $this->labasan, $municipal->office_id));
        $this->assertTrue($this->routing->isUsableDestination($this->infrastructure, null, $municipal->office_id));
        $this->assertTrue($this->routing->isUsableDestination($this->infrastructure, $this->poblacion, $barangayOffice->office_id));
        $this->assertFalse($this->routing->isUsableDestination($this->infrastructure, $this->labasan, $barangayOffice->office_id), 'other barangay');
        $this->assertFalse($this->routing->isUsableDestination($this->categoryId('Sanitation'), $this->poblacion, $municipal->office_id), 'other category');

        $scoped->update(['status' => 'inactive']);
        $this->assertFalse($this->routing->isUsableDestination($this->infrastructure, $this->poblacion, $barangayOffice->office_id), 'inactive rule');
        $scoped->update(['status' => 'active']);

        Barangay::whereKey($this->poblacion)->update(['status' => 'inactive']);
        $this->assertFalse($this->routing->isUsableDestination($this->infrastructure, $this->poblacion, $barangayOffice->office_id), 'inactive barangay');
        $this->assertTrue($this->routing->isUsableDestination($this->infrastructure, $this->poblacion, $municipal->office_id), 'municipality-wide still applies');
        Barangay::whereKey($this->poblacion)->update(['status' => 'active']);

        $municipal->update(['status' => 'inactive']);
        $this->assertFalse($this->routing->isUsableDestination($this->infrastructure, $this->labasan, $municipal->office_id), 'inactive office');

        ConcernCategory::whereKey($this->infrastructure)->update(['status' => 'inactive']);
        $this->assertFalse($this->routing->isUsableDestination($this->infrastructure, $this->poblacion, $barangayOffice->office_id), 'inactive category');
    }

    public function test_destinations_list_barangay_specific_rules_first(): void
    {
        $this->rule($this->infrastructure, $this->office('Alpha Municipal Office'));
        $this->rule($this->infrastructure, $this->office('Zulu Barangay Office', ['barangay_id' => $this->poblacion]), $this->poblacion);

        $names = $this->routing->destinationsFor($this->infrastructure, $this->poblacion)->map(fn (RoutingDestination $r) => $r->office->office_name)->all();

        $this->assertSame(['Zulu Barangay Office', 'Alpha Municipal Office'], $names);
    }

    public function test_default_personnel_is_offered_only_when_assignable(): void
    {
        $office = $this->office();
        $valid = $this->rule($this->infrastructure, $office, null, $this->personnelIn($office));
        $adminLinked = $this->rule($this->categoryId('Sanitation'), $office, null, $this->personnelIn($office, Role::ADMINISTRATOR));
        $lockedAccount = $this->rule($this->categoryId('Environment'), $office, null, $this->personnelIn($office, Role::ASSIGNED_PERSONNEL, ['account_status' => 'locked']));

        $this->assertNotNull(RoutingConfigurationService::usableDefaultPersonnel($valid->fresh()));
        $this->assertNull(RoutingConfigurationService::usableDefaultPersonnel($adminLinked->fresh()));
        $this->assertNull(RoutingConfigurationService::usableDefaultPersonnel($lockedAccount->fresh()));

        $office->update(['status' => 'inactive']);
        $this->assertNull(RoutingConfigurationService::usableDefaultPersonnel($valid->fresh()), 'inactive office');
    }

    public function test_admin_routing_list_marks_administrator_linked_default_personnel_unusable(): void
    {
        $office = $this->office();
        $this->rule($this->infrastructure, $office, null, $this->personnelIn($office, Role::ADMINISTRATOR));
        $this->actingAsAdmin();

        $this->getJson('/api/v1/admin/routing-destinations')
            ->assertOk()
            ->assertJsonPath('data.0.default_personnel.usable', false)
            ->assertJsonPath('data.0.usable', true);
    }

    public function test_office_of_unrelated_rule_cannot_be_used(): void
    {
        $office = $this->office();
        $unrelated = Office::create(['office_name' => 'Test Unrouted Office']);
        $this->rule($this->infrastructure, $office);

        $this->assertFalse($this->routing->isUsableDestination($this->infrastructure, $this->poblacion, $unrelated->office_id));
    }
}
