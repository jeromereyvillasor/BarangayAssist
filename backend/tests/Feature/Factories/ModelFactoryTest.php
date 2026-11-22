<?php

namespace Tests\Feature\Factories;

use App\Models\Assignment;
use App\Models\Barangay;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\EventRequest;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Models\User;
use App\Services\Concerns\PublicHistoryWording;
use App\Services\EventRequests\EventRequestDecisionService;
use App\Services\ReferenceNumberService;
use App\Services\RoutingConfigurationService;
use App\Support\PhoneNumber;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminTestCase;

/**
 * The model factories (database/factories) must produce records that behave
 * like real submissions and real workflow states, so tests built on them
 * exercise the same paths as production data. All records are test data in
 * the in-memory database.
 */
class ModelFactoryTest extends AdminTestCase
{
    // --- Concerns ---------------------------------------------------------------

    public function test_a_factory_concern_looks_like_a_real_submission(): void
    {
        $concern = Concern::factory()->create();

        $this->assertMatchesRegularExpression(ReferenceNumberService::CONCERN_PATTERN, $concern->reference_no);
        $this->assertSame($concern->contact_number, PhoneNumber::normalize($concern->contact_number));
        $this->assertSame('active', $concern->barangay->status);
        $this->assertSame('submitted', $concern->status);
        $this->assertNull($concern->category_id);
        $this->assertNull($concern->office_id);

        $history = $concern->statusHistory;
        $this->assertCount(1, $history);
        $this->assertNull($history[0]->previous_status);
        $this->assertSame('submitted', $history[0]->new_status);
        $this->assertTrue((bool) $history[0]->is_public);
    }

