<?php

namespace App\Services\Concerns;

use App\Models\AiClassification;
use App\Models\Assignment;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\ConcernStatusHistory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\RoutingDestination;
use App\Models\User;
use App\Services\RoutingConfigurationService;
use App\Services\RoutingDecision;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Human review of a concern (research Figure 3.9 and FR "confirm or modify the
 * suggested classification and routing before the concern is assigned").
 *
 * - The reviewer's decision is stored on the concern (category_id, office_id,
 *   classified_by, classified_at, classification_remarks). The AI row keeps its
 *   suggestion; only reviewed_by, reviewed_at, and review_outcome are set.
 * - review_outcome: "confirmed" when the decision matches the usable AI
 *   suggestion, "modified" when it differs (remarks required, D9), empty when
 *   there was no usable suggestion. The office counts as different whenever
 *   one is chosen that the AI did not suggest; personnel count only when the
 *   AI suggested someone.
 * - The classification can be revised until the initial assignment exists.
 *   Every saved decision adds an internal history entry, so earlier decisions
 *   stay traceable.
 * - Automatic routing (Phase 8): every confirmation routes the concern by the
 *   confirmed category (RoutingConfigurationService::municipalDestination()) and
 *   stores the office in concerns.office_id, or clears it and records an internal
 *   ROUTING_MISSING / ROUTING_AMBIGUOUS entry. Routing never creates an
 *   assignment, and the concern stays For Review until one is made.
 * - An initial assignment needs a routed concern; the office must be the routed
 *   office (no other office can be chosen) and the personnel must be assignable
 *   there. Later statuses are set by ConcernStatusService; reassignment is out of
 *   scope for this release (D12).
 *
 * Everything runs in one transaction with the concern row locked; a changed
 * AI suggestion or an existing assignment is answered with 409. An assignment
 * also locks the office, personnel, and account rows it depends on and checks
 * them again under the lock (assignment integrity, REQUIREMENTS_SPECIFICATION.md
 * D9). The database refuses a second current assignment as well (migration M2);
 * that refusal is answered with the same 409.
 */
class ConcernReviewService
{
    public const ALREADY_ASSIGNED = 'This concern has already been assigned. Its classification can no longer be changed here.';

    public const REVIEWER_NOT_ALLOWED = 'Your account can no longer assign concerns.';

    public const MUNICIPAL_OFFICES_ONLY = 'Only municipal offices can receive routed concerns. Barangay offices are not routing destinations.';

    public const CATEGORY_SAVED_NOT_ASSIGNED = 'The category was saved and the routing problem recorded, but no one was assigned. Routing must be resolved before assignment.';

    public const ROUTING_CHANGED = 'The routing configuration for this category changed. Reload the concern and try again.';

    public function __construct(private readonly RoutingConfigurationService $routing) {}

    /**
     * @param  array{ai_id: ?int, category_id: int, office_id?: ?int, personnel_id?: ?int, remarks?: ?string}  $data
     */
    public function review(Concern $concern, User $reviewer, array $data): Concern
    {
        try {
            [$concern, $assignmentRefused] = $this->reviewLocked($concern, $reviewer, $data);
        } catch (UniqueConstraintViolationException) {
            // The database guard (uq_assignments_current_concern, migration M2) refused a
            // second current assignment. Not expected while the concern row is locked; it is
            // answered like the check below, so the client sees the standard 409.
            throw new ConflictHttpException(self::ALREADY_ASSIGNED);
        }

        // Confirm and assign with missing or ambiguous routing: the category and the
        // routing problem were committed above; only the assignment is refused (422).
        if ($assignmentRefused !== null) {
            throw ValidationException::withMessages(['office_id' => $assignmentRefused]);
        }

        return $concern;
    }

