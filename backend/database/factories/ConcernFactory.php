<?php

namespace Database\Factories;

use App\Models\Assignment;
use App\Models\Barangay;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\ConcernStatusHistory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\RoutingDestination;
use App\Models\User;
use App\Services\Concerns\PublicHistoryWording;
use App\Services\ReferenceNumberService;
use App\Services\RoutingConfigurationService;
use Database\Factories\Concerns\CreatesWorkflowReviewers;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Test-only factory for citizen concerns. Records look like real submissions:
 * a genuine random reference number, a normalized mobile number, an active
 * barangay, and the initial public "submitted" history entry.
 *
 * The states follow the real workflow and write the same fields and history
 * entries: forReview() and assigned() follow ConcernReviewService (Phase 6),
 * inProgress() and resolved() follow ConcernStatusService (Phase 8), with the
 * entries written by the assignee.
 *
 * Needs the reference data from DatabaseSeeder (barangays and categories), as
 * UserFactory needs the roles.
 *
 * @extends Factory<Concern>
 */
class ConcernFactory extends Factory
{
    use CreatesWorkflowReviewers;

    /** Same wording as ConcernSubmissionService. */
    public const RECEIVED_REMARK = 'Concern received through the BarangayAssist public portal.';

    private const DESCRIPTIONS = [
        'The streetlight near the basketball court has not worked for three nights.',
        'Garbage has not been collected on our street for over a week and is starting to smell.',
        'A large pothole on the road near the chapel is causing motorcycles to swerve.',
        'The drainage canal beside the school is clogged and floods the road when it rains.',
        'A fallen tree branch is blocking half of the road leading to the health center.',
    ];

    private const LANDMARKS = ['near the chapel', 'beside the elementary school', 'in front of the covered court', 'near the barangay hall', 'along the main road'];

    public function definition(): array
    {
        return [
            'reference_no' => fn () => app(ReferenceNumberService::class)->concern(),
            'user_id' => null,
            'barangay_id' => fn () => self::activeBarangayId(),
            'category_id' => null,
            'office_id' => null,
            'submitter_name' => fake()->name(),
            'contact_number' => fake()->numerify('09#########'),
            'contact_email' => fake()->optional()->safeEmail(),
            'location' => 'Purok '.fake()->numberBetween(1, 7).', '.fake()->randomElement(self::LANDMARKS),
            'description' => fake()->randomElement(self::DESCRIPTIONS),
            'status' => 'submitted',
        ];
    }

    /**
     * Creates the concern and everything its states add (reviewer, history,
     * personnel, routing rule, assignment) in one transaction, so a refused
     * assigned() leaves nothing behind. Inside a test's own transaction this is
     * a savepoint. count(n)->create() is all-or-nothing; createMany() creates
     * each record in its own transaction.
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        return DB::transaction(fn () => parent::create($attributes, $parent));
    }

    public function configure(): static
    {
        return $this->afterCreating(function (Concern $concern) {
            ConcernStatusHistory::create([
                'concern_id' => $concern->concern_id,
                'updated_by' => null,
                'previous_status' => null,
                'new_status' => 'submitted',
                'remarks' => self::RECEIVED_REMARK,
                'is_public' => true,
            ]);
        });
    }

    /**
     * Classified by a reviewer and waiting for assignment (For Review).
     * Without $reviewer, a new Authorized Personnel account classifies it.
     * A supplied reviewer or category the real review would refuse is rejected.
     */
    public function forReview(?User $reviewer = null, ?ConcernCategory $category = null): static
    {
        if ($reviewer !== null) {
            self::assertReviewer($reviewer);
        }
        if ($category !== null && $category->status !== 'active') {
            throw new LogicException("Category {$category->category_id} is inactive: the review only accepts active categories.");
        }

        return $this->state(fn () => [
            'category_id' => $category?->category_id ?? self::activeCategoryId(),
            'classified_by' => fn () => ($reviewer ?? self::defaultReviewer())->user_id,
            'classified_at' => now(),
            'status' => 'for_review',
        ])->afterCreating(function (Concern $concern) {
            $this->history($concern, 'submitted', 'for_review', PublicHistoryWording::UNDER_REVIEW);
        });
    }

