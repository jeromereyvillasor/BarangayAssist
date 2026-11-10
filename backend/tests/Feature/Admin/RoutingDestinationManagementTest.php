<?php

namespace Tests\Feature\Admin;

use App\Models\Barangay;
use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Models\User;
use App\Services\RoutingConfigurationService;

/** All office and personnel names here are test data, not LGU records. */
class RoutingDestinationManagementTest extends AdminTestCase
{
    private int $category;

    private int $poblacion;

    private int $labasan;

    private Office $municipal;

    private Office $barangayOffice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->category = ConcernCategory::where('category_name', 'Infrastructure')->value('category_id');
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

    public function test_only_administrators_may_manage_routing(): void
    {
        $rule = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);

        $this->assertOnlyAdministratorsMay('GET', '/api/v1/admin/routing-destinations');
        $this->assertOnlyAdministratorsMay('GET', '/api/v1/admin/routing-destinations/coverage');
        $this->assertOnlyAdministratorsMay('GET', "/api/v1/admin/routing-destinations/preview?category_id={$this->category}");
        $this->assertOnlyAdministratorsMay('POST', '/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id, 'barangay_id' => $this->poblacion]);
        $this->assertOnlyAdministratorsMay('PATCH', "/api/v1/admin/routing-destinations/{$rule->routing_id}", ['status' => 'inactive']);

        $this->assertSame(1, RoutingDestination::count());
        $this->assertSame('active', $rule->fresh()->status);
    }

    public function test_administrator_creates_all_barangay_and_barangay_specific_rules(): void
    {
        $this->actingAsAdmin();
        $person = $this->personnelIn($this->municipal, ['full_name' => 'Test Default Worker']);

        $this->postJson('/api/v1/admin/routing-destinations', [
            'category_id' => $this->category, 'office_id' => $this->municipal->office_id,
            'personnel_id' => $person->personnel_id, 'notes' => '  Test rule  ',
        ])->assertCreated()
            ->assertJsonPath('data.scope', 'all_barangays')
            ->assertJsonPath('data.barangay', null)
            ->assertJsonPath('data.default_personnel.full_name', 'Test Default Worker')
            ->assertJsonPath('data.default_personnel.usable', true)
            ->assertJsonPath('data.notes', 'Test rule')
            ->assertJsonPath('data.usable', true);

        $this->postJson('/api/v1/admin/routing-destinations', [
            'category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id, 'barangay_id' => $this->poblacion,
        ])->assertCreated()->assertJsonPath('data.scope', 'barangay')->assertJsonPath('data.barangay.barangay_name', 'Poblacion');

        $this->assertSame(2, RoutingDestination::count());
    }

    public function test_duplicate_rules_are_rejected_including_every_barangay_rules(): void
    {
        $this->actingAsAdmin();
        $allBarangays = ['category_id' => $this->category, 'office_id' => $this->municipal->office_id];
        $forLabasan = [...$allBarangays, 'barangay_id' => $this->labasan];

        $this->postJson('/api/v1/admin/routing-destinations', $allBarangays)->assertCreated();
        // MySQL's unique index allows this (NULL barangay); validation must not.
        $this->postJson('/api/v1/admin/routing-destinations', $allBarangays)
            ->assertStatus(422)->assertJsonPath('errors.office_id.0', 'This category is already routed to this office for every barangay.');

        $this->postJson('/api/v1/admin/routing-destinations', $forLabasan)->assertCreated();
        $this->postJson('/api/v1/admin/routing-destinations', $forLabasan)
            ->assertStatus(422)->assertJsonPath('errors.office_id.0', 'This category is already routed to this office for the selected barangay.');

        // A category may still go to more than one office.
        $other = Office::create(['office_name' => 'Second Test Municipal Office']);
        $this->postJson('/api/v1/admin/routing-destinations', [...$allBarangays, 'office_id' => $other->office_id])->assertCreated();

        $this->assertSame(3, RoutingDestination::count());
    }

