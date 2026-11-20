<?php

namespace Tests\Feature\Integrity;

use App\Models\Assignment;
use App\Models\Concern;
use App\Models\ConcernStatusHistory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\User;
use App\Services\Concerns\ConcernReviewService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Admin\AdminTestCase;
use Tests\Feature\Concerns\ConcernTestHelpers;
use Tests\Feature\Review\ReviewFixtures;

/**
 * Assignment integrity (REQUIREMENTS_SPECIFICATION.md D9, SEC-2, SEC-5, SEC-6, SEC-10):
 * one current assignment per concern (database guard M2 and the review lock),
 * assignment history that is never rewritten or deleted, eligibility and reviewer
 * checks repeated under the lock, and the standard 409 for duplicates.
 *
 * Real row-lock behaviour needs MySQL; see backend/tests/Manual/mysql/run-assignment-integrity.sh.
 */
class AssignmentIntegrityTest extends AdminTestCase
{
    use ConcernTestHelpers, ReviewFixtures;

    private const MIGRATION = '2026_11_21_100001_add_current_assignment_guard_to_assignments';

    private const GUARD = 'uq_assignments_current_concern';

    private Concern $concern;

    private Office $office;

    private Personnel $personnel;

    private int $infrastructure;

    protected function setUp(): void
    {
        parent::setUp();
        $this->submitConcern()->assertCreated();
        $this->concern = Concern::sole();
        $this->infrastructure = $this->categoryId('Infrastructure');
        $this->office = $this->office();
        $this->personnel = $this->personnelIn($this->office, Role::ASSIGNED_PERSONNEL, ['full_name' => 'Integrity Field Worker']);
        $this->rule($this->infrastructure, $this->office);
    }

    private function migration(): Migration
    {
        return require database_path('migrations/'.self::MIGRATION.'.php');
    }

    private function hasGuard(): bool
    {
        return collect(Schema::getIndexes('assignments'))->contains(fn (array $index) => $index['name'] === self::GUARD && $index['unique']);
    }

    /** A raw row, bypassing the application, as a buggy path or another client could write it. */
    private function insertAssignment(int $concernId, bool $current, ?int $personnelId = null): void
    {
        DB::table('assignments')->insert([
            'concern_id' => $concernId,
            'assigned_personnel_id' => $personnelId ?? $this->personnel->personnel_id,
            'confirmed_by' => User::factory()->role(Role::AUTHORIZED_PERSONNEL)->create()->user_id,
            'is_current' => $current,
        ]);
    }

    private function assign(?Personnel $personnel = null, ?Concern $concern = null): TestResponse
    {
        $concern ??= $this->concern;

        return $this->postJson("/api/v1/staff/concerns/{$concern->concern_id}/review", [
            'ai_id' => null,
            'category_id' => $this->infrastructure,
            'office_id' => $this->office->office_id,
            'personnel_id' => ($personnel ?? $this->personnel)->personnel_id,
        ]);
    }

    private function currentCount(?Concern $concern = null): int
    {
        return Assignment::where('concern_id', ($concern ?? $this->concern)->concern_id)->where('is_current', true)->count();
    }

    // --- Database guard (migration M2) -------------------------------------------------

    public function test_the_database_guard_is_installed_by_the_migrations(): void
    {
        $this->assertTrue($this->hasGuard(), 'uq_assignments_current_concern is missing');
        $this->assertTrue(DB::table('migrations')->where('migration', self::MIGRATION)->exists(), 'The migration is not recorded.');
    }

    public function test_the_database_refuses_a_second_current_assignment(): void
    {
        $this->insertAssignment($this->concern->concern_id, current: true);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertAssignment($this->concern->concern_id, current: true);
    }

    public function test_historical_assignments_are_unlimited_and_a_new_current_one_is_allowed_after_ending_the_old(): void
    {
        foreach (range(1, 3) as $_) {
            $this->insertAssignment($this->concern->concern_id, current: false);
        }
        $this->insertAssignment($this->concern->concern_id, current: true);
        Assignment::where('concern_id', $this->concern->concern_id)->where('is_current', true)->update(['is_current' => false]);
        $this->insertAssignment($this->concern->concern_id, current: true);

        $this->assertSame(5, Assignment::where('concern_id', $this->concern->concern_id)->count());
        $this->assertSame(1, $this->currentCount());
    }