    /**
     * Classified and assigned to personnel (Assigned), with a current assignment
     * confirmed by the reviewer. Use create(), not make().
     *
     * - Without $personnel, an Assigned Personnel account is created in the office the
     *   concern's category is routed to, or in a new test office when it has no route.
     * - Supplied personnel must pass RoutingConfigurationService::assignmentProblem().
     * - The assignee's office must be the municipal route of the concern's category,
     *   as the real review requires (see ensureRoutingDestination(), which may switch
     *   the concern to a category that routes there). Barangay offices are refused.
     */
    public function assigned(?Personnel $personnel = null, ?User $reviewer = null): static
    {
        if ($personnel !== null) {
            self::assertAssignable($personnel);
        }

        return $this->forReview($reviewer)
            ->state(fn () => ['status' => 'assigned'])
            ->afterCreating(function (Concern $concern) use ($personnel) {
                $assignee = $personnel ?? self::defaultAssignee($concern);
                self::ensureRoutingDestination($concern, $assignee);

                Assignment::create([
                    'concern_id' => $concern->concern_id,
                    'assigned_personnel_id' => $assignee->personnel_id,
                    'confirmed_by' => $concern->classified_by,
                    'remarks' => null,
                    'is_current' => true,
                ]);
                $concern->update(['office_id' => $assignee->office_id]);
                $this->history($concern, 'for_review', 'assigned', PublicHistoryWording::ASSIGNED);
            });
    }

    /**
     * Work started by the assignee (In Progress), with the same public entry
     * ConcernStatusService writes. Takes the same arguments as assigned().
     */
    public function inProgress(?Personnel $personnel = null, ?User $reviewer = null): static
    {
        return $this->assigned($personnel, $reviewer)
            ->state(fn () => ['status' => 'in_progress'])
            ->afterCreating(function (Concern $concern) {
                $this->history($concern, 'assigned', 'in_progress', PublicHistoryWording::IN_PROGRESS, self::assigneeUserId($concern));
            });
    }

    /**
     * Resolved by the assignee, with a public resolution entry (is_resolution = 1)
     * carrying $remarks, as ConcernStatusService writes it. Takes the same
     * arguments as assigned().
     */
    public function resolved(?Personnel $personnel = null, ?User $reviewer = null, string $remarks = 'The reported problem was fixed by the responsible office.'): static
    {
        return $this->inProgress($personnel, $reviewer)
            ->state(fn () => ['status' => 'resolved'])
            ->afterCreating(function (Concern $concern) use ($remarks) {
                $this->history($concern, 'in_progress', 'resolved', $remarks, self::assigneeUserId($concern), resolution: true);
            });
    }

    private function history(Concern $concern, string $from, string $to, string $remarks, ?int $updatedBy = null, bool $resolution = false): void
    {
        ConcernStatusHistory::create([
            'concern_id' => $concern->concern_id,
            'updated_by' => $updatedBy ?? $concern->classified_by,
            'previous_status' => $from,
            'new_status' => $to,
            'remarks' => $remarks,
            'is_public' => true,
            'is_resolution' => $resolution,
        ]);
    }

    private static function assigneeUserId(Concern $concern): int
    {
        return (int) Assignment::where('concern_id', $concern->concern_id)->where('is_current', true)
            ->join('personnel', 'personnel.personnel_id', '=', 'assignments.assigned_personnel_id')
            ->value('personnel.user_id');
    }

    private static function assertAssignable(Personnel $personnel): void
    {
        $current = $personnel->fresh(['user.role', 'office']);
        $problem = RoutingConfigurationService::assignmentProblem($current, (int) $current?->office_id);

        if ($problem !== null) {
            throw new LogicException("Personnel {$personnel->personnel_id} cannot be assigned: {$problem}");
        }
    }