    public function test_factory_concern_data_passes_the_real_submission_rules(): void
    {
        $concern = Concern::factory()->make();

        $this->post('/api/v1/public/concerns', Arr::only($concern->getAttributes(), [
            'barangay_id', 'submitter_name', 'contact_number', 'contact_email', 'location', 'description',
        ]), ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_a_factory_concern_can_be_tracked_by_the_public(): void
    {
        $concern = Concern::factory()->create();

        $this->postJson('/api/v1/public/concerns/track', [
            'reference_no' => $concern->reference_no,
            'contact_number' => $concern->contact_number,
        ])->assertOk()
            ->assertJsonPath('data.status', 'submitted')
            ->assertJsonCount(1, 'data.timeline');
    }

    public function test_the_for_review_state_matches_the_review_workflow(): void
    {
        $reviewer = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();
        $concern = Concern::factory()->forReview($reviewer)->create();

        $this->assertSame('for_review', $concern->status);
        $this->assertSame('active', $concern->category->status);
        $this->assertSame($reviewer->user_id, $concern->classified_by);
        $this->assertNotNull($concern->classified_at);
        $this->assertNull($concern->office_id);
        $this->assertSame(
            [[null, 'submitted'], ['submitted', 'for_review']],
            $concern->statusHistory->map(fn ($h) => [$h->previous_status, $h->new_status])->all(),
        );
        $this->assertSame(PublicHistoryWording::UNDER_REVIEW, $concern->statusHistory->last()->remarks);
    }

    public function test_the_assigned_state_creates_a_current_assignment_for_the_assignee(): void
    {
        $assignee = Personnel::factory()->create();
        $concern = Concern::factory()->assigned($assignee)->create()->fresh();

        $this->assertSame('assigned', $concern->status);
        $this->assertSame($assignee->office_id, $concern->office_id);
        $this->assertSame($assignee->personnel_id, $concern->currentAssignment->assigned_personnel_id);
        $this->assertSame($concern->classified_by, $concern->currentAssignment->confirmed_by);
        $this->assertSame(['submitted', 'for_review', 'assigned'], $concern->statusHistory->pluck('new_status')->all());
        $this->assertSame(PublicHistoryWording::ASSIGNED, $concern->statusHistory->last()->remarks);

        // The assignee sees it in the staff workspace; other Assigned Personnel do not.
        $this->assertTrue(Concern::visibleTo($assignee->user)->whereKey($concern->concern_id)->exists());
        $this->assertFalse(Concern::visibleTo(Personnel::factory()->create()->user)->whereKey($concern->concern_id)->exists());

        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertOk()->assertJsonPath('data.status', 'assigned');
    }

    public function test_the_assigned_state_creates_an_assignee_when_none_is_given(): void
    {
        $concern = Concern::factory()->assigned()->create()->fresh();

        $assignee = $concern->currentAssignment->personnel;
        $this->assertTrue($assignee->user->hasRole(Role::ASSIGNED_PERSONNEL));
        $this->assertSame($assignee->office_id, $concern->office_id);
    }

    public function test_the_in_progress_and_resolved_states_match_the_status_service(): void
    {
        $assignee = Personnel::factory()->create();
        $inProgress = Concern::factory()->inProgress($assignee)->create()->fresh();
        $resolved = Concern::factory()->resolved($assignee, remarks: 'The canal was cleared by the sanitation team.')->create()->fresh();

        $this->assertSame('in_progress', $inProgress->status);
        $this->assertSame(['submitted', 'for_review', 'assigned', 'in_progress'], $inProgress->statusHistory->pluck('new_status')->all());
        $start = $inProgress->statusHistory->last();
        $this->assertSame(['assigned', PublicHistoryWording::IN_PROGRESS, true, false, $assignee->user_id], [
            $start->previous_status, $start->remarks, $start->is_public, $start->is_resolution, $start->updated_by,
        ]);

        $this->assertSame('resolved', $resolved->status);
        $this->assertSame(['submitted', 'for_review', 'assigned', 'in_progress', 'resolved'], $resolved->statusHistory->pluck('new_status')->all());
        $end = $resolved->statusHistory->last();
        $this->assertSame(['in_progress', 'The canal was cleared by the sanitation team.', true, true, $assignee->user_id], [
            $end->previous_status, $end->remarks, $end->is_public, $end->is_resolution, $end->updated_by,
        ]);
        $this->assertSame(1, $resolved->statusHistory->where('is_resolution', true)->count());

        // Both stay with the same current assignee, who still sees them.
        foreach ([$inProgress, $resolved] as $concern) {
            $this->assertSame($assignee->personnel_id, $concern->currentAssignment->assigned_personnel_id);
            $this->assertTrue(Concern::visibleTo($assignee->user)->whereKey($concern->concern_id)->exists());
        }

        // A factory in-progress concern can be resolved through the real API.
        Sanctum::actingAs($assignee->user);
        $this->postJson("/api/v1/staff/concerns/{$inProgress->concern_id}/status", [
            'status' => 'resolved', 'expected_status' => 'in_progress', 'remarks' => 'The streetlight was replaced.',
        ])->assertOk()->assertJsonPath('data.status', 'resolved');
    }

    public function test_many_factory_concerns_get_unique_reference_numbers(): void
    {
        $references = Concern::factory()->count(25)->create()->pluck('reference_no');

        $this->assertCount(25, $references->unique());
    }

    // --- Event requests -----------------------------------------------------------

    public function test_a_factory_event_request_looks_like_a_real_submission(): void
    {
        $eventRequest = EventRequest::factory()->create()->fresh();
        $limits = config('barangayassist.event_requests');

        $this->assertMatchesRegularExpression(ReferenceNumberService::EVENT_REQUEST_PATTERN, $eventRequest->reference_no);
        $this->assertSame($eventRequest->contact_number, PhoneNumber::normalize($eventRequest->contact_number));
        $this->assertSame('active', $eventRequest->barangay->status);
        $this->assertContains($eventRequest->event_type, $limits['types']);
        $this->assertNotSame($limits['other_type'], $eventRequest->event_type);
        $daysAhead = (int) today()->diffInDays($eventRequest->proposed_date);
        $this->assertGreaterThanOrEqual($limits['min_lead_days'], $daysAhead);
        $this->assertLessThanOrEqual($limits['max_advance_days'], $daysAhead);
        $this->assertLessThanOrEqual($limits['max_attendees'], $eventRequest->expected_attendees);
        $this->assertMatchesRegularExpression('/^\d{2}:\d{2}:00$/', $eventRequest->proposed_start_time);
        $this->assertGreaterThan($eventRequest->proposed_start_time, $eventRequest->proposed_end_time);

        $history = $eventRequest->history;
        $this->assertCount(1, $history);
        $this->assertSame('submitted', $history[0]->decision);
        $this->assertTrue((bool) $history[0]->is_public);
    }

    public function test_factory_event_request_data_passes_the_real_submission_rules(): void
    {
        $eventRequest = EventRequest::factory()->make();
        $data = $eventRequest->getAttributes();

        // The form sends the date as YYYY-MM-DD and the times as HH:MM.
        $this->post('/api/v1/public/event-requests', [
            ...Arr::only($data, [
                'barangay_id', 'organizer_name', 'contact_number', 'contact_email', 'event_title',
                'event_type', 'purpose', 'proposed_venue', 'expected_attendees',
            ]),
            'proposed_date' => $eventRequest->proposed_date->toDateString(),
            'proposed_start_time' => substr($data['proposed_start_time'], 0, 5),
            'proposed_end_time' => substr($data['proposed_end_time'], 0, 5),
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_a_factory_event_request_can_be_decided_through_the_staff_api(): void
    {
        $eventRequest = EventRequest::factory()->create();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $latest = $this->getJson("/api/v1/staff/event-requests/{$eventRequest->event_request_id}")
            ->assertOk()
            ->json('data.latest_history_id');

        $this->postJson("/api/v1/staff/event-requests/{$eventRequest->event_request_id}/decision", [
            'action' => 'start_review',
            'expected_history_id' => $latest,
        ])->assertOk()->assertJsonPath('data.status', 'for_review');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function eventDecisionStates(): array
    {
        return [
            'under review' => ['underReview', 'start_review'],
            'for revision' => ['forRevision', 'request_revision'],
            'approved' => ['approved', 'approve'],
            'rejected' => ['rejected', 'reject'],
        ];
    }

    #[DataProvider('eventDecisionStates')]
    public function test_event_request_decision_states_follow_the_decision_rules(string $state, string $action): void
    {
        $reviewer = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();
        $eventRequest = EventRequest::factory()->{$state}($reviewer)->create();
        $transition = EventRequestDecisionService::TRANSITIONS[$action];
        $latest = $eventRequest->latestHistory;

        $this->assertSame($transition['to'], $eventRequest->status);
        $this->assertContains('submitted', $transition['from']);
        $this->assertSame($transition['decision'], $latest->decision);
        $this->assertSame(['submitted', $transition['to']], [$latest->previous_status, $latest->new_status]);
        $this->assertSame($reviewer->user_id, $latest->reviewed_by);
        $this->assertTrue((bool) $latest->is_public);
        if (in_array($action, EventRequestDecisionService::REMARKS_REQUIRED, true)) {
            $this->assertNotEmpty($latest->remarks);
        }

        $this->postJson('/api/v1/public/event-requests/track', [
            'reference_no' => $eventRequest->reference_no,
            'contact_number' => $eventRequest->contact_number,
        ])->assertOk()
            ->assertJsonPath('data.status', $transition['to'])
            ->assertJsonPath('data.can_resubmit', $transition['to'] === 'for_revision')
            ->assertJsonCount(2, 'data.timeline');
    }

    public function test_the_other_type_state_is_stored_like_a_real_other_type(): void
    {
        $eventRequest = EventRequest::factory()->otherType('Barangay talent show')->create();

        $this->assertSame('Other: Barangay talent show', $eventRequest->event_type);
        $this->postJson('/api/v1/public/event-requests/track', [
            'reference_no' => $eventRequest->reference_no,
            'contact_number' => $eventRequest->contact_number,
        ])->assertOk()
            ->assertJsonPath('data.event_type_option', 'Other')
            ->assertJsonPath('data.event_type_other', 'Barangay talent show');
    }

    // --- Offices and personnel -----------------------------------------------------

    public function test_office_factory_creates_municipal_offices_by_default(): void
    {
        $offices = Office::factory()->count(20)->create();

        $this->assertTrue($offices->every(fn (Office $o) => $o->barangay_id === null && $o->status === 'active'));
        $this->assertCount(20, $offices->pluck('office_name')->unique());
    }

    public function test_office_factory_states(): void
    {
        $barangay = Barangay::where('barangay_name', 'Poblacion')->firstOrFail();

        $this->assertSame($barangay->barangay_id, Office::factory()->inBarangay($barangay)->create()->barangay_id);
        $this->assertSame('inactive', Office::factory()->inactive()->create()->status);
    }

    public function test_personnel_factory_creates_an_assigned_personnel_account_in_an_office(): void
    {
        $personnel = Personnel::factory()->create();

        $this->assertTrue($personnel->user->hasRole(Role::ASSIGNED_PERSONNEL));
        $this->assertSame('active', $personnel->user->account_status);
        $this->assertSame('active', $personnel->status);
        $this->assertNotNull($personnel->office);

        $office = Office::factory()->create();
        $this->assertSame($office->office_id, Personnel::factory()->inOffice($office)->create()->office_id);
        $this->assertSame('inactive', Personnel::factory()->inactive()->create()->status);
    }

    // --- Reviewers: only actors the real workflow accepts -------------------------

    public function test_default_reviewers_are_active_authorized_personnel(): void
    {
        $concern = Concern::factory()->assigned()->create()->fresh();
        $eventRequest = EventRequest::factory()->approved()->create();

        foreach ([$concern->classifiedBy, $concern->currentAssignment->confirmedBy, $eventRequest->latestHistory->reviewer] as $reviewer) {
            $this->assertTrue($reviewer->hasRole(Role::AUTHORIZED_PERSONNEL));
            $this->assertTrue($reviewer->isActive());
        }
    }

    public function test_administrators_may_be_reviewers(): void
    {
        $admin = User::factory()->role(Role::ADMINISTRATOR)->create();

        $this->assertSame($admin->user_id, Concern::factory()->forReview($admin)->create()->classified_by);
        $this->assertSame($admin->user_id, EventRequest::factory()->approved($admin)->create()->latestHistory->reviewed_by);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function invalidReviewers(): array
    {
        return [
            'Assigned Personnel' => [Role::ASSIGNED_PERSONNEL, 'active', 'only Administrators and Authorized Personnel'],
            'resident' => [Role::RESIDENT, 'active', 'only Administrators and Authorized Personnel'],
            'inactive Authorized Personnel' => [Role::AUTHORIZED_PERSONNEL, 'inactive', 'the account is not active'],
            'locked Administrator' => [Role::ADMINISTRATOR, 'locked', 'the account is not active'],
        ];
    }

    #[DataProvider('invalidReviewers')]
    public function test_reviewers_the_workflow_would_refuse_are_rejected(string $role, string $status, string $reason): void
    {
        $reviewer = User::factory()->role($role)->create(['account_status' => $status]);

        $attempts = [
            'concern forReview' => fn () => Concern::factory()->forReview($reviewer),
            'concern assigned' => fn () => Concern::factory()->assigned(null, $reviewer),
            'event underReview' => fn () => EventRequest::factory()->underReview($reviewer),
            'event forRevision' => fn () => EventRequest::factory()->forRevision($reviewer),
            'event approved' => fn () => EventRequest::factory()->approved($reviewer),
            'event rejected' => fn () => EventRequest::factory()->rejected($reviewer),
        ];
        foreach ($attempts as $name => $attempt) {
            $this->assertRefused($attempt, $reason, $name);
        }

        // Refused before anything was written; the reviewer's role is left as it was.
        $this->assertSame(0, Concern::count());
        $this->assertSame(0, EventRequest::count());
        $this->assertTrue($reviewer->fresh()->hasRole($role));
    }

    public function test_an_inactive_category_is_rejected(): void
    {
        $category = ConcernCategory::where('category_name', 'Sanitation')->firstOrFail();
        $category->update(['status' => 'inactive']);

        $this->assertRefused(fn () => Concern::factory()->forReview(null, $category), 'only accepts active categories');
    }

    // --- Assignment: usable routing and eligible personnel -------------------------

    public function test_an_assigned_concern_is_assigned_to_its_categorys_municipal_route(): void
    {
        $concern = Concern::factory()->assigned()->create()->fresh();

        $this->assertSame($concern->office_id, app(RoutingConfigurationService::class)->municipalDestination($concern->category_id)->officeId());

        // The created rule is municipality-wide and names the assignee.
        $rule = RoutingDestination::where('category_id', $concern->category_id)->where('office_id', $concern->office_id)->sole();
        $this->assertNull($rule->barangay_id);
        $this->assertSame($concern->currentAssignment->assigned_personnel_id, $rule->personnel_id);
        $this->assertSame('active', $rule->status);
    }

    public function test_default_assignees_join_the_routed_office_so_many_concerns_share_one_route(): void
    {
        $category = ConcernCategory::where('category_name', 'Sanitation')->firstOrFail();
        $concerns = collect(range(1, 8))->map(fn () => Concern::factory()->assigned()->create(['category_id' => $category->category_id])->fresh());

        $this->assertSame(1, $concerns->pluck('office_id')->unique()->count());
        $this->assertSame(1, RoutingDestination::where('category_id', $category->category_id)->count());
        $this->assertSame(8, $concerns->map(fn (Concern $c) => $c->currentAssignment->assigned_personnel_id)->unique()->count());
    }

    public function test_an_existing_usable_rule_is_reused(): void
    {
        $assignee = Personnel::factory()->create();
        $categoryId = ConcernCategory::where('category_name', 'Sanitation')->value('category_id');
        RoutingDestination::create(['category_id' => $categoryId, 'office_id' => $assignee->office_id, 'barangay_id' => null, 'status' => 'active']);

        Concern::factory()->assigned($assignee)->create(['category_id' => $categoryId]);

        $this->assertSame(1, RoutingDestination::count());
    }

    public function test_a_category_routed_elsewhere_is_replaced_by_one_routed_to_the_assignee(): void
    {
        $sanitation = ConcernCategory::where('category_name', 'Sanitation')->value('category_id');
        $environment = ConcernCategory::where('category_name', 'Environment')->value('category_id');
        $elsewhere = Office::factory()->create();
        RoutingDestination::create(['category_id' => $sanitation, 'office_id' => $elsewhere->office_id]);
        $assignee = Personnel::factory()->create();
        RoutingDestination::create(['category_id' => $environment, 'office_id' => $assignee->office_id]);

        $concern = Concern::factory()->assigned($assignee)->create(['category_id' => $sanitation])->fresh();

        // The existing routing configuration is unchanged; the concern uses the category routed to the assignee.
        $this->assertSame([$environment, $assignee->office_id], [$concern->category_id, $concern->office_id]);
        $this->assertSame(2, RoutingDestination::count());
        $this->assertSame($elsewhere->office_id, app(RoutingConfigurationService::class)->municipalDestination($sanitation)->officeId());
    }

    public function test_an_inactive_municipal_rule_is_not_worked_around(): void
    {
        // An administrator made the rule inactive: the factory does not add another one.
        $assignee = Personnel::factory()->create();
        $categoryId = ConcernCategory::where('category_name', 'Sanitation')->value('category_id');
        $general = RoutingDestination::create(['category_id' => $categoryId, 'office_id' => $assignee->office_id, 'barangay_id' => null, 'status' => 'inactive']);

        $this->assertRefused(
            fn () => Concern::factory()->assigned($assignee)->create(['category_id' => $categoryId]),
            'exists but is not usable',
        );

        $this->assertSame([$general->routing_id], RoutingDestination::pluck('routing_id')->all());
        $this->assertSame('inactive', $general->fresh()->status);
        $this->assertSame(0, Concern::count());
    }

    public function test_legacy_barangay_rules_are_ignored_and_never_changed(): void
    {
        $assignee = Personnel::factory()->create();
        $categoryId = ConcernCategory::where('category_name', 'Sanitation')->value('category_id');
        $legacy = RoutingDestination::create(['category_id' => $categoryId, 'office_id' => $assignee->office_id, 'barangay_id' => $this->barangayId('Tawas'), 'status' => 'inactive']);

        $concern = Concern::factory()->assigned($assignee)->create(['category_id' => $categoryId, 'barangay_id' => $this->barangayId('Poblacion')]);

        $this->assertSame('assigned', $concern->fresh()->status);
        $this->assertTrue(RoutingDestination::where('category_id', $categoryId)->whereNull('barangay_id')->where('status', 'active')->exists());
        $this->assertSame(['inactive', $this->barangayId('Tawas')], [$legacy->fresh()->status, $legacy->fresh()->barangay_id]);
    }

    public function test_barangay_offices_cannot_receive_concerns(): void
    {
        $tawasOffice = Office::factory()->inBarangay($this->barangayId('Tawas'))->create();
        $assignee = Personnel::factory()->inOffice($tawasOffice)->create();

        foreach (['Poblacion', 'Tawas'] as $barangay) {
            $this->assertRefused(
                fn () => Concern::factory()->assigned($assignee)->create(['barangay_id' => $this->barangayId($barangay)]),
                'Only municipal offices are routing destinations',
                $barangay,
            );
        }
        $this->assertSame(0, RoutingDestination::count());
        $this->assertSame(0, Concern::count());
    }

    private function barangayId(string $name): int
    {
        return Barangay::where('barangay_name', $name)->value('barangay_id');
    }

    // --- Atomic creation ----------------------------------------------------------

    /** Tables a concern and its states write to. */
    private const CONCERN_TABLES = ['concerns', 'concern_status_history', 'assignments', 'routing_destinations', 'personnel', 'offices', 'users'];

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        return collect(self::CONCERN_TABLES)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
    }

    /**
     * An assignee whose office has an inactive (unusable) municipality-wide rule for
     * Sanitation, so assigned() is refused for Sanitation after the concern is inserted.
     *
     * @return array{0: Personnel, 1: int}
     */
    private function blockedRoute(): array
    {
        $assignee = Personnel::factory()->create();
        $categoryId = ConcernCategory::where('category_name', 'Sanitation')->value('category_id');
        RoutingDestination::create(['category_id' => $categoryId, 'office_id' => $assignee->office_id, 'barangay_id' => null, 'status' => 'inactive']);

        return [$assignee, $categoryId];
    }

    public function test_a_failed_assigned_creation_leaves_no_partial_records(): void
    {
        [$assignee, $categoryId] = $this->blockedRoute();
        $before = $this->rowCounts();

        // The refusal happens after the concern, its reviewer, and two history rows were written.
        $this->assertRefused(
            fn () => Concern::factory()->assigned($assignee)->create(['category_id' => $categoryId]),
            'exists but is not usable',
        );

        $this->assertSame($before, $this->rowCounts());
    }

    public function test_a_failed_batch_creation_is_rolled_back_completely(): void
    {
        [$assignee, $blockedCategory] = $this->blockedRoute();
        $usableCategory = ConcernCategory::where('category_name', 'Infrastructure')->value('category_id');
        $before = $this->rowCounts();

        // The first concern would be fully created (with a new routing rule and an
        // assignment) before the second one is refused.
        $this->assertRefused(
            fn () => Concern::factory()->count(2)->assigned($assignee)
                ->sequence(['category_id' => $usableCategory], ['category_id' => $blockedCategory])
                ->create(),
            'exists but is not usable',
        );

        $this->assertSame($before, $this->rowCounts());

        // The test's own transaction is intact: creation still works afterwards.
        $concern = Concern::factory()->assigned($assignee)->create(['category_id' => $usableCategory]);
        $this->assertSame('assigned', $concern->fresh()->status);
        $this->assertSame(1, $concern->assignments()->count());
    }

    /** @return array<string, array{0: \Closure(): Personnel, 1: string}> */
    public static function ineligiblePersonnel(): array
    {
        return [
            'inactive personnel record' => [fn () => Personnel::factory()->inactive()->create(), 'record is inactive'],
            'inactive office' => [fn () => Personnel::factory()->inOffice(Office::factory()->inactive()->create())->create(), 'office is inactive'],
            'inactive account' => [fn () => Personnel::factory()->create(['user_id' => User::factory()->role(Role::ASSIGNED_PERSONNEL)->create(['account_status' => 'inactive'])]), 'account is not active'],
            'resident account' => [fn () => Personnel::factory()->create(['user_id' => User::factory()->role(Role::RESIDENT)]), 'can be assigned'],
        ];
    }

    #[DataProvider('ineligiblePersonnel')]
    public function test_personnel_the_review_would_refuse_cannot_be_assigned(\Closure $makePersonnel, string $problem): void
    {
        $personnel = $makePersonnel();

        // The message comes from RoutingConfigurationService::assignmentProblem().
        $this->assertRefused(fn () => Concern::factory()->assigned($personnel), $problem);
        $this->assertSame(0, Concern::count());
    }

    // --- Event request dates ---------------------------------------------------------

    /** @return array<string, array{0: int, 1: int}> */
    public static function dateLimits(): array
    {
        return [
            'interim limits 3 / 365' => [3, 365],
            'no lead time 0 / 365' => [0, 365],
            'minimum beyond two months 100 / 365' => [100, 365],
            'narrow window 3 / 5' => [3, 5],
            'single day 10 / 10' => [10, 10],
            'today only 0 / 0' => [0, 0],
        ];
    }

    #[DataProvider('dateLimits')]
    public function test_proposed_dates_always_respect_the_configured_limits(int $minLead, int $maxAdvance): void
    {
        config(['barangayassist.event_requests.min_lead_days' => $minLead, 'barangayassist.event_requests.max_advance_days' => $maxAdvance]);
        $earliest = today()->addDays($minLead)->toDateString();
        $latest = today()->addDays($maxAdvance)->toDateString();

        foreach (EventRequest::factory()->count(40)->make() as $eventRequest) {
            $date = $eventRequest->proposed_date->toDateString();
            $this->assertGreaterThanOrEqual($earliest, $date);
            $this->assertLessThanOrEqual($latest, $date);
        }

        // The real form accepts a factory date under the same limits.
        $sample = EventRequest::factory()->make();
        $this->post('/api/v1/public/event-requests', [
            ...Arr::only($sample->getAttributes(), ['barangay_id', 'organizer_name', 'contact_number', 'event_title', 'event_type', 'purpose', 'proposed_venue', 'expected_attendees']),
            'proposed_date' => $sample->proposed_date->toDateString(),
            'proposed_start_time' => '08:00',
        ], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_impossible_date_limits_stop_the_factory(): void
    {
        config(['barangayassist.event_requests.min_lead_days' => 30, 'barangayassist.event_requests.max_advance_days' => 10]);

        $this->assertRefused(fn () => EventRequest::factory()->make(), 'min_lead_days (30) is greater than max_advance_days (10)');
    }

    private function assertRefused(callable $attempt, string $messagePart, string $label = ''): void
    {
        try {
            $attempt();
        } catch (LogicException $e) {
            $this->assertStringContainsString($messagePart, $e->getMessage(), $label);

            return;
        }

        $this->fail(trim("{$label}: expected the factory to refuse ({$messagePart})."));
    }

    // --- Reference data -----------------------------------------------------------

    public function test_factories_explain_when_the_reference_data_is_missing(): void
    {
        Barangay::query()->update(['status' => 'inactive']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Seed DatabaseSeeder');

        Concern::factory()->create();
    }
}