    public function test_each_concern_may_have_its_own_current_assignment(): void
    {
        $other = Concern::factory()->create();
        $this->insertAssignment($this->concern->concern_id, current: true);
        $this->insertAssignment($other->concern_id, current: true);

        $this->assertSame(2, Assignment::where('is_current', true)->count());
    }

    public function test_the_migration_refuses_existing_duplicates_and_changes_nothing(): void
    {
        $migration = $this->migration();
        $migration->down();
        $this->assertFalse($this->hasGuard());

        $this->insertAssignment($this->concern->concern_id, current: true);
        $this->insertAssignment($this->concern->concern_id, current: true);
        $rows = DB::table('assignments')->orderBy('assignment_id')->get()->toArray();

        try {
            $migration->up();
            $this->fail('The migration ran although a concern has two current assignments.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('1 concern(s) have more than one current assignment', $e->getMessage());
            $this->assertStringContainsString("concern_id: {$this->concern->concern_id}", $e->getMessage());
            $this->assertStringContainsString('Nothing was changed', $e->getMessage());
        }
        $this->assertFalse($this->hasGuard());
        $this->assertEquals($rows, DB::table('assignments')->orderBy('assignment_id')->get()->toArray(), 'The migration changed assignment rows.');

        // After an approved correction, the migration applies, and running it again changes nothing.
        DB::table('assignments')->where('assignment_id', $rows[0]->assignment_id)->update(['is_current' => false]);
        $migration->up();
        $this->assertTrue($this->hasGuard());
        $migration->up();
        $this->assertTrue($this->hasGuard());
        $this->assertSame(2, DB::table('assignments')->count());
    }

    public function test_rolling_back_removes_only_the_guard(): void
    {
        $this->insertAssignment($this->concern->concern_id, current: false);
        $this->insertAssignment($this->concern->concern_id, current: true);
        $rows = DB::table('assignments')->orderBy('assignment_id')->get()->toArray();

        $this->migration()->down();

        $this->assertFalse($this->hasGuard());
        $this->assertEquals($rows, DB::table('assignments')->orderBy('assignment_id')->get()->toArray());
        $this->migration()->down();
        $this->assertFalse($this->hasGuard(), 'A second rollback must also succeed without changes.');
    }

    // --- The review workflow --------------------------------------------------------------

    public function test_a_reviewed_assignment_creates_exactly_one_current_assignment(): void
    {
        $reviewer = $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);

        $this->assign()->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.assignment.personnel', 'Integrity Field Worker');

        $assignment = Assignment::sole();
        $this->assertSame([true, $this->personnel->personnel_id, $reviewer->user_id], [$assignment->is_current, $assignment->assigned_personnel_id, $assignment->confirmed_by]);
    }

    public function test_assigning_an_already_assigned_concern_returns_the_standard_409(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->assign()->assertOk();
        $history = ConcernStatusHistory::count();

        $this->assign($this->personnelIn($this->office))
            ->assertStatus(409)
            ->assertExactJson(['success' => false, 'message' => ConcernReviewService::ALREADY_ASSIGNED]);

        $this->assertSame(1, Assignment::count());
        $this->assertSame($history, ConcernStatusHistory::count());
    }

    public function test_a_concern_with_a_current_assignment_cannot_be_reclassified_even_when_its_status_lags(): void
    {
        // Inconsistent data (a current assignment while the concern still says For Review),
        // as an interrupted external change could leave it: the review must still refuse.
        $this->concern->update(['status' => 'for_review']);
        $this->insertAssignment($this->concern->concern_id, current: true);
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $history = ConcernStatusHistory::count();

        foreach ([['category_id' => $this->infrastructure], ['category_id' => $this->infrastructure, 'office_id' => $this->office->office_id, 'personnel_id' => $this->personnelIn($this->office)->personnel_id]] as $decision) {
            $this->postJson("/api/v1/staff/concerns/{$this->concern->concern_id}/review", ['ai_id' => null, ...$decision])
                ->assertStatus(409)
                ->assertJsonPath('message', ConcernReviewService::ALREADY_ASSIGNED);
        }

        $this->assertSame([1, null, $history], [Assignment::count(), $this->concern->fresh()->category_id, ConcernStatusHistory::count()]);
    }

