<?php

namespace Tests\Feature\Review;

use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Services\RoutingConfigurationService;
use App\Services\RoutingDecision;
use Tests\Feature\Admin\AdminTestCase;

/**
 * RoutingConfigurationService: assignment eligibility (active personnel, office,
 * and account, an assignable role, and membership of the destination office;
 * Phase 6) and the municipal routing resolver (Phase 8).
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

    // --- The municipal routing resolver (Phase 8) ------------------------------------------

    public function test_the_resolver_routes_a_category_with_exactly_one_usable_municipal_rule(): void
    {
        $office = $this->office();
        $rule = $this->rule($this->infrastructure, $office);

        $decision = $this->routing->municipalDestination($this->infrastructure);

        $this->assertTrue($decision->routed());
        $this->assertNull($decision->problem);
        $this->assertSame([$rule->routing_id, $office->office_id], [$decision->rule->routing_id, $decision->officeId()]);
        $this->assertNull($decision->problemMessage('Infrastructure'));
    }

    public function test_the_resolver_reports_missing_routing_for_every_unusable_case(): void
    {
        $municipal = $this->office();
        $barangayOffice = $this->office('Test Barangay Office', ['barangay_id' => $this->poblacion]);
        $cases = [
            'no rule at all' => fn () => null,
            'only an inactive rule' => fn () => $this->rule($this->infrastructure, $municipal, null, null, ['status' => 'inactive']),
            'only a legacy barangay-specific rule' => fn () => $this->rule($this->infrastructure, $municipal, $this->poblacion),
            'a municipality-wide rule to a barangay office' => fn () => $this->rule($this->infrastructure, $barangayOffice),
            'a rule for another category' => fn () => $this->rule($this->categoryId('Sanitation'), $municipal),
        ];

        foreach ($cases as $label => $arrange) {
            RoutingDestination::query()->delete();
            $arrange();
            $decision = $this->routing->municipalDestination($this->infrastructure);
            $this->assertSame(RoutingDecision::MISSING, $decision->problem, $label);
            $this->assertNull($decision->officeId(), $label);
        }

        RoutingDestination::query()->delete();
        $this->rule($this->infrastructure, $municipal);
        $municipal->update(['status' => 'inactive']);
        $this->assertSame(RoutingDecision::MISSING, $this->routing->municipalDestination($this->infrastructure)->problem, 'inactive office');

        $municipal->update(['status' => 'active']);
        ConcernCategory::whereKey($this->infrastructure)->update(['status' => 'inactive']);
        $this->assertSame(RoutingDecision::MISSING, $this->routing->municipalDestination($this->infrastructure)->problem, 'inactive category');

        $this->assertStringContainsString('No active municipality-wide routing rule sends Infrastructure concerns', $this->routing->municipalDestination($this->infrastructure)->problemMessage('Infrastructure'));
    }

    public function test_the_resolver_never_chooses_between_two_usable_rules(): void
    {
        $first = $this->rule($this->infrastructure, $this->office('Alpha Municipal Office'));
        $this->rule($this->infrastructure, $this->office('Zulu Municipal Office'));

        $decision = $this->routing->municipalDestination($this->infrastructure);

        $this->assertSame(RoutingDecision::AMBIGUOUS, $decision->problem);
        $this->assertNull($decision->rule);
        $this->assertSame(['Alpha Municipal Office', 'Zulu Municipal Office'], $decision->candidates->map(fn (RoutingDestination $r) => $r->office->office_name)->all());
        $this->assertStringContainsString('(Alpha Municipal Office, Zulu Municipal Office)', $decision->problemMessage('Infrastructure'));

        // Once only one rule is usable, the category is routed again.
        $first->update(['status' => 'inactive']);
        $this->assertSame('Zulu Municipal Office', $this->routing->municipalDestination($this->infrastructure)->rule->office->office_name);
    }

    public function test_legacy_barangay_rules_never_route_even_for_their_own_barangay(): void
    {
        $municipal = $this->office('Test Municipal Office');
        $this->rule($this->infrastructure, $municipal);
        $this->rule($this->infrastructure, $this->office('Test Barangay Office', ['barangay_id' => $this->poblacion]), $this->poblacion);
        $this->rule($this->infrastructure, $this->office('Test Second Municipal Office'), $this->labasan);

        $decision = $this->routing->municipalDestination($this->infrastructure);

        $this->assertSame($municipal->office_id, $decision->officeId(), 'Legacy rules are neither used nor counted as ambiguity.');
        $this->assertCount(1, $decision->candidates);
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

    public function test_an_office_without_the_rule_is_not_the_route(): void
    {
        $office = $this->office();
        $unrelated = Office::create(['office_name' => 'Test Unrouted Office']);
        $this->rule($this->infrastructure, $office);

        $this->assertNotSame($unrelated->office_id, $this->routing->municipalDestination($this->infrastructure)->officeId());
        $this->assertSame($office->office_id, $this->routing->municipalDestination($this->infrastructure)->officeId());
    }
}