    public function test_an_update_cannot_create_a_duplicate(): void
    {
        $this->actingAsAdmin();
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        $second = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id, 'barangay_id' => $this->labasan]);

        $this->patchJson("/api/v1/admin/routing-destinations/{$second->routing_id}", ['barangay_id' => null])->assertStatus(422);
        $this->patchJson("/api/v1/admin/routing-destinations/{$second->routing_id}", ['notes' => 'Still fine'])->assertOk();
    }

    public function test_a_barangay_office_only_receives_its_own_barangays_concerns(): void
    {
        $this->actingAsAdmin();
        $message = 'A barangay office can only receive concerns from its own barangay. Select that barangay, or choose a municipal office.';

        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id])
            ->assertStatus(422)->assertJsonPath('errors.barangay_id.0', $message);
        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id, 'barangay_id' => $this->labasan])
            ->assertStatus(422)->assertJsonPath('errors.barangay_id.0', $message);
    }

    public function test_default_personnel_must_be_active_and_in_the_selected_office(): void
    {
        $this->actingAsAdmin();
        $elsewhere = $this->personnelIn($this->barangayOffice);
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

    public function test_inactive_categories_offices_and_barangays_cannot_be_used_for_new_rules(): void
    {
        $this->actingAsAdmin();
        $inactiveCategory = ConcernCategory::create(['category_name' => 'Test Inactive Category', 'status' => 'inactive']);
        $inactiveOffice = Office::create(['office_name' => 'Test Closed Office', 'status' => 'inactive']);
        Barangay::whereKey($this->labasan)->update(['status' => 'inactive']);

        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $inactiveCategory->category_id, 'office_id' => $this->municipal->office_id])
            ->assertStatus(422)->assertJsonValidationErrors(['category_id']);
        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $inactiveOffice->office_id])
            ->assertStatus(422)->assertJsonValidationErrors(['office_id']);
        $this->postJson('/api/v1/admin/routing-destinations', ['category_id' => $this->category, 'office_id' => $this->municipal->office_id, 'barangay_id' => $this->labasan])
            ->assertStatus(422)->assertJsonValidationErrors(['barangay_id']);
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

    public function test_coverage_shows_which_categories_have_usable_routes(): void
    {
        $this->actingAsAdmin();
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id, 'barangay_id' => $this->poblacion]);
        $sanitation = ConcernCategory::where('category_name', 'Sanitation')->value('category_id');
        RoutingDestination::create(['category_id' => $sanitation, 'office_id' => $this->municipal->office_id, 'status' => 'inactive']);

        $coverage = collect($this->getJson('/api/v1/admin/routing-destinations/coverage')->assertOk()->json('data'))->keyBy('category_name');

        $this->assertTrue($coverage['Infrastructure']['covered']);
        $this->assertSame(1, $coverage['Infrastructure']['all_barangay_rules']);
        $this->assertSame(1, $coverage['Infrastructure']['barangay_specific_rules']);
        $this->assertFalse($coverage['Sanitation']['covered'], 'Inactive rules do not count as coverage.');
        $this->assertCount(5, $coverage);
    }

    public function test_preview_puts_barangay_specific_rules_first_and_skips_unusable_ones(): void
    {
        $this->actingAsAdmin();
        $person = $this->personnelIn($this->barangayOffice, ['full_name' => 'Test Barangay Worker']);
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id, 'barangay_id' => $this->poblacion, 'personnel_id' => $person->personnel_id]);
        $closed = Office::create(['office_name' => 'Test Closed Office']);
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $closed->office_id]);
        $closed->update(['status' => 'inactive']);

        $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$this->category}&barangay_id={$this->poblacion}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.office.office_name', 'Test Barangay Office')
            ->assertJsonPath('data.0.scope', 'barangay')
            ->assertJsonPath('data.0.default_personnel.full_name', 'Test Barangay Worker')
            ->assertJsonPath('data.1.office.office_name', 'Test Municipal Office')
            ->assertJsonPath('data.1.scope', 'all_barangays');

        // Another barangay only gets the every-barangay rule.
        $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$this->category}&barangay_id={$this->labasan}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.office.office_name', 'Test Municipal Office');

        // A default person who becomes inactive is no longer offered.
        $person->update(['status' => 'inactive']);
        $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$this->category}&barangay_id={$this->poblacion}")
            ->assertOk()->assertJsonPath('data.0.default_personnel', null);

        $this->getJson('/api/v1/admin/routing-destinations/preview')->assertStatus(422)->assertJsonValidationErrors(['category_id']);
    }

    public function test_rules_scoped_to_an_inactive_barangay_are_not_usable_anywhere(): void
    {
        $this->actingAsAdmin();
        $labasanOffice = Office::create(['office_name' => 'Test Labasan Office', 'barangay_id' => $this->labasan]);
        $municipalRule = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        $labasanRule = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $labasanOffice->office_id, 'barangay_id' => $this->labasan]);

        // While Labasan is active, its barangay rule is used and listed first.
        $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$this->category}&barangay_id={$this->labasan}")
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.office.office_name', 'Test Labasan Office');

        Barangay::whereKey($this->labasan)->update(['status' => 'inactive']);

        // Preview: only the municipality-wide rule remains.
        $this->getJson("/api/v1/admin/routing-destinations/preview?category_id={$this->category}&barangay_id={$this->labasan}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.office.office_name', 'Test Municipal Office');

        // Coverage: the barangay rule no longer counts; the municipality-wide one still does.
        $coverage = collect($this->getJson('/api/v1/admin/routing-destinations/coverage')->json('data'))->keyBy('category_id');
        $this->assertSame(0, $coverage[$this->category]['barangay_specific_rules']);
        $this->assertSame(1, $coverage[$this->category]['all_barangay_rules']);
        $this->assertTrue($coverage[$this->category]['covered']);

        // Usable flag in the rule list.
        $rules = collect($this->getJson('/api/v1/admin/routing-destinations')->json('data'))->keyBy('routing_id');
        $this->assertFalse($rules[$labasanRule->routing_id]['usable']);
        $this->assertSame('inactive', $rules[$labasanRule->routing_id]['barangay']['status']);
        $this->assertTrue($rules[$municipalRule->routing_id]['usable']);

        // The service used by Phase 6 agrees.
        $destinations = app(RoutingConfigurationService::class)->destinationsFor($this->category, $this->labasan);
        $this->assertSame([$this->municipal->office_id], $destinations->pluck('office_id')->all());
    }

    public function test_barangay_rules_for_active_barangays_stay_usable(): void
    {
        $this->actingAsAdmin();
        $rule = RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id, 'barangay_id' => $this->poblacion]);
        Barangay::whereKey($this->labasan)->update(['status' => 'inactive']); // an unrelated barangay

        $this->getJson('/api/v1/admin/routing-destinations')->assertOk()
            ->assertJsonPath('data.0.routing_id', $rule->routing_id)
            ->assertJsonPath('data.0.usable', true)
            ->assertJsonPath('data.0.barangay.status', 'active');
    }

    public function test_the_routing_service_matches_the_preview(): void
    {
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);

        $destinations = app(RoutingConfigurationService::class)->destinationsFor($this->category, $this->labasan);

        $this->assertCount(1, $destinations);
        $this->assertSame($this->municipal->office_id, $destinations->first()->office_id);
    }

    public function test_list_filters(): void
    {
        $this->actingAsAdmin();
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->municipal->office_id]);
        RoutingDestination::create(['category_id' => $this->category, 'office_id' => $this->barangayOffice->office_id, 'barangay_id' => $this->poblacion]);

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
