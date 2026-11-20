<?php

namespace App\Services\Concerns;

use App\Models\AiClassification;
use App\Models\Assignment;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\ConcernStatusHistory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\User;
use App\Services\RoutingConfigurationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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
 * - An initial assignment needs a usable destination and personnel who may be
 *   assigned to that office (RoutingConfigurationService). Later statuses are
 *   set by ConcernStatusService (Phase 8); reassignment is out of scope for
 *   this release (D12).
 *
 * Everything runs in one transaction with the concern row locked; a changed
 * AI suggestion or an existing assignment is answered with 409.
 */
class ConcernReviewService
{
    public function __construct(private readonly RoutingConfigurationService $routing) {}

    /**
     * @param  array{ai_id: ?int, category_id: int, office_id?: ?int, personnel_id?: ?int, remarks?: ?string}  $data
     */
    public function review(Concern $concern, User $reviewer, array $data): Concern
    {
        return DB::transaction(function () use ($concern, $reviewer, $data) {
            $concern = Concern::whereKey($concern->concern_id)->lockForUpdate()->firstOrFail();

            if (! in_array($concern->status, ConcernClassificationService::ANALYSABLE_STATUSES, true) || $concern->currentAssignment()->exists()) {
                throw new ConflictHttpException('This concern has already been assigned. Its classification can no longer be changed here.');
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

            $officeId = isset($data['office_id']) ? (int) $data['office_id'] : null;
            $office = null;
            $personnel = null;
            if ($officeId !== null) {
                if (! $this->routing->isUsableDestination($categoryId, $concern->barangay_id, $officeId)) {
                    throw ValidationException::withMessages(['office_id' => 'This office is not a configured routing destination for this category and barangay.']);
                }

                $personnel = Personnel::with(['user.role', 'office'])->find((int) $data['personnel_id']);
                $problem = RoutingConfigurationService::assignmentProblem($personnel, $officeId);
                if ($problem !== null) {
                    throw ValidationException::withMessages(['personnel_id' => $problem]);
                }
                $office = Office::findOrFail($officeId);
            }

            $outcome = $this->compare($latestAi, $categoryId, $officeId, $personnel?->personnel_id);
            $remarks = $data['remarks'] ?? null;
            if ($outcome === 'modified' && $remarks === null) {
                throw ValidationException::withMessages(['remarks' => 'Explain why your decision differs from the AI suggestion.']);
            }

            $previousStatus = $concern->status;
            $concern->update([
                'category_id' => $categoryId,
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
            $this->history($concern, $reviewer, 'for_review', 'for_review', $this->decisionSummary($category, $office, $personnel, $outcome, $remarks), public: false);

            if ($personnel !== null) {
                Assignment::create([
                    'concern_id' => $concern->concern_id,
                    'assigned_personnel_id' => $personnel->personnel_id,
                    'confirmed_by' => $reviewer->user_id,
                    'remarks' => $remarks,
                    'is_current' => true,
                ]);
                $concern->update(['office_id' => $office->office_id, 'status' => 'assigned']);
                $this->history($concern, $reviewer, 'for_review', 'assigned', PublicHistoryWording::ASSIGNED, public: true);
            }

            return $concern;
        });
    }

    /** "confirmed", "modified", or null when there is no usable AI suggestion. */
    private function compare(?AiClassification $ai, int $categoryId, ?int $officeId, ?int $personnelId): ?string
    {
        if ($ai === null || ! $ai->hasUsableSuggestion()) {
            return null;
        }

        $differs = $categoryId !== (int) $ai->suggested_category_id
            || ($officeId !== null && $officeId !== ($ai->suggested_office_id === null ? null : (int) $ai->suggested_office_id))
            || ($personnelId !== null && $ai->suggested_personnel_id !== null && $personnelId !== (int) $ai->suggested_personnel_id);

        return $differs ? 'modified' : 'confirmed';
    }

    /** Internal record of the decision, for staff only. */
    private function decisionSummary(ConcernCategory $category, ?Office $office, ?Personnel $personnel, ?string $outcome, ?string $remarks): string
    {
        $lines = ["Classification confirmed: {$category->category_name}."];
        if ($personnel !== null) {
            $lines[] = "Initial assignment: {$office->office_name} — {$personnel->user->full_name} ({$personnel->position}).";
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