    /**
     * Makes the assignee's office the municipal route of the concern's category, as
     * the real review requires (automatic routing: the reviewer can only assign to
     * the routed office). Existing routing configuration is never changed or worked
     * around:
     * - a barangay office is refused (D2: only municipal offices are destinations);
     * - an existing but unusable rule for this category and office (for example an
     *   inactive one) stops the factory;
     * - when the category already routes elsewhere (or is ambiguous), another active
     *   category already routed to the office is used, or else a category without an
     *   active municipality-wide rule gets a new rule to the office. The concern's
     *   category is changed accordingly; it is test data confirmed by a reviewer.
     * - when every active category already routes to other offices, the factory stops.
     */
    /** A new Assigned Personnel account in the category's routed office, or in a new test office. */
    private static function defaultAssignee(Concern $concern): Personnel
    {
        $officeId = app(RoutingConfigurationService::class)->municipalDestination($concern->category_id)->officeId();

        return $officeId === null
            ? Personnel::factory()->create()
            : Personnel::factory()->inOffice(Office::findOrFail($officeId))->create();
    }

    private static function ensureRoutingDestination(Concern $concern, Personnel $assignee): void
    {
        $routing = app(RoutingConfigurationService::class);
        $officeId = (int) $assignee->office_id;

        if (Office::whereKey($officeId)->value('barangay_id') !== null) {
            throw new LogicException("Office {$officeId} is a barangay office. Only municipal offices are routing destinations (D2), so concerns cannot be assigned there.");
        }

        if ($routing->municipalDestination($concern->category_id)->officeId() === $officeId) {
            return;
        }

        $unusable = RoutingDestination::where('category_id', $concern->category_id)->where('office_id', $officeId)->whereNull('barangay_id')->exists();
        if ($unusable) {
            throw new LogicException("A municipality-wide routing rule for category {$concern->category_id} and office {$officeId} exists but is not usable (inactive, or another rule is also active, so it does not route the category). ConcernFactory does not change or work around existing routing configuration.");
        }

        $categories = ConcernCategory::where('status', 'active')->orderBy('category_id')->pluck('category_id')
            ->sortBy(fn (int $id) => $id === (int) $concern->category_id ? 0 : 1)->values();

        foreach ($categories as $categoryId) {
            if ($routing->municipalDestination($categoryId)->officeId() === $officeId) {
                $concern->update(['category_id' => $categoryId]);

                return;
            }
        }

        foreach ($categories as $categoryId) {
            $free = RoutingConfigurationService::activeMunicipalRuleFor($categoryId) === null
                && RoutingDestination::where('category_id', $categoryId)->where('office_id', $officeId)->whereNull('barangay_id')->doesntExist();
            if ($free) {
                RoutingDestination::create([
                    'category_id' => $categoryId,
                    'office_id' => $officeId,
                    'barangay_id' => null,
                    'personnel_id' => $assignee->personnel_id,
                    'status' => 'active',
                ]);
                $concern->update(['category_id' => $categoryId]);

                if ($routing->municipalDestination($categoryId)->officeId() !== $officeId) {
                    throw new LogicException("Office {$officeId} could not become the municipal route of category {$categoryId} (check that the office and category are active).");
                }

                return;
            }
        }

        throw new LogicException("Every active category is already routed to another office, so office {$officeId} cannot receive a routed concern. Use personnel from an office that already routes a category.");
    }

    private static function activeBarangayId(): int
    {
        return Barangay::where('status', 'active')->inRandomOrder()->value('barangay_id')
            ?? throw new LogicException('ConcernFactory needs an active barangay. Seed DatabaseSeeder (or BarangaySeeder) first.');
    }

    private static function activeCategoryId(): int
    {
        return ConcernCategory::where('status', 'active')->inRandomOrder()->value('category_id')
            ?? throw new LogicException('ConcernFactory::forReview() needs an active category. Seed DatabaseSeeder (or ConcernCategorySeeder) first.');
    }
}