    /**
     * Returns the concern and, when an assignment was requested but routing is missing
     * or ambiguous, the message explaining why it was not made (null otherwise).
     *
     * @param  array{ai_id: ?int, category_id: int, office_id?: ?int, personnel_id?: ?int, remarks?: ?string}  $data
     * @return array{0: Concern, 1: ?string}
     */
    private function reviewLocked(Concern $concern, User $reviewer, array $data): array
    {
        return DB::transaction(function () use ($concern, $reviewer, $data) {
            $concern = Concern::whereKey($concern->concern_id)->lockForUpdate()->firstOrFail();

            if (! in_array($concern->status, ConcernClassificationService::ANALYSABLE_STATUSES, true) || $concern->currentAssignment()->exists()) {
                throw new ConflictHttpException(self::ALREADY_ASSIGNED);
            }

            $latestAi = AiClassification::where('concern_id', $concern->concern_id)->orderByDesc('ai_id')->lockForUpdate()->first();
            $seenAiId = isset($data['ai_id']) ? (int) $data['ai_id'] : null;
            if ($latestAi?->ai_id !== $seenAiId) {
                throw new ConflictHttpException('The AI suggestion for this concern has changed. Reload the concern to see the latest suggestion.');
            }

            $categoryId = (int) $data['category_id'];
            $category = ConcernCategory::whereKey($categoryId)->where('status', 'active')->first();
            if ($category === null) {
                throw ValidationException::withMessages(['category_id' => 'Select an active category.']);
            }

            // Automatic routing (Phase 8, Q1): the human-confirmed category decides the office.
            $decision = $this->routing->municipalDestination($categoryId);

            $officeId = isset($data['office_id']) ? (int) $data['office_id'] : null;
            $office = null;
            $personnel = null;
            $assignmentRefused = null;
            if ($officeId !== null && ! $decision->routed()) {
                // Routing must be resolved before assignment. The confirmation itself is still
                // saved (with the routing problem); the assignment is refused after commit.
                $assignmentRefused = $decision->problemMessage($category->category_name).' '.self::CATEGORY_SAVED_NOT_ASSIGNED;
                $officeId = null;
            }
            if ($officeId !== null) {
                // Manual assignment (Q2): only to the routed office, never to another one.
                if ($officeId !== $decision->officeId()) {
                    throw ValidationException::withMessages(['office_id' => "{$category->category_name} concerns are routed to {$decision->rule->office->office_name}. Assign personnel from that office."]);
                }

                $this->lockRoutingRule($decision->rule, $categoryId);
                [$office, $personnel] = $this->lockAssignmentParties($concern, $officeId, (int) $data['personnel_id'], $reviewer);
            }

            $outcome = $this->compare($latestAi, $categoryId, $personnel?->personnel_id);
            $remarks = $data['remarks'] ?? null;
            if ($outcome === 'modified' && $remarks === null) {
                throw ValidationException::withMessages(['remarks' => 'Explain why your decision differs from the AI suggestion.']);
            }

            $previousStatus = $concern->status;
            $previousOfficeId = $concern->office_id;
            $concern->update([
                'category_id' => $categoryId,
                // The routed office, or none: a stale office from an earlier category is never kept.
                'office_id' => $decision->officeId(),
                'classified_by' => $reviewer->user_id,
                'classified_at' => now(),
                'classification_remarks' => $remarks,
                'status' => 'for_review',
            ]);

            $latestAi?->forceFill([
                'reviewed_by' => $reviewer->user_id,
                'reviewed_at' => now(),
                'review_outcome' => $outcome,
            ])->save();

            if ($previousStatus === 'submitted') {
                $this->history($concern, $reviewer, 'submitted', 'for_review', PublicHistoryWording::UNDER_REVIEW, public: true);
            }
            $this->history($concern, $reviewer, 'for_review', 'for_review', $this->decisionSummary($category, $decision, $personnel, $outcome, $remarks, $assignmentRefused !== null), public: false);
            if (! $decision->routed()) {
                $this->recordRoutingProblem($concern, $reviewer, $decision, $category, $previousOfficeId);
            }

            if ($personnel !== null) {
                Assignment::create([
                    'concern_id' => $concern->concern_id,
                    'assigned_personnel_id' => $personnel->personnel_id,
                    'confirmed_by' => $reviewer->user_id,
                    'remarks' => $remarks,
                    'is_current' => true,
                ]);
                $concern->update(['status' => 'assigned']);
                $this->history($concern, $reviewer, 'for_review', 'assigned', PublicHistoryWording::ASSIGNED, public: true);
            }

            return [$concern, $assignmentRefused];
        });
    }

    /**
     * Locks the records an assignment depends on and checks them as they are now
     * (REQUIREMENTS_SPECIFICATION.md D9 and SEC-2). The concern row is already locked;
     * then the office, the personnel record, and the reviewer's and assignee's accounts,
     * the accounts in ascending user_id order (ConcernStatusService also locks the concern
     * row before an account row). Locking reads see the latest committed values, so an
     * account, membership, or office deactivated a moment ago is refused, and one being
     * deactivated at this moment waits until the assignment is committed.
     *
     * @return array{0: Office, 1: Personnel}
     */
    private function lockAssignmentParties(Concern $concern, int $officeId, int $personnelId, User $reviewer): array
    {
        $office = Office::whereKey($officeId)->lockForUpdate()->first();
        $personnel = Personnel::whereKey($personnelId)->lockForUpdate()->first();

        $users = User::with('role')
            ->whereIn('user_id', array_values(array_unique(array_filter([$reviewer->user_id, $personnel?->user_id]))))
            ->orderBy('user_id')
            ->lockForUpdate()
            ->get()
            ->keyBy('user_id');

        // The reviewer may have been deactivated, or lost the reviewer role, since the request was authorized.
        $currentReviewer = $users->get($reviewer->user_id);
        if ($currentReviewer === null || ! $currentReviewer->isActive() || Gate::forUser($currentReviewer)->denies('review', $concern)) {
            throw new AccessDeniedHttpException(self::REVIEWER_NOT_ALLOWED);
        }

        if ($personnel !== null) {
            $personnel->setRelation('user', $users->get($personnel->user_id));
            $personnel->setRelation('office', (int) $personnel->office_id === $officeId ? $office : Office::whereKey($personnel->office_id)->first());
        }

        // Only municipal offices receive routed concerns (D2); an office turned into a
        // barangay office since routing is refused.
        if ($office !== null && $office->barangay_id !== null) {
            throw ValidationException::withMessages(['office_id' => self::MUNICIPAL_OFFICES_ONLY]);
        }

        $problem = RoutingConfigurationService::assignmentProblem($personnel, $officeId);
        if ($problem !== null) {
            throw ValidationException::withMessages(['personnel_id' => $problem]);
        }

        return [$office, $personnel];
    }