    public function test_a_duplicate_refused_by_the_database_returns_the_standard_409_and_saves_nothing(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $history = ConcernStatusHistory::count();

        // Another writer inserts a current assignment at the last moment, after the
        // service checked the concern: only the database guard can stop the second one.
        Assignment::creating(function (Assignment $assignment) {
            DB::table('assignments')->insert([
                'concern_id' => $assignment->concern_id,
                'assigned_personnel_id' => $assignment->assigned_personnel_id,
                'confirmed_by' => $assignment->confirmed_by,
                'is_current' => true,
            ]);
        });

        $this->assign()
            ->assertStatus(409)
            ->assertExactJson(['success' => false, 'message' => ConcernReviewService::ALREADY_ASSIGNED]);

        // The whole review was rolled back: no assignment, no classification, no history.
        $this->assertSame(0, Assignment::count());
        $this->assertSame($history, ConcernStatusHistory::count());
        $this->assertSame(['submitted', null], [$this->concern->fresh()->status, $this->concern->fresh()->category_id]);
    }

    public function test_an_assignee_deactivated_while_the_request_runs_is_refused(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->deactivateWhenTheConcernIsLocked(fn () => User::whereKey($this->personnel->user_id)->update(['account_status' => 'inactive']));

        $this->assign()->assertUnprocessable()->assertJsonPath('errors.personnel_id.0', "The selected personnel's account is not active.");
        $this->assertSame(0, Assignment::count());
    }

    public function test_a_membership_deactivated_while_the_request_runs_is_refused(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->deactivateWhenTheConcernIsLocked(fn () => Personnel::whereKey($this->personnel->personnel_id)->update(['status' => 'inactive']));

        $this->assign()->assertUnprocessable()->assertJsonPath('errors.personnel_id.0', 'The selected personnel record is inactive.');
        $this->assertSame(0, Assignment::count());
    }

    public function test_an_office_deactivated_while_the_request_runs_is_refused(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->deactivateWhenTheConcernIsLocked(fn () => Office::whereKey($this->office->office_id)->update(['status' => 'inactive']));

        $this->assign()->assertUnprocessable();
        $this->assertSame(0, Assignment::count());
    }

    public function test_a_reviewer_deactivated_while_the_request_runs_cannot_assign(): void
    {
        $reviewer = $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->deactivateWhenTheConcernIsLocked(fn () => User::whereKey($reviewer->user_id)->update(['account_status' => 'inactive']));

        $this->assign()
            ->assertForbidden()
            ->assertExactJson(['success' => false, 'message' => ConcernReviewService::REVIEWER_NOT_ALLOWED]);
        $this->assertSame(0, Assignment::count());
        $this->assertNull($this->concern->fresh()->category_id, 'The classification must be rolled back too.');
    }

    public function test_a_reviewer_whose_role_changed_while_the_request_runs_cannot_assign(): void
    {
        $reviewer = $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->deactivateWhenTheConcernIsLocked(fn () => User::whereKey($reviewer->user_id)->update(['role_id' => Role::where('role_key', Role::ASSIGNED_PERSONNEL)->value('role_id')]));

        $this->assign()->assertForbidden()->assertJsonPath('message', ConcernReviewService::REVIEWER_NOT_ALLOWED);
        $this->assertSame(0, Assignment::count());
    }

    /**
     * Runs $change once, right after the service locks the concern row (the second
     * time the concern is read: route binding is the first). It stands in for an
     * administrator acting between the authorization check and the assignment.
     */
    private function deactivateWhenTheConcernIsLocked(callable $change): void
    {
        $reads = 0;
        Concern::retrieved(function () use (&$reads, $change) {
            if (++$reads === 2) {
                $change();
            }
        });
    }

    /** @return array<string, array{0: string|null}> */
    public static function rolesThatMayNotAssign(): array
    {
        return [
            'assigned personnel' => [Role::ASSIGNED_PERSONNEL],
            'resident account' => [Role::RESIDENT],
            'guest' => [null],
        ];
    }

    #[DataProvider('rolesThatMayNotAssign')]
    public function test_only_reviewers_may_create_assignments(?string $role): void
    {
        if ($role !== null) {
            $this->actingAsRole($role);
        }

        $this->assign()->assertStatus($role === null ? 401 : 403)->assertJsonPath('success', false);
        $this->assertSame(0, Assignment::count());
    }

