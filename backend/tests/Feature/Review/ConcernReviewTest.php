<?php

namespace Tests\Feature\Review;

use App\Models\AiClassification;
use App\Models\Assignment;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\ConcernStatusHistory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\User;
use App\Services\Ai\TransientClassifierException;
use App\Services\Concerns\ConcernClassificationService;
use App\Services\Concerns\PublicHistoryWording;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Feature\Concerns\ConcernTestHelpers;

/**
 * Human review and initial assignment (D3, D6, D7, D9, D10, C1–C4, C9).
 */
class ConcernReviewTest extends AdminTestCase
{
    use ConcernTestHelpers, ReviewFixtures;

    private Concern $concern;

    private int $infrastructure;

    private int $sanitation;

    private Office $office;

    private Personnel $personnel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->submitConcern()->assertCreated();
        $this->concern = Concern::sole();
        $this->infrastructure = $this->categoryId('Infrastructure');
        $this->sanitation = $this->categoryId('Sanitation');
        $this->office = $this->office();
        $this->personnel = $this->personnelIn($this->office, Role::ASSIGNED_PERSONNEL, ['full_name' => 'Test Field Personnel']);
    }

    private function analyse(mixed $answer): AiClassification
    {
        $this->useFakeClassifier()->respondWith($answer);

        return app(ConcernClassificationService::class)->analyse($this->concern->concern_id);
    }

    private function review(array $data)
    {
        return $this->postJson("/api/v1/staff/concerns/{$this->concern->concern_id}/review", $data);
    }

    /** @return array<string, mixed> */
    private function suggestionColumns(AiClassification $ai): array
    {
        return array_intersect_key($ai->fresh()->getRawOriginal(), array_flip(['result_status', 'provider', 'model', 'suggested_category_id', 'suggested_office_id', 'suggested_personnel_id', 'suggested_route', 'confidence', 'explanation', 'error_message', 'created_at']));
    }

    private function assertNothingChanged(int $historyCount): void
    {
        $concern = $this->concern->fresh();
        $this->assertNull($concern->category_id);
        $this->assertNull($concern->classified_at);
        $this->assertSame(0, Assignment::count());
        $this->assertSame($historyCount, ConcernStatusHistory::count());
        $this->assertNull(AiClassification::max('reviewed_at'));
    }

    // ---------------------------------------------------------------- access

    public function test_only_administrators_and_authorized_personnel_may_review(): void
    {
        $base = "/api/v1/staff/concerns/{$this->concern->concern_id}";
        $this->postJson("{$base}/review", [])->assertUnauthorized();
        $this->getJson("{$base}/routing-options?category_id={$this->infrastructure}")->assertUnauthorized();
        $this->postJson("{$base}/ai-analysis")->assertUnauthorized();

        foreach ([Role::ASSIGNED_PERSONNEL, Role::RESIDENT] as $role) {
            $this->actingAsRole($role);
            $this->postJson("{$base}/review", ['ai_id' => null, 'category_id' => $this->infrastructure])->assertForbidden();
            $this->getJson("{$base}/routing-options?category_id={$this->infrastructure}")->assertForbidden();
            $this->postJson("{$base}/ai-analysis")->assertForbidden();
        }
        $this->assertNothingChanged(1);

        foreach ([Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL] as $role) {
            $this->actingAsRole($role);
            $this->getJson("{$base}/routing-options?category_id={$this->infrastructure}")->assertOk();
        }
        $this->review(['ai_id' => null, 'category_id' => $this->infrastructure])->assertOk();
    }

    // ---------------------------------------------------------------- confirm and assign

    public function test_confirming_the_suggestion_creates_the_initial_assignment(): void
    {
        $this->rule($this->infrastructure, $this->office, null, $this->personnel);
        $ai = $this->analyse(['category_id' => $this->infrastructure, 'confidence' => 0.9, 'reason' => 'Streetlight.']);
        $before = $this->suggestionColumns($ai);
        $reviewer = $this->actingAsRole(Role::AUTHORIZED_PERSONNEL, ['full_name' => 'Test Reviewer']);

        $this->review([
            'ai_id' => $ai->ai_id,
            'category_id' => $this->infrastructure,
            'office_id' => $this->office->office_id,
            'personnel_id' => $this->personnel->personnel_id,
        ])
            ->assertOk()
            ->assertJsonPath('data.status', 'assigned')
            ->assertJsonPath('data.category', 'Infrastructure')
            ->assertJsonPath('data.office', 'Test Municipal Office')
            ->assertJsonPath('data.classified_by', 'Test Reviewer')
            ->assertJsonPath('data.ai_recommendation.review_outcome', 'confirmed')
            ->assertJsonPath('data.ai_recommendation.category.category_name', 'Infrastructure')
            ->assertJsonPath('data.assignment.personnel', 'Test Field Personnel')
            ->assertJsonPath('data.assignment.confirmed_by', 'Test Reviewer')
            ->assertJsonPath('data.permissions.can_review', false);

        $concern = $this->concern->fresh();
        $this->assertSame([$this->infrastructure, $this->office->office_id, $reviewer->user_id, null], [$concern->category_id, $concern->office_id, $concern->classified_by, $concern->classification_remarks]);

        $this->assertSame($before, $this->suggestionColumns($ai), 'the AI suggestion is never edited');
        $this->assertSame([$reviewer->user_id, 'confirmed'], [$ai->fresh()->reviewed_by, $ai->fresh()->review_outcome]);

        $assignment = Assignment::sole();
        $this->assertSame([$this->personnel->personnel_id, $reviewer->user_id, true], [$assignment->assigned_personnel_id, $assignment->confirmed_by, (bool) $assignment->is_current]);

        $history = ConcernStatusHistory::orderBy('history_id')->get();
        $this->assertSame(
            [['submitted', true], ['for_review', true], ['for_review', false], ['assigned', true]],
            $history->map(fn ($h) => [$h->new_status, (bool) $h->is_public])->all(),
        );
        $this->assertSame(PublicHistoryWording::ASSIGNED, $history[3]->remarks);
        $this->assertStringContainsString('Initial assignment: Test Municipal Office — Test Field Personnel', $history[2]->remarks);
        $this->assertStringContainsString('Matches the AI suggestion.', $history[2]->remarks);

        // The assigned personnel can now open the concern, read-only.
        Sanctum::actingAs($this->personnel->user);
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")
            ->assertOk()
            ->assertJsonPath('data.ai_recommendation.category.category_name', 'Infrastructure')
            ->assertJsonPath('data.permissions.can_review', false);
    }

    public function test_changing_the_suggestion_requires_remarks(): void
    {
        $this->rule($this->sanitation, $this->office);
        $ai = $this->analyse(['category_id' => $this->infrastructure, 'confidence' => 0.7]);
        $this->actingAsAdmin();
        $data = ['ai_id' => $ai->ai_id, 'category_id' => $this->sanitation, 'office_id' => $this->office->office_id, 'personnel_id' => $this->personnel->personnel_id];

        $this->review($data)->assertUnprocessable()->assertJsonValidationErrors(['remarks' => 'Explain why your decision differs from the AI suggestion.']);
        $this->review([...$data, 'remarks' => '   '])->assertUnprocessable()->assertJsonValidationErrors('remarks');
        $this->assertNothingChanged(2);

        $this->review([...$data, 'remarks' => 'Uncollected garbage, not a road problem.'])
            ->assertOk()
            ->assertJsonPath('data.ai_recommendation.review_outcome', 'modified')
            ->assertJsonPath('data.classification_remarks', 'Uncollected garbage, not a road problem.');

        $this->assertSame('Uncollected garbage, not a road problem.', Assignment::sole()->remarks);
        $this->assertSame($this->infrastructure, $ai->fresh()->suggested_category_id, 'the original suggestion is kept');
        $internal = ConcernStatusHistory::where('is_public', false)->sole();
        $this->assertStringContainsString('Changed from the AI suggestion. Remarks: Uncollected garbage', $internal->remarks);
    }

    public function test_different_personnel_than_suggested_counts_as_a_change(): void
    {
        $other = $this->personnelIn($this->office, Role::AUTHORIZED_PERSONNEL);
        $this->rule($this->infrastructure, $this->office, null, $this->personnel);
        $ai = $this->analyse(['category_id' => $this->infrastructure]);
        $this->actingAsAdmin();

        $this->review(['ai_id' => $ai->ai_id, 'category_id' => $this->infrastructure, 'office_id' => $this->office->office_id, 'personnel_id' => $other->personnel_id])
            ->assertUnprocessable()->assertJsonValidationErrors('remarks');
    }

    // ---------------------------------------------------------------- classification only (D6)

    public function test_category_can_be_confirmed_without_a_route_and_assigned_once_routing_exists(): void
    {
        $ai = $this->analyse(['category_id' => $this->infrastructure, 'confidence' => 0.9]);
        $this->assertNull($ai->suggested_office_id, 'no rule exists yet');
        $this->actingAsAdmin();

        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}/routing-options?category_id={$this->infrastructure}")
            ->assertOk()->assertJsonCount(0, 'data.destinations')->assertJsonPath('data.routing.status', 'missing');
        $this->review(['ai_id' => $ai->ai_id, 'category_id' => $this->infrastructure])
            ->assertOk()
            ->assertJsonPath('data.status', 'for_review')
            ->assertJsonPath('data.office', null)
            ->assertJsonPath('data.routing.status', 'missing')
            ->assertJsonPath('data.routing.problem', 'ROUTING_MISSING')
            ->assertJsonPath('data.assignment', null)
            ->assertJsonPath('data.permissions.can_review', true);
        $this->assertSame('confirmed', $ai->fresh()->review_outcome);
        $this->assertSame(0, Assignment::count());

        // Assignment is refused while routing is missing (Q2).
        $data = ['ai_id' => $ai->ai_id, 'category_id' => $this->infrastructure, 'office_id' => $this->office->office_id, 'personnel_id' => $this->personnel->personnel_id];
        $this->review($data)->assertUnprocessable()->assertJsonPath('errors.office_id.0', fn (string $m) => str_contains($m, 'No active municipality-wide routing rule sends Infrastructure concerns'));
        $this->assertSame(0, Assignment::count());

        // The administrator configures the route; the routed office can now be assigned. The
        // reviewer does not choose the office, so it is not compared with the AI suggestion.
        $this->rule($this->infrastructure, $this->office);
        $this->review($data)->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.routing.status', 'routed');

        $this->assertSame('confirmed', $ai->fresh()->review_outcome);
        $this->assertSame($this->office->office_id, $this->concern->fresh()->office_id);
        $this->assertSame(1, ConcernStatusHistory::where('is_public', false)->where('remarks', 'like', 'ROUTING_MISSING:%')->count());
    }

    public function test_manual_review_works_without_any_ai_analysis(): void
    {
        $this->assertSame('submitted', $this->concern->status);
        $reviewer = $this->actingAsAdmin();

        $this->review(['ai_id' => null, 'category_id' => $this->sanitation])
            ->assertOk()
            ->assertJsonPath('data.status', 'for_review')
            ->assertJsonPath('data.ai_recommendation', null);

        $entries = ConcernStatusHistory::orderBy('history_id')->get();
        // No rule exists for Sanitation, so the routing problem is recorded too (internal).
        $this->assertSame(['submitted', 'for_review', 'for_review', 'for_review'], $entries->pluck('new_status')->all());
        $this->assertSame([PublicHistoryWording::UNDER_REVIEW, $reviewer->user_id, true], [$entries[1]->remarks, $entries[1]->updated_by, (bool) $entries[1]->is_public]);
        $this->assertStringContainsString('No usable AI suggestion was available.', $entries[2]->remarks);
        $this->assertStringStartsWith('ROUTING_MISSING: ', $entries[3]->remarks);
        $this->assertFalse((bool) $entries[3]->is_public);

        // The queued analysis that runs later does nothing for an already classified concern.
        $this->useFakeClassifier();
        $this->assertNull(app(ConcernClassificationService::class)->analyse($this->concern->concern_id));
        $this->assertSame(0, AiClassification::count());
    }

    public function test_failed_analysis_needs_no_remarks_and_has_no_outcome(): void
    {
        $this->rule($this->sanitation, $this->office);
        $ai = $this->analyse(new TransientClassifierException('timeout'));
        $this->assertSame('failed', $ai->result_status);
        $reviewer = $this->actingAsAdmin();

        $this->review(['ai_id' => $ai->ai_id, 'category_id' => $this->sanitation, 'office_id' => $this->office->office_id, 'personnel_id' => $this->personnel->personnel_id])
            ->assertOk()->assertJsonPath('data.status', 'assigned');

        $ai->refresh();
        $this->assertSame($reviewer->user_id, $ai->reviewed_by);
        $this->assertNull($ai->review_outcome);
    }

    // ---------------------------------------------------------------- conflicts

    public function test_stale_or_missing_suggestion_ids_are_refused(): void
    {
        $first = $this->analyse(['category_id' => $this->infrastructure]);
        $this->actingAsAdmin();

        $this->review(['category_id' => $this->infrastructure])->assertUnprocessable()->assertJsonValidationErrors('ai_id');
        $this->review(['ai_id' => null, 'category_id' => $this->infrastructure])->assertStatus(409);

        $this->analyse(['category_id' => $this->sanitation]);
        $this->review(['ai_id' => $first->ai_id, 'category_id' => $this->infrastructure])
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'The AI suggestion for this concern has changed. Reload the concern to see the latest suggestion.');
        $this->assertNothingChanged(2);
    }

    public function test_assigned_concerns_cannot_be_reviewed_or_reanalysed_again(): void
    {
        $this->rule($this->infrastructure, $this->office);
        $this->actingAsAdmin();
        $data = ['ai_id' => null, 'category_id' => $this->infrastructure, 'office_id' => $this->office->office_id, 'personnel_id' => $this->personnel->personnel_id];
        $this->review($data)->assertOk();

        $this->review([...$data, 'category_id' => $this->sanitation, 'office_id' => null, 'personnel_id' => null])->assertStatus(409);
        $this->useFakeClassifier();
        $this->postJson("/api/v1/staff/concerns/{$this->concern->concern_id}/ai-analysis")->assertStatus(409);
        $this->assertSame(1, Assignment::count());
        $this->assertSame($this->infrastructure, $this->concern->fresh()->category_id);
    }

    // ---------------------------------------------------------------- validation

    public function test_invalid_choices_are_refused_without_changes(): void
    {
        $poblacionOffice = $this->office('Test Poblacion Office');
        $labasanOffice = $this->office('Test Labasan Office');
        $inactiveOffice = $this->office('Test Inactive Office');
        $this->rule($this->infrastructure, $this->office);
        $this->rule($this->infrastructure, $poblacionOffice, $this->barangayId('Poblacion'));
        $this->rule($this->infrastructure, $labasanOffice, $this->barangayId('Labasan'));
        $this->rule($this->infrastructure, $inactiveOffice);
        $inactiveOffice->update(['status' => 'inactive']);
        ConcernCategory::where('category_name', 'Environment')->update(['status' => 'inactive']);
        $this->actingAsAdmin();

        $valid = ['ai_id' => null, 'category_id' => $this->infrastructure, 'office_id' => $this->office->office_id, 'personnel_id' => $this->personnel->personnel_id];
        $cases = [
            'inactive category' => [['category_id' => $this->categoryId('Environment')], 'category_id', 'Select an active category.'],
            'missing category' => [['category_id' => null], 'category_id', 'Select a category.'],
            'unknown category' => [['category_id' => 9999], 'category_id', 'Select an active category.'],
            'office of a legacy barangay rule' => [['office_id' => $labasanOffice->office_id], 'office_id', 'Infrastructure concerns are routed to Test Municipal Office. Assign personnel from that office.'],
            'inactive office' => [['office_id' => $inactiveOffice->office_id], 'office_id', 'Infrastructure concerns are routed to Test Municipal Office. Assign personnel from that office.'],
            'office without personnel' => [['personnel_id' => null], 'personnel_id', 'Select the personnel to assign.'],
            'personnel without office' => [['office_id' => null], 'office_id', 'Select the office for the assignment.'],
            'personnel of another office' => [['personnel_id' => $this->personnelIn($poblacionOffice)->personnel_id], 'personnel_id', 'The selected personnel do not belong to the selected office.'],
            'unknown personnel' => [['personnel_id' => 9999], 'personnel_id', 'Select personnel from the list.'],
            'remarks too long' => [['remarks' => str_repeat('a', 501)], 'remarks', 'Keep the remarks under 500 characters.'],
        ];

        foreach ($cases as $label => [$override, $field, $message]) {
            $response = $this->review([...$valid, ...$override]);
            $response->assertUnprocessable();
            $response->assertJsonValidationErrors($message === null ? $field : [$field => $message]);
        }

        $this->assertNothingChanged(1);
    }

    public function test_personnel_must_be_active_with_an_active_assignable_account(): void
    {
        $this->rule($this->infrastructure, $this->office);
        $this->actingAsAdmin();
        $inactive = $this->personnelIn($this->office, Role::ASSIGNED_PERSONNEL, [], ['status' => 'inactive']);
        $locked = $this->personnelIn($this->office, Role::ASSIGNED_PERSONNEL, ['account_status' => 'locked']);
        $deactivated = $this->personnelIn($this->office, Role::AUTHORIZED_PERSONNEL, ['account_status' => 'inactive']);
        $administrator = $this->personnelIn($this->office, Role::ADMINISTRATOR);

        foreach ([$inactive, $locked, $deactivated, $administrator] as $candidate) {
            $this->review(['ai_id' => null, 'category_id' => $this->infrastructure, 'office_id' => $this->office->office_id, 'personnel_id' => $candidate->personnel_id])
                ->assertUnprocessable()->assertJsonValidationErrors('personnel_id');
        }
        $this->assertNothingChanged(1);

        $authorized = $this->personnelIn($this->office, Role::AUTHORIZED_PERSONNEL);
        $this->review(['ai_id' => null, 'category_id' => $this->infrastructure, 'office_id' => $this->office->office_id, 'personnel_id' => $authorized->personnel_id])
            ->assertOk()->assertJsonPath('data.status', 'assigned');
    }

    // ---------------------------------------------------------------- routing options

    public function test_routing_options_show_only_the_routed_office_and_its_assignable_personnel(): void
    {
        $default = $this->personnelIn($this->office, Role::AUTHORIZED_PERSONNEL, ['full_name' => 'Test Default Personnel']);
        $this->personnelIn($this->office, Role::ADMINISTRATOR);
        $this->personnelIn($this->office, Role::ASSIGNED_PERSONNEL, ['account_status' => 'locked']);
        $poblacionOffice = $this->office('Test Poblacion Office');
        $this->rule($this->infrastructure, $this->office, null, $default);
        // Legacy barangay-specific rules are never offered.
        $this->rule($this->infrastructure, $poblacionOffice, $this->barangayId('Poblacion'), $this->personnelIn($poblacionOffice));
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $response = $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}/routing-options?category_id={$this->infrastructure}")
            ->assertOk()
            ->assertJsonPath('data.routing.status', 'routed')
            ->assertJsonPath('data.routing.problem', null)
            ->assertJsonPath('data.routing.office.office_name', 'Test Municipal Office')
            ->assertJsonCount(1, 'data.destinations')
            ->assertJsonPath('data.destinations.0.office.office_name', 'Test Municipal Office')
            ->assertJsonPath('data.destinations.0.scope', 'all_barangays')
            ->assertJsonPath('data.destinations.0.default_personnel_id', $default->personnel_id);
        $this->assertSame([$default->personnel_id, $this->personnel->personnel_id], array_column($response->json('data.destinations.0.personnel'), 'personnel_id'), 'assignable personnel only, by name');

        // Ambiguous: two rules, no destination, both offices named for the reviewer.
        $this->rule($this->sanitation, $this->office);
        $this->rule($this->sanitation, $poblacionOffice);
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}/routing-options?category_id={$this->sanitation}")
            ->assertOk()
            ->assertJsonPath('data.routing.status', 'ambiguous')
            ->assertJsonPath('data.routing.problem', 'ROUTING_AMBIGUOUS')
            ->assertJsonCount(2, 'data.routing.candidates')
            ->assertJsonCount(0, 'data.destinations');

        ConcernCategory::whereKey($this->categoryId('Environment'))->update(['status' => 'inactive']);
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}/routing-options?category_id={$this->categoryId('Environment')}")
            ->assertUnprocessable()->assertJsonValidationErrors('category_id');
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}/routing-options")
            ->assertUnprocessable()->assertJsonValidationErrors('category_id');
    }

    // ---------------------------------------------------------------- re-analysis

    public function test_reanalysis_requires_a_configured_service_and_an_unclassified_concern(): void
    {
        $url = "/api/v1/staff/concerns/{$this->concern->concern_id}/ai-analysis";
        $this->actingAsAdmin();

        $this->postJson($url)->assertStatus(409)->assertJsonPath('message', 'The AI service is not configured. Classify this concern manually.');
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")->assertJsonPath('data.permissions.can_request_analysis', false);

        $this->useFakeClassifier();
        $jobs = DB::table('jobs')->count();
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")->assertJsonPath('data.permissions.can_request_analysis', true);
        $this->postJson($url)->assertStatus(202)->assertJsonPath('data.queued', true);
        $this->assertSame($jobs + 1, DB::table('jobs')->count());

        $this->review(['ai_id' => null, 'category_id' => $this->sanitation])->assertOk();
        $this->postJson($url)->assertStatus(409)->assertJsonPath('message', 'This concern has already been classified by authorized personnel.');
    }

    // ---------------------------------------------------------------- what each audience sees

    public function test_ai_details_shown_to_staff_exclude_confidence_and_error_codes(): void
    {
        $this->analyse(new TransientClassifierException('http_5xx'));

        $this->actingAsAdmin();
        $reviewerView = $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")
            ->assertOk()
            ->assertJsonPath('data.ai_recommendation.result_status', 'failed')
            ->assertJsonPath('data.ai_recommendation.has_suggestion', false)
            ->assertJsonPath('data.ai_recommendation.unavailable_reason', 'service_unavailable')
            ->assertJsonPath('data.ai_recommendation.source', 'fake')
            ->getContent();

        $this->assertStringNotContainsString('http_5xx', $reviewerView);
        $this->assertStringNotContainsString('"confidence"', $reviewerView);
        $this->assertStringNotContainsString('error_message', $reviewerView);

        // Assigned Personnel (D10): read-only and without the reason or source.
        $this->rule($this->infrastructure, $this->office);
        $this->review(['ai_id' => AiClassification::max('ai_id'), 'category_id' => $this->infrastructure, 'office_id' => $this->office->office_id, 'personnel_id' => $this->personnel->personnel_id])->assertOk();
        Sanctum::actingAs($this->personnel->user);
        $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")
            ->assertOk()
            ->assertJsonPath('data.ai_recommendation.result_status', 'failed')
            ->assertJsonPath('data.ai_recommendation.unavailable_reason', null)
            ->assertJsonPath('data.ai_recommendation.source', null)
            ->assertJsonPath('data.permissions.can_review', false)
            ->assertJsonPath('data.permissions.can_request_analysis', false);
    }

    public function test_uncertain_suggestions_are_flagged_without_numbers(): void
    {
        $this->analyse(['category_id' => $this->infrastructure, 'confidence' => 0.41, 'reason' => 'Possibly a road issue.']);
        $this->actingAsAdmin();

        $content = $this->getJson("/api/v1/staff/concerns/{$this->concern->concern_id}")
            ->assertJsonPath('data.ai_recommendation.uncertain', true)
            ->assertJsonPath('data.ai_recommendation.has_suggestion', true)
            ->assertJsonPath('data.ai_recommendation.reason', 'Possibly a road issue.')
            ->getContent();
        $this->assertStringNotContainsString('0.41', $content);
    }

    public function test_public_tracking_shows_only_the_confirmed_result_and_neutral_history(): void
    {
        $this->rule($this->infrastructure, $this->office, null, $this->personnel);
        $ai = $this->analyse(['category_id' => $this->infrastructure, 'confidence' => 0.77, 'reason' => 'Mentions a streetlight on the road.']);
        $this->actingAsAdmin();
        $this->review([
            'ai_id' => $ai->ai_id, 'category_id' => $this->sanitation, 'remarks' => 'Internal reviewer note.',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $content = $this->postJson('/api/v1/public/concerns/track', ['reference_no' => $this->concern->reference_no, 'contact_number' => self::PHONE])
            ->assertOk()
            ->assertJsonPath('data.status', 'for_review')
            ->assertJsonPath('data.category', 'Sanitation')
            ->assertJsonPath('data.assigned_office', null)
            ->assertJsonCount(2, 'data.timeline')
            ->assertJsonPath('data.timeline.1.remarks', PublicHistoryWording::UNDER_REVIEW)
            ->getContent();

        foreach (['Infrastructure', 'streetlight on the road', '0.77', 'Internal reviewer note', 'AI', 'fake', 'Test Field Personnel', 'Classification confirmed', 'ai_', 'ROUTING_', 'routing rule'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $content, $hidden);
        }
    }

    public function test_reviewer_actions_are_recorded_with_the_reviewer_identity(): void
    {
        $ai = $this->analyse(['category_id' => $this->infrastructure]);
        $reviewer = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();
        Sanctum::actingAs($reviewer);

        $this->review(['ai_id' => $ai->ai_id, 'category_id' => $this->infrastructure])->assertOk();

        $this->assertSame($reviewer->user_id, $this->concern->fresh()->classified_by);
        // The decision and the routing problem (no rule exists) both record the reviewer.
        $this->assertSame([$reviewer->user_id, $reviewer->user_id], ConcernStatusHistory::where('is_public', false)->orderBy('history_id')->pluck('updated_by')->all());
        $this->assertNotNull($this->concern->fresh()->classified_at);
    }
}
