<?php

namespace Tests\Feature\Admin;

use App\Http\Requests\Admin\SaveRoutingDestinationRequest;
use App\Models\Barangay;
use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Models\User;
use App\Services\RoutingConfigurationService;
use App\Services\RoutingDecision;

/**
 * Routing configuration (Phase 5) under the automatic routing rules (Phase 8):
 * municipality-wide rules only (RT-3), municipal offices only (D2), one active
 * municipality-wide rule per category (RT-6), and legacy barangay-specific rules
 * that can only be deactivated or annotated (RT-5).
 * All office and personnel names here are test data, not LGU records.
 */
class RoutingDestinationManagementTest extends AdminTestCase
{
    private int $category;

    private int $sanitation;

    private int $poblacion;

    private int $labasan;

    private Office $municipal;

    private Office $barangayOffice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = ConcernCategory::where('category_name', 'Infrastructure')->value('category_id');
        $this->sanitation = ConcernCategory::where('category_name', 'Sanitation')->value('category_id');
        $this->poblacion = Barangay::where('barangay_name', 'Poblacion')->value('barangay_id');
        $this->labasan = Barangay::where('barangay_name', 'Labasan')->value('barangay_id');
        $this->municipal = Office::create(['office_name' => 'Test Municipal Office']);
        $this->barangayOffice = Office::create(['office_name' => 'Test Barangay Office', 'barangay_id' => $this->poblacion]);
    }

    private function personnelIn(Office $office, array $account = []): Personnel
    {
        $user = User::factory()->role(Role::ASSIGNED_PERSONNEL)->create($account);

        return Personnel::create(['user_id' => $user->user_id, 'office_id' => $office->office_id, 'position' => 'Test position']);
    }

    /** A legacy barangay-specific rule as older data may contain it (created directly, bypassing validation). */
    private function legacyRule(array $attributes = []): RoutingDestination
    {
        return RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id, 'barangay_id' => $this->poblacion, ...$attributes]);
    }

    public function test_only_administrators_may_manage_routing(): void
    {
        $rule = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);

        $this->assertOnlyAdministratorsMay('GET', '/api/v1/admin/routing-destinations');
        $this->assertOnlyAdministratorsMay('GET', '/api/v1/admin/routing-destinations/coverage');
        $this->assertOnlyAdministratorsMay('GET', "/api/v1/admin/routing-destinations/preview?category_id={$this->category}");
        $this->assertOnlyAdministratorsMay('POST', '/api/v1/admin/routing-destinations', ['category_id' => $this->sanitation, 'office_id' => $this->municipal->office_id]);
        $this->assertOnlyAdministratorsMay('PATCH', "/api/v1/admin/routing-destinations/{$rule->routing_id}", ['status' => 'inactive']);

        $this->assertSame(1, RoutingDestination::count());
        $this->assertSame('active', $rule->fresh()->status);
    }

    // --- New rules: municipality-wide, municipal offices (RT-3, D2) -------------------------

    public function test_administrator_creates_a_municipality_wide_rule_for_a_municipal_office(): void
    {
        $this->actingAsAdmin();
        $person = $this->personnelIn($this->municipal, ['full_name' => 'Test Default Worker']);

        $this->postJson('/api/v1/admin/routing-destinations', [
            'category_id' => $this->category, 'office_id' => $this->municipal->office_id,
            'personnel_id' => $person->personnel_id, 'notes' => '  Test rule  ',
        ])->assertCreated()
            ->assertJsonPath('data.scope', 'all_barangays')
            ->assertJsonPath('data.legacy', false)
            ->assertJsonPath('data.barangay', null)
            ->assertJsonPath('data.default_personnel.full_name', 'Test Default Worker')
            ->assertJsonPath('data.default_personnel.usable', true)
            ->assertJsonPath('data.notes', 'Test rule')
            ->assertJsonPath('data.usable', true);

        $this->assertSame(1, RoutingDestination::count());
    }

    public function test_barangay_specific_rules_are_no_longer_accepted(): void
    {
        $this->actingAsAdmin();

        foreach ([$this->municipal, $this->barangayOffice] as $office) {
            $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $office->office_id, 'barangay_id' => $this->poblacion])
                ->assertStatus(422)->assertJsonPath('errors.barangay_id.0', SaveRoutingDestinationRequest::BARANGAY_SCOPE_REFUSED);
        }

        // An existing municipality-wide rule cannot be narrowed to one barangay either.
        $rule = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        $this->patchJson("/api/v1/admin/routing-destinations/{$rule->routing_id}", ['barangay_id' => $this->labasan])
            ->assertStatus(422)->assertJsonPath('errors.barangay_id.0', SaveRoutingDestinationRequest::BARANGAY_SCOPE_REFUSED);

        $this->assertSame(1, RoutingDestination::count());
        $this->assertNull($rule->fresh()->barangay_id);
    }

    public function test_barangay_offices_are_not_routing_destinations(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id])
            ->assertStatus(422)->assertJsonPath('errors.office_id.0', SaveRoutingDestinationRequest::MUNICIPAL_OFFICE_ONLY);

        // Moving a rule to a barangay office, or reactivating an old rule that points to one, is refused too.
        $rule = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        $this->patchJson("/api/v1/admin/routing-destinations/{$rule->routing_id}", ['office_id' => $this->barangayOffice->office_id])
            ->assertStatus(422)->assertJsonPath('errors.office_id.0', SaveRoutingDestinationRequest::MUNICIPAL_OFFICE_ONLY);
        $old = RoutingDestination::create(['category_id' => $this->sanitation, 'office_id' => $this->barangayOffice->office_id, 'status' => 'inactive']);
        $this->patchJson("/api/v1/admin/routing-destinations/{$old->routing_id}", ['status' => 'active'])
            ->assertStatus(422)->assertJsonPath('errors.office_id.0', SaveRoutingDestinationRequest::MUNICIPAL_OFFICE_ONLY);

        $this->assertSame([$this->municipal->office_id, 'inactive'], [$rule->fresh()->office_id, $old->fresh()->status]);
    }

    // --- One active municipality-wide rule per category (RT-6) ---------------------------------

    public function test_a_category_can_have_only_one_active_municipality_wide_rule(): void
    {
        $this->actingAsAdmin();
        $other = Office::create(['office_name' => 'Second Test Municipal Office']);
        $first = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        $message = RoutingConfigurationService::singleRuleMessage($first->load('office'));

        // A second active rule, to another office, is refused.
        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $other->office_id])
            ->assertStatus(422)->assertJsonPath('errors.category_id.0', $message);

        // An inactive second rule may exist, but it cannot be activated while the first is active.
        $second = $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $other->office_id, 'status' => 'inactive'])
            ->assertCreated()->json('data.routing_id');
        $this->patchJson("/api/v1/admin/routing-destinations/{$second}", ['status' => 'active'])
            ->assertStatus(422)->assertJsonPath('errors.category_id.0', $message);

        // Moving another category's active rule into this category is refused too.
        $sanitationRule = RoutingDestination::create(['category_id' => $this->sanitation, 'office_id' => $other->office_id]);
        $this->patchJson("/api/v1/admin/routing-destinations/{$sanitationRule->routing_id}", ['category_id' => $this->category])
            ->assertStatus(422)->assertJsonPath('errors.category_id.0', $message);

        // Editing the active rule itself (notes, default personnel) is fine.
        $this->patchJson("/api/v1/admin/routing-destinations/{$first->routing_id}", ['notes' => 'Still the only rule'])->assertOk();

        // After the first is deactivated, the second can take over.
        $this->patchJson("/api/v1/admin/routing-destinations/{$first->routing_id}", ['status' => 'inactive'])->assertOk();
        $this->patchJson("/api/v1/admin/routing-destinations/{$second}", ['status' => 'active'])->assertOk();

        $this->assertSame($other->office_id, app(RoutingConfigurationService::class)->municipalDestination($this->category)->officeId());
        $this->assertSame(1, RoutingDestination::where('category_id', $this->category)->whereNull('barangay_id')->where('status', 'active')->count());
    }

    public function test_an_active_rule_whose_office_was_deactivated_still_blocks_a_second_rule(): void
    {
        $this->actingAsAdmin();
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        $this->municipal->update(['status' => 'inactive']);
        $other = Office::create(['office_name' => 'Second Test Municipal Office']);

        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $other->office_id])
            ->assertStatus(422)->assertJsonValidationErrors('category_id');
    }

    public function test_a_rule_saved_at_the_same_moment_is_caught_under_the_category_lock(): void
    {
        $this->actingAsAdmin();
        $other = Office::create(['office_name' => 'Second Test Municipal Office']);

        // Another administrator's rule appears after the form check, while this request
        // locks the category (simulated when the controller reads the category row).
        $done = false;
        ConcernCategory::retrieved(function (ConcernCategory $category) use (&$done, $other) {
            if (! $done && $category->category_id === $this->category) {
                $done = true;
                RoutingDestination::create(['category_id' => $this->category, 'office_id' => $other->office_id]);
            }
        });

        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $this->municipal->office_id])
            ->assertStatus(422)->assertJsonValidationErrors('category_id');

        // This request's rule was not saved. (In SQLite the simulated rival shares the
        // request's connection and transaction, so it is rolled back with it; the real
        // two-connection race is verified on MySQL by run-routing-verification.sh.)
        $this->assertTrue($done, 'The category row was never read under the lock.');
        $this->assertSame(0, RoutingDestination::where('office_id', $this->municipal->office_id)->count());
    }

    public function test_duplicate_rules_for_the_same_office_are_rejected(): void
    {
        $this->actingAsAdmin();
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id, 'status' => 'inactive']);

        // MySQL's unique index allows this (NULL barangay); validation must not, active or not.
        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $this->municipal->office_id])
            ->assertStatus(422)->assertJsonPath('errors.office_id.0', 'This category already has a rule for this office. Edit or reactivate that rule instead.');

        // Another category may use the same office.
        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->sanitation, 'office_id' => $this->municipal->office_id])->assertCreated();
        $this->assertSame(2, RoutingDestination::count());
    }

    // --- Legacy barangay-specific rules (RT-5) ---------------------------------------------

    public function test_legacy_barangay_rules_can_be_annotated_and_deactivated_but_not_changed_or_reactivated(): void
    {
        $this->actingAsAdmin();
        $legacy = $this->legacyRule(['notes' => 'Old rule']);
        $person = $this->personnelIn($this->municipal);

        $this->getJson('/api/v1/admin/routing-destinations')->assertOk()
            ->assertJsonPath('data.0.routing_id', $legacy->routing_id)
            ->assertJsonPath('data.0.legacy', true)
            ->assertJsonPath('data.0.usable', false);

        $this->patchJson("/api/v1/admin/routing-destinations/{$legacy->routing_id}", ['notes' => 'Reviewed: replace with a municipal rule'])
            ->assertOk()->assertJsonPath('data.notes', 'Reviewed: replace with a municipal rule');

        foreach ([
            ['barangay_id' => null],
            ['barangay_id' => $this->labasan],
            ['category_id' => $this->sanitation],
            ['office_id' => $this->municipal->office_id],
            ['personnel_id' => $person->personnel_id],
        ] as $change) {
            $this->patchJson("/api/v1/admin/routing-destinations/{$legacy->routing_id}", $change)
                ->assertStatus(422)->assertJsonPath('errors.'.array_key_first($change).'.0', SaveRoutingDestinationRequest::LEGACY_RULE_LOCKED);
        }

        $this->patchJson("/api/v1/admin/routing-destinations/{$legacy->routing_id}", ['status' => 'inactive'])
            ->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->patchJson("/api/v1/admin/routing-destinations/{$legacy->routing_id}", ['status' => 'active'])
            ->assertStatus(422)->assertJsonPath('errors.status.0', SaveRoutingDestinationRequest::LEGACY_RULE_NOT_REACTIVATED);

        $fresh = $legacy->fresh();
        $this->assertSame([$this->category, $this->barangayOffice->office_id, $this->poblacion, 'inactive'], [$fresh->category_id, $fresh->office_id, $fresh->barangay_id, $fresh->status]);
        $this->deleteJson("/api/v1/admin/routing-destinations/{$legacy->routing_id}")->assertStatus(405);
        $this->assertSame(1, RoutingDestination::count());
    }

    // --- Validation kept from Phase 5 ---------------------------------------------------------

    public function test_default_personnel_must_be_active_and_in_the_selected_office(): void
    {
        $this->actingAsAdmin();
        $elsewhere = $this->personnelIn(Office::create(['office_name' => 'Test Other Municipal Office']));
        $inactiveRecord = $this->personnelIn($this->municipal);
        $inactiveRecord->update(['status' => 'inactive']);
        $lockedAccount = $this->personnelIn($this->municipal, ['account_status' => 'locked']);

        $base = ['category_id' => $this->category, 'office_id' => $this->municipal->office_id];
        $this->postJson('/api/v1/admin/routing-destinations', [...$base, 'personnel_id' => $elsewhere->personnel_id])
            ->assertStatus(422)->assertJsonPath('errors.personnel_id.0', 'The default personnel must belong to the selected office.');
        foreach ([$inactiveRecord, $lockedAccount] as $person) {
            $this->postJson('/api/v1/admin/routing-destinations', [...$base, 'personnel_id' => $person->personnel_id])
                ->assertStatus(422)->assertJsonPath('errors.personnel_id.0', 'The selected personnel record or account is inactive.');
        }

        $this->assertSame(0, RoutingDestination::count());
    }

    public function test_inactive_categories_and_offices_cannot_be_used_for_new_rules(): void
    {
        $this->actingAsAdmin();
        $inactiveCategory = ConcernCategory::create(['category_name' => 'Test Inactive Category', 'status' => 'inactive']);
        $inactiveOffice = Office::create(['office_name' => 'Test Closed Office', 'status' => 'inactive']);

        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $inactiveCategory->category_id, 'office_id' => $this->municipal->office_id])
            ->assertStatus(422)->assertJsonValidationErrors(['category_id']);
        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $inactiveOffice->office_id])
            ->assertStatus(422)->assertJsonValidationErrors(['office_id']);
        $this->postJson('/api/v1/admin/routing-destinations', [])->assertStatus(422)->assertJsonValidationErrors(['category_id', 'office_id']);
    }

    public function test_a_rule_whose_office_was_deactivated_can_still_be_deactivated(): void
    {
        $this->actingAsAdmin();
        $rule = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        $this->municipal->update(['status' => 'inactive']);

        $this->getJson('/api/v1/admin/routing-destinations')->assertOk()->assertJsonPath('data.0.usable', false);
        $this->patchJson("/api/v1/admin/routing-destinations/{$rule->routing_id}", ['status' => 'inactive'])
            ->assertOk()->assertJsonPath('data.status', 'inactive');
    }

    // --- Coverage and preview -------------------------------------------------------------

    public function test_coverage_shows_routed_missing_and_ambiguous_categories(): void
    {
        $this->actingAsAdmin();
        $person = $this->personnelIn($this->municipal);
        $this->personnelIn($this->municipal, ['account_status' => 'inactive']);
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id, 'personnel_id' => $person->personnel_id]);
        $this->legacyRule();
        RoutingDestination::create(['category_id' => $this->sanitation, 'office_id' => $this->municipal->office_id, 'status' => 'inactive']);
        // Old data with two active municipality-wide rules (the form refuses this today).
        $health = ConcernCategory::where('category_name', 'Health and Welfare')->value('category_id');
        RoutingDestination::create(['category_id' => $health, 'office_id' => $this->municipal->office_id]);
        RoutingDestination::create(['category_id' => $health, 'office_id' => Office::create(['office_name' => 'Test Health Office'])->office_id]);

        $coverage = collect($this->getJson('/api/v1/admin/routing-destinations/coverage')->assertOk()->json('data'))->keyBy('category_name');

        $this->assertCount(5, $coverage);
        $this->assertSame(['routed', [['office_id' => $this->municipal->office_id, 'office_name' => 'Test Municipal Office']], 1, 1, true],
            [$coverage['Infrastructure']['routing_status'], $coverage['Infrastructure']['offices'], $coverage['Infrastructure']['assignable_personnel'], $coverage['Infrastructure']['legacy_barangay_rules'], $coverage['Infrastructure']['covered']]);
        $this->assertSame(['missing', [], null, false], [$coverage['Sanitation']['routing_status'], $coverage['Sanitation']['offices'], $coverage['Sanitation']['assignable_personnel'], $coverage['Sanitation']['covered']], 'Inactive rules do not route.');
        $this->assertSame(['ambiguous', 2, null, false], [$coverage['Health and Welfare']['routing_status'], count($coverage['Health and Welfare']['offices']), $coverage['Health and Welfare']['assignable_personnel'], $coverage['Health and Welfare']['covered']]);
        $this->assertSame('missing', $coverage['Environment']['routing_status']);
    }

    public function test_preview_shows_the_municipal_route_and_ignores_the_barangay_parameter(): void
    {
        $this->actingAsAdmin();
        $person = $this->personnelIn($this->municipal, ['full_name' => 'Test Municipal Worker']);
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id, 'personnel_id' => $person->personnel_id]);
        $this->legacyRule();

        foreach (['', "&barangay_id={$this->poblacion}", "&barangay_id={$this->labasan}"] as $barangay) {
            $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$this->category}{$barangay}")
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.office.office_name', 'Test Municipal Office')
                ->assertJsonPath('data.0.scope', 'all_barangays')
                ->assertJsonPath('data.0.default_personnel.full_name', 'Test Municipal Worker');
        }

        // A default person who becomes inactive is no longer offered.
        $person->update(['status' => 'inactive']);
        $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$this->category}")->assertOk()->assertJsonPath('data.0.default_personnel', null);

        // The old parameter is still validated, so clients get the same errors as before.
        $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$this->category}&barangay_id=99999")->assertStatus(422)->assertJsonValidationErrors('barangay_id');
        $this->getJson('/api/v1/admin/routing-destinations/preview')->assertStatus(422)->assertJsonValidationErrors(['category_id']);
    }

    public function test_preview_shows_missing_and_ambiguous_routing_and_never_a_barangay_destination(): void
    {
        $this->actingAsAdmin();
        $this->legacyRule();
        // A municipality-wide rule pointing to a barangay office (older data) is not a destination either.
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id]);

        $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$this->category}&barangay_id={$this->poblacion}")
            ->assertOk()->assertJsonCount(0, 'data');

        RoutingDestination::create(['category_id' => $this->sanitation, 'office_id' => $this->municipal->office_id]);
        RoutingDestination::create(['category_id' => $this->sanitation, 'office_id' => Office::create(['office_name' => 'Test Second Office'])->office_id]);
        $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$this->sanitation}")
            ->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_the_preview_and_the_resolver_agree(): void
    {
        $this->actingAsAdmin();
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        $resolver = app(RoutingConfigurationService::class);

        foreach ([$this->category, $this->sanitation] as $categoryId) {
            $decision = $resolver->municipalDestination($categoryId);
            $preview = $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$categoryId}&barangay_id={$this->poblacion}")->json('data');
            $this->assertSame($decision->candidates->pluck('office_id')->all(), array_column(array_column($preview, 'office'), 'office_id'));
        }
        $this->assertSame(RoutingDecision::MISSING, $resolver->municipalDestination($this->sanitation)->problem);
    }

    public function test_list_filters(): void
    {
        $this->actingAsAdmin();
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        $this->legacyRule();

        $this->getJson('/api/v1/admin/routing-destinations')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.scope', 'all_barangays');
        $this->getJson('/api/v1/admin/routing-destinations?barangay=all')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/routing-destinations?barangay={$this->poblacion}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/routing-destinations?office_id={$this->municipal->office_id}")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/admin/routing-destinations?barangay=elsewhere')->assertStatus(422);
    }

    public function test_rules_cannot_be_deleted(): void
    {
        $this->actingAsAdmin();
        $rule = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);

        $this->deleteJson("/api/v1/admin/routing-destinations/{$rule->routing_id}")->assertStatus(405);
        $this->assertSame(1, RoutingDestination::count());
    }
}
