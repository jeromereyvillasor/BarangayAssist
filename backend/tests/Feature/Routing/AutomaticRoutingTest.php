<?php

namespace Tests\Feature\Routing;

use App\Models\AiClassification;
use App\Models\Assignment;
use App\Models\Concern;
use App\Models\ConcernStatusHistory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Services\Concerns\ConcernClassificationService;
use App\Services\Concerns\ConcernReviewService;
use App\Services\RoutingDecision;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Feature\Concerns\ConcernTestHelpers;
use Tests\Feature\Review\ReviewFixtures;

/**
 * Automatic concern routing (Phase 8; REQUIREMENTS_SPECIFICATION.md section 5 and
 * decisions Q1, Q2, Q7): the human-confirmed category is routed to exactly one
 * municipal office, stored in concerns.office_id while the concern stays For
 * Review; missing or ambiguous routing is recorded internally and blocks
 * assignment; assignment is possible only to the routed office; residents see
 * the office only once the concern is assigned.
 * All offices and personnel here are test data, not LGU records.
 */
class AutomaticRoutingTest extends AdminTestCase
{
    use ConcernTestHelpers, ReviewFixtures;

    private Concern $concern;

    private int $infrastructure;

    private int $sanitation;

    private Office $roads;

    private Office $waste;

    private Personnel $roadsWorker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->submitConcern()->assertCreated();
        $this->concern = Concern::sole();
        $this->infrastructure = $this->categoryId('Infrastructure');
        $this->sanitation = $this->categoryId('Sanitation');
        $this->roads = $this->office('Test Roads Office');
        $this->waste = $this->office('Test Waste Office');
        $this->roadsWorker = $this->personnelIn($this->roads, Role::ASSIGNED_PERSONNEL, ['full_name' => 'Test Roads Worker']);
        $this->rule($this->infrastructure, $this->roads, null, $this->roadsWorker);
        $this->rule($this->sanitation, $this->waste);
    }

    private function review(array $data): TestResponse
    {
        return $this->postJson("/api/v1/staff/concerns/{$this->concern->concern_id}/review", ['ai_id' => $this->latestAiId(), ...$data]);
    }

    private function latestAiId(): ?int
    {
        return AiClassification::where('concern_id', $this->concern->concern_id)->max('ai_id');
    }

    private function analyse(int $categoryId): void
    {
        $this->useFakeClassifier()->respondWith(['category_id' => $categoryId, 'confidence' => 0.9]);
        app(ConcernClassificationService::class)->analyse($this->concern->concern_id);
    }

    /** @return array<int, string> */
    private function routingEntries(): array
    {
        return ConcernStatusHistory::where('concern_id', $this->concern->concern_id)->where('remarks', 'like', 'ROUTING_%')->orderBy('history_id')->pluck('remarks')->all();
    }

    // --- Routing on confirmation ----------------------------------------------------------

    public function test_the_confirmed_category_is_routed_without_creating_an_assignment(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->review(['category_id' => $this->infrastructure])
            ->assertOk()
            ->assertJsonPath('data.status', 'for_review')
            ->assertJsonPath('data.office', 'Test Roads Office')
            ->assertJsonPath('data.routing', ['status' => 'routed', 'office' => 'Test Roads Office', 'problem' => null, 'message' => null])
            ->assertJsonPath('data.assignment', null)
            ->assertJsonPath('data.permissions.can_review', true);

        $this->assertSame([$this->roads->office_id, 'for_review'], [$this->concern->fresh()->office_id, $this->concern->fresh()->status]);
        $this->assertSame(0, Assignment::count());
        $this->assertSame([], $this->routingEntries());
        $summary = ConcernStatusHistory::where('is_public', false)->sole()->remarks;
        $this->assertStringContainsString('Routed to: Test Roads Office (municipality-wide rule #', $summary);
    }

    public function test_an_ai_suggestion_alone_never_routes_the_concern(): void
    {
        $this->analyse($this->infrastructure);

        $ai = AiClassification::sole();
        $this->assertSame($this->roads->office_id, $ai->suggested_office_id, 'the suggestion names the route, for information only');
        $concern = $this->concern->fresh();
        $this->assertSame(['for_review', null, null, 0], [$concern->status, $concern->category_id, $concern->office_id, Assignment::count()]);

        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")->assertOk()->assertJsonPath('data.routing', null);
    }

    public function test_a_corrected_category_is_routed_by_the_correction_not_the_suggestion(): void
    {
        $this->analyse($this->infrastructure);
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->review(['category_id' => $this->sanitation, 'remarks' => 'This is uncollected garbage.'])
            ->assertOk()->assertJsonPath('data.office', 'Test Waste Office');

        $this->assertSame($this->waste->office_id, $this->concern->fresh()->office_id);
    }

    public function test_reclassification_reroutes_and_never_keeps_a_stale_office(): void
    {
        $environment = $this->categoryId('Environment');
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->review(['category_id' => $this->infrastructure])->assertOk();
        $this->assertSame($this->roads->office_id, $this->concern->fresh()->office_id);

        $this->review(['category_id' => $this->sanitation])->assertOk();
        $this->assertSame($this->waste->office_id, $this->concern->fresh()->office_id);

        // No route for Environment: the earlier office is cleared and the problem recorded.
        $this->review(['category_id' => $environment])->assertOk()->assertJsonPath('data.routing.status', 'missing');
        $this->assertNull($this->concern->fresh()->office_id);
        $this->assertCount(1, $this->routingEntries());
        $this->assertStringStartsWith('ROUTING_MISSING: No active municipality-wide routing rule sends Environment concerns', $this->routingEntries()[0]);

        // And back to a routed category.
        $this->review(['category_id' => $this->infrastructure])->assertOk()->assertJsonPath('data.routing.status', 'routed');
        $this->assertSame($this->roads->office_id, $this->concern->fresh()->office_id);
    }

    public function test_ambiguous_routing_is_recorded_and_no_office_is_chosen(): void
    {
        $this->rule($this->infrastructure, $this->office('Test Second Roads Office'));
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->review(['category_id' => $this->infrastructure])
            ->assertOk()
            ->assertJsonPath('data.office', null)
            ->assertJsonPath('data.routing.status', 'ambiguous')
            ->assertJsonPath('data.routing.problem', RoutingDecision::AMBIGUOUS)
            ->assertJsonPath('data.routing.message', fn (string $m) => str_contains($m, '(Test Roads Office, Test Second Roads Office)'));

        $this->assertNull($this->concern->fresh()->office_id);
        $this->assertStringStartsWith('ROUTING_AMBIGUOUS: Infrastructure has more than one active municipality-wide routing rule', $this->routingEntries()[0]);
    }

    public function test_a_routing_problem_is_not_recorded_again_while_nothing_changes(): void
    {
        $environment = $this->categoryId('Environment');
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->review(['category_id' => $environment])->assertOk();
        $this->review(['category_id' => $environment, 'remarks' => 'Confirmed again.'])->assertOk();
        $this->assertCount(1, $this->routingEntries(), 'same problem, same category, still unrouted');

        // The configuration changes into an ambiguous one: that is new information.
        $this->rule($environment, $this->office('Test Environment Office'));
        $this->rule($environment, $this->office('Test Second Environment Office'));
        $this->review(['category_id' => $environment])->assertOk();
        $this->assertCount(2, $this->routingEntries());

        // Routed, then missing again: recorded again, because the state changed in between.
        RoutingDestination::where('category_id', $environment)->orderByDesc('routing_id')->first()->update(['status' => 'inactive']);
        $this->review(['category_id' => $environment])->assertOk()->assertJsonPath('data.routing.status', 'routed');
        RoutingDestination::where('category_id', $environment)->update(['status' => 'inactive']);
        $this->review(['category_id' => $environment])->assertOk();
        $this->assertCount(3, $this->routingEntries());
    }

    public function test_routing_problems_are_logged_with_identifiers_only(): void
    {
        Log::spy();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->review(['category_id' => $this->categoryId('Environment')])->assertOk();

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
            $this->assertSame('Concern routing problem recorded.', $message);
            $this->assertSame(['concern_id', 'category_id', 'reason', 'candidate_routing_ids'], array_keys($context));
            $this->assertSame(RoutingDecision::MISSING, $context['reason']);

            return true;
        });
    }

    // --- Assignment only to the routed office (Q2) -------------------------------------------

    public function test_personnel_of_the_routed_office_can_be_assigned(): void
    {
        $reviewer = $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->review(['category_id' => $this->infrastructure, 'office_id' => $this->roads->office_id, 'personnel_id' => $this->roadsWorker->personnel_id])
            ->assertOk()
            ->assertJsonPath('data.status', 'assigned')
            ->assertJsonPath('data.office', 'Test Roads Office')
            ->assertJsonPath('data.assignment.personnel', 'Test Roads Worker');

        $assignment = Assignment::sole();
        $this->assertSame([$this->roadsWorker->personnel_id, $reviewer->user_id, true], [$assignment->assigned_personnel_id, $assignment->confirmed_by, $assignment->is_current]);
    }

    public function test_another_office_cannot_be_chosen(): void
    {
        $wasteWorker = $this->personnelIn($this->waste);
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->review(['category_id' => $this->infrastructure, 'office_id' => $this->waste->office_id, 'personnel_id' => $wasteWorker->personnel_id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.office_id.0', 'Infrastructure concerns are routed to Test Roads Office. Assign personnel from that office.');

        $this->review(['category_id' => $this->infrastructure, 'office_id' => $this->roads->office_id, 'personnel_id' => $wasteWorker->personnel_id])
            ->assertUnprocessable()
            ->assertJsonPath('errors.personnel_id.0', 'The selected personnel do not belong to the selected office.');

        $this->assertSame([0, null], [Assignment::count(), $this->concern->fresh()->category_id]);
    }

    /** @return array<string, array{0: \Closure(self): int, 1: string, 2: string}> */
    public static function unresolvedRouting(): array
    {
        return [
            'missing' => [fn (self $t) => $t->categoryId('Environment'), RoutingDecision::MISSING, 'An administrator must configure one before this concern can be assigned.'],
            'ambiguous' => [function (self $t) {
                $t->rule($t->infrastructure, $t->office('Test Second Roads Office'));

                return $t->infrastructure;
            }, RoutingDecision::AMBIGUOUS, 'The system does not choose between them.'],
        ];
    }

    /**
     * Confirm and assign in one request while routing is missing or ambiguous: the
     * confirmed category and the routing problem are kept, the concern stays For
     * Review, no one is assigned, and the reviewer gets a 422 explaining that routing
     * must be resolved first. Repeating the request records nothing new.
     *
     * @param  \Closure(self): int  $arrange
     */
    #[DataProvider('unresolvedRouting')]
    public function test_confirm_and_assign_with_unresolved_routing_keeps_the_category_and_refuses_the_assignment(\Closure $arrange, string $problem, string $reason): void
    {
        $categoryId = $arrange($this);
        $reviewer = $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $request = ['category_id' => $categoryId, 'office_id' => $this->roads->office_id, 'personnel_id' => $this->roadsWorker->personnel_id];

        $this->review($request)
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('errors.office_id.0', fn (string $m) => str_contains($m, $reason) && str_contains($m, ConcernReviewService::CATEGORY_SAVED_NOT_ASSIGNED));

        $concern = $this->concern->fresh();
        $this->assertSame([$categoryId, null, 'for_review', $reviewer->user_id], [$concern->category_id, $concern->office_id, $concern->status, $concern->classified_by], 'the confirmation is committed');
        $this->assertSame(0, Assignment::count());
        $this->assertCount(1, $this->routingEntries());
        $this->assertStringStartsWith("{$problem}: ", $this->routingEntries()[0]);
        $this->assertStringContainsString('An assignment was requested but not made', ConcernStatusHistory::where('is_public', false)->where('remarks', 'like', 'Classification confirmed%')->sole()->remarks);

        // The staff view shows the problem; repeating the same request records no duplicate.
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")->assertOk()->assertJsonPath('data.routing.problem', $problem)->assertJsonPath('data.permissions.can_review', true);
        $this->review($request)->assertUnprocessable();
        $this->assertCount(1, $this->routingEntries());
        $this->assertSame(0, Assignment::count());

        // Residents see neither the problem nor any office.
        $this->app['auth']->forgetGuards();
        $content = $this->postJson('/api/v1/public/concerns/track', ['reference_no' => $this->concern->reference_no, 'contact_number' => self::PHONE])
            ->assertOk()->assertJsonPath('data.status', 'for_review')->assertJsonPath('data.assigned_office', null)->getContent();
        $this->assertStringNotContainsString('ROUTING_', $content);
    }

    public function test_an_invalid_confirmation_is_still_rolled_back_completely(): void
    {
        // Only the assignment part is refused after commit; a request whose confirmation
        // itself is invalid (here, a changed AI suggestion without remarks) saves nothing.
        $this->analyse($this->infrastructure);
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->review(['category_id' => $this->categoryId('Environment'), 'office_id' => $this->roads->office_id, 'personnel_id' => $this->roadsWorker->personnel_id])
            ->assertUnprocessable()->assertJsonValidationErrors('remarks');

        $this->assertSame([null, null], [$this->concern->fresh()->category_id, $this->concern->fresh()->office_id]);
        $this->assertSame([], $this->routingEntries());
    }

    /** @return array<string, array{0: \Closure(self): void}> */
    public static function changesAfterRouting(): array
    {
        return [
            'office deactivated' => [fn (self $t) => $t->roads->update(['status' => 'inactive'])],
            'rule deactivated' => [fn (self $t) => RoutingDestination::where('office_id', $t->roads->office_id)->update(['status' => 'inactive'])],
            'office made a barangay office' => [fn (self $t) => $t->roads->update(['barangay_id' => $t->barangayId('Poblacion')])],
        ];
    }

    /** @param \Closure(self): void $change */
    #[DataProvider('changesAfterRouting')]
    public function test_a_route_that_became_invalid_after_confirmation_is_not_used_for_assignment(\Closure $change): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->review(['category_id' => $this->infrastructure])->assertOk();
        $change($this);

        $this->review(['category_id' => $this->infrastructure, 'office_id' => $this->roads->office_id, 'personnel_id' => $this->roadsWorker->personnel_id])
            ->assertUnprocessable()->assertJsonValidationErrors('office_id');

        // No assignment, and the stale routed office is cleared (the category no longer routes).
        $concern = $this->concern->fresh();
        $this->assertSame([0, 'for_review', null, $this->infrastructure], [Assignment::count(), $concern->status, $concern->office_id, $concern->category_id]);
        $this->assertCount(1, $this->routingEntries());
        $this->assertStringStartsWith('ROUTING_MISSING: ', $this->routingEntries()[0]);
    }

    public function test_a_rule_changed_while_the_assignment_runs_is_refused_with_409(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        // The administrator deactivates the rule right after the resolver read it, before
        // the assignment locks it (the first time the rule row is read).
        $done = false;
        RoutingDestination::retrieved(function (RoutingDestination $rule) use (&$done) {
            if (! $done && $rule->office_id === $this->roads->office_id) {
                $done = true;
                RoutingDestination::whereKey($rule->routing_id)->update(['status' => 'inactive']);
            }
        });

        $this->review(['category_id' => $this->infrastructure, 'office_id' => $this->roads->office_id, 'personnel_id' => $this->roadsWorker->personnel_id])
            ->assertStatus(409)
            ->assertExactJson(['success' => false, 'message' => ConcernReviewService::ROUTING_CHANGED]);

        $this->assertSame([0, null], [Assignment::count(), $this->concern->fresh()->office_id]);
    }

    public function test_an_assigned_concern_is_never_rerouted(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->review(['category_id' => $this->infrastructure, 'office_id' => $this->roads->office_id, 'personnel_id' => $this->roadsWorker->personnel_id])->assertOk();

        // The administrator later routes Infrastructure elsewhere.
        RoutingDestination::where('office_id', $this->roads->office_id)->update(['status' => 'inactive']);
        $this->rule($this->infrastructure, $this->office('Test New Roads Office'));

        $this->review(['category_id' => $this->infrastructure])->assertStatus(409)->assertJsonPath('message', ConcernReviewService::ALREADY_ASSIGNED);
        $this->review(['category_id' => $this->sanitation])->assertStatus(409);

        $concern = $this->concern->fresh();
        $this->assertSame([$this->roads->office_id, 'assigned', 1], [$concern->office_id, $concern->status, Assignment::count()]);
    }

    // --- Visibility ---------------------------------------------------------------------

    public function test_residents_see_the_office_only_once_assigned_and_never_routing_details(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->review(['category_id' => $this->infrastructure])->assertOk();
        $this->review(['category_id' => $this->categoryId('Environment')])->assertOk();
        $this->review(['category_id' => $this->infrastructure])->assertOk();

        $this->app['auth']->forgetGuards();
        $track = fn () => $this->postJson('/api/v1/public/concerns/track', ['reference_no' => $this->concern->reference_no, 'contact_number' => self::PHONE]);
        $content = $track()->assertOk()
            ->assertJsonPath('data.status', 'for_review')
            ->assertJsonPath('data.category', 'Infrastructure')
            ->assertJsonPath('data.assigned_office', null)
            ->getContent();
        foreach (['Test Roads Office', 'ROUTING_', 'routing rule', 'Routed to', 'municipality-wide'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $content, $hidden);
        }

        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->review(['category_id' => $this->infrastructure, 'office_id' => $this->roads->office_id, 'personnel_id' => $this->roadsWorker->personnel_id])->assertOk();
        $this->app['auth']->forgetGuards();
        $track()->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.assigned_office', 'Test Roads Office');
    }

    public function test_routing_entries_hold_no_resident_details(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->review(['category_id' => $this->categoryId('Environment')])->assertOk();

        $entry = $this->routingEntries()[0];
        foreach ([$this->concern->submitter_name, $this->concern->contact_number, $this->concern->description, $this->concern->location] as $private) {
            $this->assertStringNotContainsString($private, $entry);
        }
        $this->assertFalse((bool) ConcernStatusHistory::where('remarks', $entry)->value('is_public'));
    }

    public function test_a_category_confirmed_before_automatic_routing_is_shown_as_not_routed(): void
    {
        // Data from before this feature: confirmed, but no office and no routing entry.
        $this->concern->update(['category_id' => $this->infrastructure, 'classified_by' => $this->actingAsRole(Role::AUTHORIZED_PERSONNEL)->user_id, 'classified_at' => now(), 'status' => 'for_review']);

        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")->assertOk()
            ->assertJsonPath('data.routing.status', 'not_routed')
            ->assertJsonPath('data.routing.problem', null);

        // Confirming again routes it.
        $this->review(['category_id' => $this->infrastructure])->assertOk()->assertJsonPath('data.routing.status', 'routed');
    }

    public function test_only_reviewers_may_see_routing_options(): void
    {
        $this->actingAsRole(Role::ASSIGNED_PERSONNEL);
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}/routing-options?category_id={$this->infrastructure}")->assertForbidden();

        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}/routing-options?category_id={$this->infrastructure}")
            ->assertOk()->assertJsonPath('data.routing.office.office_name', 'Test Roads Office')
            ->assertJsonPath('data.destinations.0.default_personnel_id', $this->roadsWorker->personnel_id);
    }
}