    /**
     * Locks the routing rule an assignment relies on and checks that it still
     * routes this category to the same municipal office. An administrator who
     * deactivated or changed it a moment ago is respected; one changing it right
     * now waits until the assignment is committed. (A second rule activated for
     * the category meanwhile is not detected here; the administrator form refuses
     * it under a category lock, see RoutingDestinationController.)
     */
    private function lockRoutingRule(RoutingDestination $rule, int $categoryId): void
    {
        $locked = RoutingDestination::whereKey($rule->routing_id)->lockForUpdate()->first();

        if ($locked === null || $locked->status !== 'active' || $locked->barangay_id !== null
            || (int) $locked->category_id !== $categoryId || (int) $locked->office_id !== (int) $rule->office_id) {
            throw new ConflictHttpException(self::ROUTING_CHANGED);
        }
    }

    /**
     * Internal history entry for missing or ambiguous routing (Q7), beginning
     * with the reason code. Never public. Not repeated when nothing changed: the
     * concern was already unrouted and the latest routing entry says the same.
     */
    private function recordRoutingProblem(Concern $concern, User $reviewer, RoutingDecision $decision, ConcernCategory $category, ?int $previousOfficeId): void
    {
        $remarks = "{$decision->problem}: ".$decision->problemMessage($category->category_name);

        $latest = ConcernStatusHistory::where('concern_id', $concern->concern_id)
            ->where('is_public', false)
            ->where('remarks', 'like', 'ROUTING_%')
            ->orderByDesc('history_id')
            ->value('remarks');
        if ($previousOfficeId === null && $latest === $remarks) {
            return;
        }

        $this->history($concern, $reviewer, 'for_review', 'for_review', $remarks, public: false);

        // Identifiers and codes only: never the description or the resident's details.
        Log::warning('Concern routing problem recorded.', [
            'concern_id' => $concern->concern_id,
            'category_id' => $category->category_id,
            'reason' => $decision->problem,
            'candidate_routing_ids' => $decision->candidates->pluck('routing_id')->all(),
        ]);
    }

    /**
     * "confirmed", "modified", or null when there is no usable AI suggestion.
     * Since automatic routing, the reviewer no longer chooses the office, so only
     * the category and (when the suggestion named someone) the personnel count.
     */
    private function compare(?AiClassification $ai, int $categoryId, ?int $personnelId): ?string
    {
        if ($ai === null || ! $ai->hasUsableSuggestion()) {
            return null;
        }

        $differs = $categoryId !== (int) $ai->suggested_category_id
            || ($personnelId !== null && $ai->suggested_personnel_id !== null && $personnelId !== (int) $ai->suggested_personnel_id);

        return $differs ? 'modified' : 'confirmed';
    }

    /** Internal record of the decision, for staff only. */
    private function decisionSummary(ConcernCategory $category, RoutingDecision $decision, ?Personnel $personnel, ?string $outcome, ?string $remarks, bool $assignmentRefused = false): string
    {
        $lines = ["Classification confirmed: {$category->category_name}."];
        $lines[] = $decision->routed()
            ? "Routed to: {$decision->rule->office->office_name} (municipality-wide rule #{$decision->rule->routing_id})."
            : "Not routed: {$decision->problem}.";
        if ($assignmentRefused) {
            $lines[] = 'An assignment was requested but not made, because routing must be resolved first.';
        }
        if ($personnel !== null) {
            $lines[] = "Initial assignment: {$personnel->office->office_name} — {$personnel->user->full_name} ({$personnel->position}).";
        }
        $lines[] = match ($outcome) {
            'confirmed' => 'Matches the AI suggestion.',
            'modified' => 'Changed from the AI suggestion.',
            default => 'No usable AI suggestion was available.',
        };
        if ($remarks !== null) {
            $lines[] = "Remarks: {$remarks}";
        }

        return implode(' ', $lines);
    }

    private function history(Concern $concern, User $reviewer, string $from, string $to, string $remarks, bool $public): void
    {
        ConcernStatusHistory::create([
            'concern_id' => $concern->concern_id,
            'updated_by' => $reviewer->user_id,
            'previous_status' => $from,
            'new_status' => $to,
            'remarks' => $remarks,
            'is_public' => $public,
        ]);
    }
}
