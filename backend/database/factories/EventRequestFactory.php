<?php

namespace Database\Factories;

use App\Http\Requests\EventRequests\EventRequestRules;
use App\Models\Barangay;
use App\Models\EventRequest;
use App\Models\EventRequestHistory;
use App\Models\User;
use App\Services\EventRequests\EventRequestDecisionService;
use App\Services\EventRequests\EventRequestSubmissionService;
use App\Services\ReferenceNumberService;
use Carbon\CarbonImmutable;
use Database\Factories\Concerns\CreatesWorkflowReviewers;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Test-only factory for barangay event requests. Records look like real
 * submissions: a genuine random reference number, a normalized mobile number,
 * an active barangay, a configured event type, a date the submission rules
 * accept (EventRequestRules), times stored as HH:MM:SS, and the initial public
 * "submitted" entry.
 *
 * The decision states use EventRequestDecisionService::TRANSITIONS, so they
 * record the same status and decision as a reviewer's action from Submitted.
 *
 * Needs the barangays from DatabaseSeeder.
 *
 * @extends Factory<EventRequest>
 */
class EventRequestFactory extends Factory
{
    use CreatesWorkflowReviewers;

    private const TITLES = [
        'Barangay Youth Basketball League',
        'Purok Clean-up Drive',
        'Community Health and Wellness Day',
        'Senior Citizens Monthly Assembly',
        'Barangay Fiesta Cultural Night',
    ];

    private const PURPOSES = [
        'A community activity for the residents of the purok to promote cooperation and a cleaner, safer neighborhood.',
        'A gathering for residents to discuss local programs and plan activities for the coming months.',
        'A free activity open to all residents, organized by volunteers with the support of the purok leaders.',
    ];

    private const VENUES = ['Barangay covered court', 'Barangay hall multipurpose room', 'Elementary school grounds', 'Purok chapel grounds'];

    private const ORGANIZATIONS = ['Youth Organization', 'Senior Citizens Association', 'Homeowners Association', 'Women\'s Association'];

    /** Preferred distance from the earliest allowed date, so dates are not all on the boundary. */
    private const PREFERRED_MARGIN_DAYS = 4;

    /** Preferred spread of dates after that margin (with the interim limits: 7 to 60 days ahead). */
    private const PREFERRED_SPAN_DAYS = 53;

    /** Default remarks for decisions whose remarks are required. */
    private const REMARKS = [
        'request_information' => 'Please provide the contact person on the day of the event.',
        'request_revision' => 'Please attach the endorsement letter from the Purok leader.',
        'reject' => 'The venue is not available for private activities on this date.',
    ];

    public function definition(): array
    {
        $types = array_values(array_diff(
            config('barangayassist.event_requests.types'),
            [config('barangayassist.event_requests.other_type')],
        ));

        return [
            'reference_no' => fn () => app(ReferenceNumberService::class)->eventRequest(),
            'user_id' => null,
            'barangay_id' => fn () => self::activeBarangayId(),
            'organizer_name' => 'Purok '.fake()->numberBetween(1, 7).' '.fake()->randomElement(self::ORGANIZATIONS),
            'contact_number' => fake()->numerify('09#########'),
            'contact_email' => fake()->optional()->safeEmail(),
            'event_title' => fake()->randomElement(self::TITLES),
            'event_type' => fake()->randomElement($types),
            'purpose' => fake()->randomElement(self::PURPOSES),
            'proposed_date' => fn () => self::proposedDate(),
            'proposed_start_time' => '08:00:00',
            'proposed_end_time' => fake()->randomElement(['12:00:00', '17:00:00']),
            'proposed_venue' => fake()->randomElement(self::VENUES),
            'expected_attendees' => fake()->numberBetween(20, 300),
            'status' => 'submitted',
        ];
    }

    /**
     * Creates the request and everything its states add (reviewer, history) in
     * one transaction, so a failure leaves nothing behind. Inside a test's own
     * transaction this is a savepoint. count(n)->create() is all-or-nothing;
     * createMany() creates each record in its own transaction.
     */
    public function create($attributes = [], ?Model $parent = null)
    {
        return DB::transaction(fn () => parent::create($attributes, $parent));
    }