    public function test_the_assignee_cannot_assign_a_concern_to_themselves(): void
    {
        Sanctum::actingAs($this->personnel->user);

        $this->assign()->assertForbidden();
        $this->assertSame(0, Assignment::count());
    }

    public function test_only_the_review_service_creates_assignments(): void
    {
        $writers = collect(File::allFiles(app_path()))
            ->filter(fn ($file) => preg_match('/Assignment::(create|insert|forceCreate|updateOrCreate|firstOrCreate)\(|new Assignment\b|assignments\(\)->(create|save|insert)|table\([\'"]assignments[\'"]\)->(insert|update|delete|upsert)/', $file->getContents()) === 1)
            ->map(fn ($file) => str_replace('\\', '/', $file->getRelativePathname()))
            ->values()
            ->all();

        $this->assertSame(['Services/Concerns/ConcernReviewService.php'], $writers);
    }

    // --- History through the model ----------------------------------------------------

    public function test_an_assignment_can_be_ended_but_never_rewritten_reopened_or_deleted(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->assign()->assertOk();
        $assignment = Assignment::sole();
        $other = $this->personnelIn($this->office);

        foreach ([
            'change assignee' => ['assigned_personnel_id' => $other->personnel_id],
            'change concern' => ['concern_id' => Concern::factory()->create()->concern_id],
            'change remarks' => ['remarks' => 'Rewritten'],
        ] as $label => $change) {
            try {
                $assignment->fresh()->update($change);
                $this->fail("Allowed: {$label}");
            } catch (LogicException) {
            }
        }

        try {
            $assignment->fresh()->delete();
            $this->fail('An assignment was deleted.');
        } catch (LogicException) {
        }

        $assignment->fresh()->update(['is_current' => false]);
        try {
            $assignment->fresh()->update(['is_current' => true]);
            $this->fail('An ended assignment was made current again.');
        } catch (LogicException) {
        }

        $this->assertSame([1, false, $this->personnel->personnel_id], [Assignment::count(), Assignment::sole()->is_current, Assignment::sole()->assigned_personnel_id]);
    }

    public function test_the_current_assignment_is_identified_consistently_across_history(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->assign()->assertOk();
        $first = Assignment::sole();

        // Reassignment is out of scope for this release (D12); this simulates its data shape.
        $successor = $this->personnelIn($this->office, Role::ASSIGNED_PERSONNEL, ['full_name' => 'Integrity Successor']);
        $first->update(['is_current' => false]);
        $this->insertAssignment($this->concern->concern_id, current: true, personnelId: $successor->personnel_id);

        $concern = $this->concern->fresh();
        $this->assertSame(2, $concern->assignments()->count(), 'History is kept.');
        $this->assertSame($successor->personnel_id, $concern->currentAssignment->assigned_personnel_id);
        $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertOk()->assertJsonPath('data.assignment.personnel', 'Integrity Successor');

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->personnel->user->fresh());
        $this->getJson('/api/v1/staff/overview')->assertOk()->assertJsonPath('data.concerns.total', 0);
        $this->getJson("/api/v1/staff/concerns/{$concern->concern_id}")->assertForbidden();

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($successor->user);
        $this->getJson('/api/v1/staff/overview')->assertOk()->assertJsonPath('data.concerns.total', 1);
    }

    // --- Concern Status Lifecycle regression ------------------------------------------------

    public function test_the_lifecycle_still_works_on_an_assignment_made_through_the_review(): void
    {
        $this->actingAsRole(Role::AUTHORIZED_PERSONNEL);
        $this->assign()->assertOk();

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->personnel->user);
        $url = "/api/v1/staff/concerns/{$this->concern->concern_id}/status";
        $this->postJson($url, ['status' => 'in_progress', 'expected_status' => 'assigned'])->assertOk();
        $this->postJson($url, ['status' => 'resolved', 'expected_status' => 'in_progress', 'remarks' => 'The damaged post was replaced.'])->assertOk();

        $this->assertSame(['resolved', 1, 1], [$this->concern->fresh()->status, Assignment::count(), $this->currentCount()]);
    }
}
