<?php

namespace Tests\Feature\Lifecycle;

use App\Models\Assignment;
use App\Models\Concern;
use App\Models\ConcernStatusHistory;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\User;
use App\Services\Concerns\ConcernStatusService;
use App\Services\Concerns\PublicHistoryWording;
use App\Support\ApiVersion;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\Feature\Admin\AdminTestCase;

/**
 * Phase 8 concern status lifecycle (requirements ST-1 to ST-11, D5, D6, D7):
 * Assigned → In Progress → Resolved, by the current assignee only, one step at
 * a time. The resolution remark is public; the internal note never is.
 */
class ConcernStatusLifecycleTest extends AdminTestCase
{
    private const RESOLUTION = 'The streetlight was replaced by the municipal electrician on Monday.';

    private const NOTE = 'Internal: spare parts taken from the municipal warehouse.';

    private function url(Concern $concern, string $prefix = ApiVersion::PREFIX): string
    {
        return "/{$prefix}/staff/concerns/{$concern->concern_id}/status";
    }

    private function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user->fresh());
    }

    /** @param  array<string, mixed>  $extra */
    private function update(Concern $concern, string $status, string $expected, array $extra = []): TestResponse
    {
        return $this->postJson($this->url($concern), ['status' => $status, 'expected_status' => $expected, ...$extra]);
    }

    /** @return array{0: Concern, 1: Personnel} */
    private function assignedConcern(string $state = 'assigned'): array
    {
        $assignee = Personnel::factory()->create();
        $concern = Concern::factory()->{$state}($assignee)->create();
        $this->actAs($assignee->user);

        return [$concern, $assignee];
    }

    private function historyCount(Concern $concern): int
    {
        return ConcernStatusHistory::where('concern_id', $concern->concern_id)->count();
    }

    private function assertUnchanged(Concern $concern, string $status, int $historyCount): void
    {
        $this->assertSame($status, $concern->fresh()->status);
        $this->assertSame($historyCount, $this->historyCount($concern));
    }

    // --- Allowed transitions ----------------------------------------------------------

    public function test_the_assignee_starts_work_and_the_resident_sees_the_interim_message(): void
    {
        [$concern, $assignee] = $this->assignedConcern();

        $this->update($concern, 'in_progress', 'assigned')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.permissions.can_start_work', false)
            ->assertJsonPath('data.permissions.can_resolve', true);

        $entry = ConcernStatusHistory::where('concern_id', $concern->concern_id)->orderByDesc('history_id')->first();
        $this->assertSame(['assigned', 'in_progress', PublicHistoryWording::IN_PROGRESS, true, false, $assignee->user_id], [
            $entry->previous_status, $entry->new_status, $entry->remarks, $entry->is_public, $entry->is_resolution, $entry->updated_by,
        ]);
        $this->assertSame(0, ConcernStatusHistory::where('concern_id', $concern->concern_id)->where('is_public', false)->where('new_status', 'in_progress')->count());
    }

    public function test_starting_work_with_an_internal_note_records_it_privately(): void
    {
        [$concern, $assignee] = $this->assignedConcern();

        $this->update($concern, 'in_progress', 'assigned', ['internal_note' => '  '.self::NOTE.'  '])->assertOk();

        $note = ConcernStatusHistory::where('concern_id', $concern->concern_id)->orderByDesc('history_id')->first();
        $this->assertSame(['in_progress', 'in_progress', self::NOTE, false, false, $assignee->user_id], [
            $note->previous_status, $note->new_status, $note->remarks, $note->is_public, $note->is_resolution, $note->updated_by,
        ]);
    }

    public function test_the_assignee_resolves_with_a_public_remark_and_a_private_note(): void
    {
        [$concern, $assignee] = $this->assignedConcern('inProgress');
        $before = $this->historyCount($concern);

        $this->update($concern, 'resolved', 'in_progress', ['remarks' => self::RESOLUTION, 'internal_note' => self::NOTE])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.permissions.can_start_work', false)
            ->assertJsonPath('data.permissions.can_resolve', false);

        $this->assertSame($before + 2, $this->historyCount($concern));
        [$resolution, $note] = ConcernStatusHistory::where('concern_id', $concern->concern_id)->orderByDesc('history_id')->take(2)->get()->reverse()->values()->all();
        $this->assertSame(['in_progress', 'resolved', self::RESOLUTION, true, true, $assignee->user_id], [
            $resolution->previous_status, $resolution->new_status, $resolution->remarks, $resolution->is_public, $resolution->is_resolution, $resolution->updated_by,
        ]);
        $this->assertSame(['resolved', 'resolved', self::NOTE, false, false], [
            $note->previous_status, $note->new_status, $note->remarks, $note->is_public, $note->is_resolution,
        ]);
    }

    public function test_the_full_lifecycle_runs_through_the_api(): void
    {
        [$concern] = $this->assignedConcern();

        $this->update($concern, 'in_progress', 'assigned')->assertOk();
        $this->update($concern, 'resolved', 'in_progress', ['remarks' => self::RESOLUTION])->assertOk();

        $this->assertSame(
            [['submitted', true], ['for_review', true], ['assigned', true], ['in_progress', true], ['resolved', true]],
            $concern->fresh()->statusHistory->map(fn ($h) => [$h->new_status, $h->is_public])->all(),
        );
    }

    public function test_an_authorized_personnel_account_that_is_the_current_assignee_may_update(): void
    {
        // Manual assignment may choose Authorized Personnel (Role::ASSIGNABLE_ROLES).
        $assignee = Personnel::factory()->create(['user_id' => User::factory()->role(Role::AUTHORIZED_PERSONNEL)]);
        $concern = Concern::factory()->assigned($assignee)->create();
        $this->actAs($assignee->user);

        $this->update($concern, 'in_progress', 'assigned')->assertOk()->assertJsonPath('data.status', 'in_progress');
    }

    // --- Refused transitions (409) ------------------------------------------------------

    public function test_a_step_cannot_be_skipped(): void
    {
        [$concern] = $this->assignedConcern();
        $before = $this->historyCount($concern);

        $this->update($concern, 'resolved', 'assigned', ['remarks' => self::RESOLUTION])
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'A concern moves from Assigned to In Progress, then to Resolved, one step at a time.');

        $this->assertUnchanged($concern, 'assigned', $before);
    }

    public function test_work_cannot_be_started_twice(): void
    {
        [$concern] = $this->assignedConcern('inProgress');
        $before = $this->historyCount($concern);

        $this->update($concern, 'in_progress', 'in_progress')->assertStatus(409);

        $this->assertUnchanged($concern, 'in_progress', $before);
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function changesAfterResolution(): array
    {
        return [
            'resolve again' => ['resolved', ['remarks' => self::RESOLUTION]],
            'back to in progress' => ['in_progress', []],
        ];
    }

    /** @param  array<string, string>  $extra */
    #[DataProvider('changesAfterResolution')]
    public function test_a_resolved_concern_cannot_be_changed(string $status, array $extra): void
    {
        [$concern] = $this->assignedConcern('resolved');
        $before = $this->historyCount($concern);

        $this->update($concern, $status, 'resolved', $extra)
            ->assertStatus(409)
            ->assertJsonPath('message', 'This concern is already resolved. A resolved concern cannot be changed.');

        $this->assertUnchanged($concern, 'resolved', $before);
    }

    public function test_a_stale_expected_status_is_refused(): void
    {
        [$concern] = $this->assignedConcern('inProgress');
        $before = $this->historyCount($concern);

        // The user still sees Assigned; work was already started elsewhere.
        $this->update($concern, 'in_progress', 'assigned')
            ->assertStatus(409)
            ->assertJsonPath('message', 'This concern was updated in the meantime. Reload it to see its current status.');

        $this->assertUnchanged($concern, 'in_progress', $before);
    }

    // --- Validation (422) ---------------------------------------------------------------

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function invalidUpdates(): array
    {
        return [
            'missing status' => [['expected_status' => 'assigned'], 'status'],
            'back to assigned' => [['status' => 'assigned', 'expected_status' => 'assigned'], 'status'],
            'unknown status' => [['status' => 'closed', 'expected_status' => 'assigned'], 'status'],
            'status as array' => [['status' => ['in_progress'], 'expected_status' => 'assigned'], 'status'],
            'missing expected status' => [['status' => 'in_progress'], 'expected_status'],
            'unknown expected status' => [['status' => 'in_progress', 'expected_status' => 'closed'], 'expected_status'],
            'remarks when starting work' => [['status' => 'in_progress', 'expected_status' => 'assigned', 'remarks' => self::RESOLUTION], 'remarks'],
            'internal note too long' => [['status' => 'in_progress', 'expected_status' => 'assigned', 'internal_note' => str_repeat('a', 1001)], 'internal_note'],
            'internal note as array' => [['status' => 'in_progress', 'expected_status' => 'assigned', 'internal_note' => ['x']], 'internal_note'],
        ];
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('invalidUpdates')]
    public function test_invalid_updates_are_refused(array $body, string $field): void
    {
        [$concern] = $this->assignedConcern();
        $before = $this->historyCount($concern);

        $this->postJson($this->url($concern), $body)
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonValidationErrors([$field]);

        $this->assertUnchanged($concern, 'assigned', $before);
    }

    /** @return array<string, array{0: mixed, 1: string}> */
    public static function invalidResolutionRemarks(): array
    {
        return [
            'missing' => [null, 'Describe how the concern was resolved. The resident will see this.'],
            'only spaces' => ['     ', 'Describe how the concern was resolved. The resident will see this.'],
            'too short' => ['Fixed it.', 'Write at least 10 characters about how the concern was resolved.'],
            'too long' => [str_repeat('a', 1001), 'Keep the resolution remarks under 1,000 characters.'],
            'not text' => [['fixed'], 'The remarks field must be a string.'],
        ];
    }

    #[DataProvider('invalidResolutionRemarks')]
    public function test_resolving_requires_valid_resolution_remarks(mixed $remarks, string $message): void
    {
        [$concern] = $this->assignedConcern('inProgress');
        $before = $this->historyCount($concern);

        $this->update($concern, 'resolved', 'in_progress', $remarks === null ? [] : ['remarks' => $remarks])
            ->assertUnprocessable()
            ->assertJsonPath('errors.remarks.0', $message);

        $this->assertUnchanged($concern, 'in_progress', $before);
    }

    public function test_remarks_of_exactly_ten_and_one_thousand_characters_are_accepted(): void
    {
        [$first] = $this->assignedConcern('inProgress');
        $this->update($first, 'resolved', 'in_progress', ['remarks' => str_repeat('a', 10)])->assertOk();

        [$second] = $this->assignedConcern('inProgress');
        $this->update($second, 'resolved', 'in_progress', ['remarks' => str_repeat('b', 1000), 'internal_note' => str_repeat('c', 1000)])->assertOk();
    }

    // --- Authorization (D5): the current assignee only ------------------------------------

    /** @return array<string, array{0: string}> */
    public static function otherStaffRoles(): array
    {
        return [
            'administrator' => [Role::ADMINISTRATOR],
            'authorized personnel' => [Role::AUTHORIZED_PERSONNEL],
            'other assigned personnel' => [Role::ASSIGNED_PERSONNEL],
        ];
    }

    #[DataProvider('otherStaffRoles')]
    public function test_staff_who_are_not_the_assignee_are_refused(string $role): void
    {
        [$concern] = $this->assignedConcern();
        $before = $this->historyCount($concern);
        $this->actingAsRole($role);

        $this->update($concern, 'in_progress', 'assigned')
            ->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', ConcernStatusService::NOT_ASSIGNEE_MESSAGE);

        $this->assertUnchanged($concern, 'assigned', $before);
    }

    public function test_an_administrator_who_can_view_the_concern_still_cannot_resolve_it(): void
    {
        [$concern] = $this->assignedConcern('inProgress');
        $this->actingAsRole(Role::ADMINISTRATOR);

        $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertOk()
            ->assertJsonPath('data.permissions.can_start_work', false)
            ->assertJsonPath('data.permissions.can_resolve', false);
        $this->update($concern, 'resolved', 'in_progress', ['remarks' => self::RESOLUTION])->assertForbidden();
    }

    public function test_a_resident_account_is_refused(): void
    {
        [$concern] = $this->assignedConcern();
        $this->actingAsRole(Role::RESIDENT);

        $this->update($concern, 'in_progress', 'assigned')->assertForbidden();
        $this->assertSame('assigned', $concern->fresh()->status);
    }

    public function test_a_guest_is_refused(): void
    {
        [$concern] = $this->assignedConcern();
        $this->app['auth']->forgetGuards();

        $this->update($concern, 'in_progress', 'assigned')->assertUnauthorized();
        $this->assertSame('assigned', $concern->fresh()->status);
    }

    public function test_a_former_assignee_is_refused(): void
    {
        [$concern, $former] = $this->assignedConcern();
        $successor = Personnel::factory()->create();
        Assignment::where('concern_id', $concern->concern_id)->update(['is_current' => false]);
        Assignment::create([
            'concern_id' => $concern->concern_id,
            'assigned_personnel_id' => $successor->personnel_id,
            'confirmed_by' => $concern->classified_by,
            'is_current' => true,
        ]);

        $this->actAs($former->user);
        $this->update($concern, 'in_progress', 'assigned')
            ->assertForbidden()
            ->assertJsonPath('message', ConcernStatusService::NOT_ASSIGNEE_MESSAGE);

        $this->actAs($successor->user);
        $this->update($concern, 'in_progress', 'assigned')->assertOk();
    }

    public function test_an_assignee_whose_office_membership_is_inactive_is_refused(): void
    {
        [$concern, $assignee] = $this->assignedConcern();
        $assignee->update(['status' => 'inactive']);
        $before = $this->historyCount($concern);

        $this->update($concern, 'in_progress', 'assigned')
            ->assertForbidden()
            ->assertJsonPath('message', ConcernStatusService::NOT_ASSIGNEE_MESSAGE);

        $this->assertUnchanged($concern, 'assigned', $before);
    }

    public function test_an_assignee_whose_account_is_inactive_is_refused(): void
    {
        [$concern, $assignee] = $this->assignedConcern();
        $assignee->user->update(['account_status' => 'inactive']);
        $this->actAs($assignee->user);

        $this->update($concern, 'in_progress', 'assigned')->assertForbidden();
        $this->assertSame('assigned', $concern->fresh()->status);

        // The policy refuses it too, not only the middleware.
        $this->assertTrue(Gate::forUser($assignee->user->fresh())->denies('updateStatus', $concern));
    }

    public function test_an_assignee_whose_role_is_no_longer_assignable_is_refused(): void
    {
        [$concern, $assignee] = $this->assignedConcern();
        $assignee->user->update(['role_id' => Role::where('role_key', Role::ADMINISTRATOR)->value('role_id')]);
        $this->actAs($assignee->user);

        $this->update($concern, 'in_progress', 'assigned')->assertForbidden();
        $this->assertSame('assigned', $concern->fresh()->status);
    }

    public function test_authorization_is_checked_before_validation(): void
    {
        [$concern] = $this->assignedConcern();
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->postJson($this->url($concern), ['status' => 'nonsense'])->assertForbidden();
    }

    public function test_the_service_repeats_the_assignee_check_under_the_lock(): void
    {
        [$concern] = $this->assignedConcern();
        $other = User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create();

        try {
            app(ConcernStatusService::class)->update($concern, $other, ['status' => 'in_progress', 'expected_status' => 'assigned']);
            $this->fail('A user who is not the current assignee was allowed to update the status.');
        } catch (AccessDeniedHttpException $e) {
            $this->assertSame(ConcernStatusService::NOT_ASSIGNEE_MESSAGE, $e->getMessage());
        }
        $this->assertSame('assigned', $concern->fresh()->status);
    }

    public function test_an_unknown_concern_returns_404(): void
    {
        $this->actingAsRole(Role::ASSIGNED_PERSONNEL);

        $this->postJson('/api/v1/staff/concerns/999999/status', ['status' => 'in_progress', 'expected_status' => 'assigned'])
            ->assertNotFound()
            ->assertJsonPath('success', false);
    }

    // --- Permissions in the concern detail -----------------------------------------------

    public function test_the_detail_offers_each_action_only_to_the_assignee_at_the_right_status(): void
    {
        $assignee = Personnel::factory()->create();
        $concerns = [
            'assigned' => Concern::factory()->assigned($assignee)->create(),
            'in_progress' => Concern::factory()->inProgress($assignee)->create(),
            'resolved' => Concern::factory()->resolved($assignee)->create(),
        ];
        $expected = ['assigned' => [true, false], 'in_progress' => [false, true], 'resolved' => [false, false]];

        foreach ($concerns as $status => $concern) {
            $this->actAs($assignee->user);
            $permissions = $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertOk()->json('data.permissions');
            $this->assertSame(['can_review', 'can_request_analysis', 'can_start_work', 'can_resolve'], array_keys($permissions));
            $this->assertSame($expected[$status], [$permissions['can_start_work'], $permissions['can_resolve']], "Assignee at {$status}");

            $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
            $permissions = $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertOk()->json('data.permissions');
            $this->assertSame([false, false], [$permissions['can_start_work'], $permissions['can_resolve']], "Reviewer at {$status}");
        }
    }

    public function test_the_detail_offers_no_action_through_an_inactive_membership(): void
    {
        [$concern, $assignee] = $this->assignedConcern();
        $assignee->update(['status' => 'inactive']);

        $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertOk()
            ->assertJsonPath('data.permissions.can_start_work', false);
    }

    // --- Visibility (D6): public resolution remark, private internal note ------------------

    public function test_the_resident_sees_the_resolution_but_never_the_internal_note(): void
    {
        [$concern] = $this->assignedConcern();
        $this->update($concern, 'in_progress', 'assigned', ['internal_note' => 'Started: '.self::NOTE])->assertOk();
        $this->update($concern, 'resolved', 'in_progress', ['remarks' => self::RESOLUTION, 'internal_note' => self::NOTE])->assertOk();

        $this->app['auth']->forgetGuards();
        $response = $this->postJson('/api/v1/public/concerns/track', ['reference_no' => $concern->reference_no, 'contact_number' => $concern->contact_number])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');

        $timeline = $response->json('data.timeline');
        $this->assertSame(['submitted', 'for_review', 'assigned', 'in_progress', 'resolved'], array_column($timeline, 'status'));
        $this->assertSame(PublicHistoryWording::IN_PROGRESS, $timeline[3]['remarks']);
        $this->assertSame([self::RESOLUTION, true], [$timeline[4]['remarks'], $timeline[4]['is_resolution']]);
        $this->assertStringNotContainsString(self::NOTE, $response->getContent());
        $this->assertStringNotContainsString('Internal:', $response->getContent());
    }

    public function test_staff_see_the_internal_note_marked_as_internal(): void
    {
        [$concern] = $this->assignedConcern('inProgress');
        $this->update($concern, 'resolved', 'in_progress', ['remarks' => self::RESOLUTION, 'internal_note' => self::NOTE])->assertOk();

        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $history = collect($this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertOk()->json('data.history'));

        $note = $history->firstWhere('remarks', self::NOTE);
        $this->assertSame([false, false], [$note['is_public'], $note['is_resolution']]);
        $resolution = $history->firstWhere('remarks', self::RESOLUTION);
        $this->assertSame([true, true], [$resolution['is_public'], $resolution['is_resolution']]);
    }

    // --- API versioning ---------------------------------------------------------------------

    public function test_the_legacy_alias_works_with_deprecation_headers(): void
    {
        [$concern] = $this->assignedConcern();

        $this->postJson($this->url($concern, ApiVersion::LEGACY_PREFIX), ['status' => 'in_progress', 'expected_status' => 'assigned'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress')
            ->assertHeader('Deprecation', ApiVersion::legacyDeprecationHeader())
            ->assertHeader('Link', '</api/v1/staff/concerns/'.$concern->concern_id.'/status>; rel="successor-version"');
    }

    public function test_the_v1_route_has_no_deprecation_header(): void
    {
        [$concern] = $this->assignedConcern();

        $this->update($concern, 'in_progress', 'assigned')->assertOk()->assertHeaderMissing('Deprecation');
    }
}