    public function configure(): static
    {
        return $this->afterCreating(function (EventRequest $eventRequest) {
            EventRequestHistory::create([
                'event_request_id' => $eventRequest->event_request_id,
                'reviewed_by' => null,
                'decision' => 'submitted',
                'previous_status' => null,
                'new_status' => 'submitted',
                'remarks' => EventRequestSubmissionService::RECEIVED_REMARK,
                'is_public' => true,
            ]);
        });
    }

    /** The "Other" event type with the requester's description, stored as "Other: <description>". */
    public function otherType(string $description = 'Barangay talent show'): static
    {
        return $this->state(fn () => [
            'event_type' => EventRequestRules::storedType(config('barangayassist.event_requests.other_type'), $description),
        ]);
    }

    /** Review started (For Review). */
    public function underReview(?User $reviewer = null): static
    {
        return $this->decided('start_review', $reviewer);
    }

    /** Returned to the requester for a revision (For Revision). */
    public function forRevision(?User $reviewer = null, ?string $remarks = null): static
    {
        return $this->decided('request_revision', $reviewer, $remarks);
    }

    public function approved(?User $reviewer = null, ?string $remarks = null): static
    {
        return $this->decided('approve', $reviewer, $remarks);
    }

    public function rejected(?User $reviewer = null, ?string $remarks = null): static
    {
        return $this->decided('reject', $reviewer, $remarks);
    }

    /**
     * Applies a reviewer action from Submitted, as EventRequestDecisionService would.
     * Without $reviewer, a new Authorized Personnel account decides; a supplied
     * reviewer the real workflow would refuse is rejected.
     */
    private function decided(string $action, ?User $reviewer, ?string $remarks = null): static
    {
        if ($reviewer !== null) {
            self::assertReviewer($reviewer);
        }
        $transition = EventRequestDecisionService::TRANSITIONS[$action];

        return $this->state(fn () => ['status' => $transition['to']])
            ->afterCreating(function (EventRequest $eventRequest) use ($action, $transition, $reviewer, $remarks) {
                EventRequestHistory::create([
                    'event_request_id' => $eventRequest->event_request_id,
                    'reviewed_by' => ($reviewer ?? self::defaultReviewer())->user_id,
                    'decision' => $transition['decision'],
                    'previous_status' => 'submitted',
                    'new_status' => $transition['to'],
                    'remarks' => $remarks ?? self::REMARKS[$action] ?? null,
                    'is_public' => true,
                ]);
            });
    }

    /**
     * A date the submission rules accept. The window comes from
     * EventRequestRules::earliestDate() and latestDate(), the same limits the
     * public form validates. Inside it, a date a few days past the earliest and
     * within about two months is preferred, always clamped to the window.
     */
    private static function proposedDate(): string
    {
        $earliest = CarbonImmutable::parse(EventRequestRules::earliestDate());
        $latest = CarbonImmutable::parse(EventRequestRules::latestDate());

        if ($earliest->greaterThan($latest)) {
            throw new LogicException(sprintf(
                'No valid proposed_date exists: barangayassist.event_requests.min_lead_days (%d) is greater than max_advance_days (%d), so the real form would refuse every date.',
                config('barangayassist.event_requests.min_lead_days'),
                config('barangayassist.event_requests.max_advance_days'),
            ));
        }

        $from = $earliest->addDays(self::PREFERRED_MARGIN_DAYS)->min($latest);
        $to = $from->addDays(self::PREFERRED_SPAN_DAYS)->min($latest);

        return $from->addDays(fake()->numberBetween(0, (int) $from->diffInDays($to)))->toDateString();
    }

    private static function activeBarangayId(): int
    {
        return Barangay::where('status', 'active')->inRandomOrder()->value('barangay_id')
            ?? throw new LogicException('EventRequestFactory needs an active barangay. Seed DatabaseSeeder (or BarangaySeeder) first.');
    }
}
