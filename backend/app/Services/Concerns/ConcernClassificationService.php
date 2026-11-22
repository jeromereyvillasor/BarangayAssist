<?php

namespace App\Services\Concerns;

use App\Models\AiClassification;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\ConcernStatusHistory;
use App\Services\Ai\ClassificationInput;
use App\Services\Ai\ClassificationResult;
use App\Services\Ai\Contracts\ConcernClassifier;
use App\Services\Ai\DescriptionSanitizer;
use App\Services\Ai\TransientClassifierException;
use App\Services\RoutingConfigurationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * AI-assisted classification of one concern (research Process 2.0: "analyzes
 * the concern description and stores the AI suggestion").
 *
 * - The classifier receives only the sanitized description and the active
 *   categories (D8), and may only suggest one of those categories.
 * - The office and personnel are never chosen by the AI: they come from
 *   RoutingConfigurationService for the suggested category and the concern's
 *   barangay. When no rule applies, no destination is suggested.
 * - Each final outcome (completed, failed, or invalid) is stored once in
 *   ai_classifications and never edited afterwards, and a "submitted" concern
 *   moves to "for_review" with a neutral public history entry (D4).
 * - Nothing here classifies, assigns, or closes a concern; authorized
 *   personnel do that in ConcernReviewService.
 */
class ConcernClassificationService
{
    public const ANALYSABLE_STATUSES = ['submitted', 'for_review'];

    public function __construct(
        private readonly ConcernClassifier $classifier,
        private readonly DescriptionSanitizer $sanitizer,
        private readonly RoutingConfigurationService $routing,
    ) {}

    /** Why a new analysis may not run for the concern, or null when it may. */
    public function analysisBlocker(Concern $concern): ?string
    {
        $limit = (int) config('barangayassist.ai.max_analyses_per_concern');

        return match (true) {
            ! in_array($concern->status, self::ANALYSABLE_STATUSES, true) => 'This concern is no longer awaiting review.',
            $concern->classified_at !== null => 'This concern has already been classified by authorized personnel.',
            $concern->currentAssignment()->exists() => 'This concern has already been assigned.',
            $concern->aiClassifications()->count() >= $limit => "This concern has reached the limit of {$limit} AI analyses.",
            default => null,
        };
    }

    public function classifierAvailable(): bool
    {
        return $this->classifier->isAvailable();
    }

    /**
     * Runs one analysis. On a temporary service error the exception is
     * re-thrown so the queued job can retry, unless this is the final attempt,
     * in which case the failure is recorded.
     *
     * @throws TransientClassifierException
     */
    public function analyse(int $concernId, bool $finalAttempt = true): ?AiClassification
    {
        $concern = Concern::find($concernId);
        if ($concern === null || $this->analysisBlocker($concern) !== null) {
            return null;
        }

        $categories = ConcernCategory::where('status', 'active')->orderBy('category_name')->get(['category_id', 'category_name', 'description']);
        if ($categories->isEmpty()) {
            return $this->record($concernId, ClassificationResult::failed('no_active_categories'));
        }

        $input = new ClassificationInput(
            $this->sanitizer->sanitize($concern->description),
            $categories->map(fn (ConcernCategory $c) => [
                'category_id' => (int) $c->category_id,
                'category_name' => $c->category_name,
                'description' => $c->description,
            ])->values()->all(),
        );

        try {
            $result = $this->classifier->classify($input);
        } catch (TransientClassifierException $e) {
            if (! $finalAttempt) {
                throw $e;
            }
            $result = ClassificationResult::failed($e->errorCode);
        }

        return $this->record($concernId, $result);
    }

    /** Records a final failure that happened outside the classifier (for example, an unexpected job error). */
    public function recordFailure(int $concernId, string $errorCode): ?AiClassification
    {
        return $this->record($concernId, ClassificationResult::failed($errorCode));
    }

    private function record(int $concernId, ClassificationResult $result): ?AiClassification
    {
        $ai = DB::transaction(function () use ($concernId, $result) {
            $concern = Concern::whereKey($concernId)->lockForUpdate()->first();

            // A reviewer may have classified or assigned the concern while the analysis ran.
            if ($concern === null || $this->analysisBlocker($concern) !== null) {
                return null;
            }

            // The category may have been deactivated while the analysis ran.
            if ($result->categoryId !== null && ! ConcernCategory::whereKey($result->categoryId)->where('status', 'active')->exists()) {
                $result = ClassificationResult::invalid('category_not_allowed');
            }

            $ai = AiClassification::create([
                'concern_id' => $concern->concern_id,
                'result_status' => $result->status,
                'provider' => $this->classifier->provider(),
                'model' => $this->classifier->model(),
                'suggested_category_id' => $result->categoryId,
                'confidence' => $result->confidence,
                'explanation' => $result->reason,
                'error_message' => $result->errorCode,
                ...$this->suggestedDestination($result),
            ]);

            if ($concern->status === 'submitted') {
                $concern->update(['status' => 'for_review']);
                ConcernStatusHistory::create([
                    'concern_id' => $concern->concern_id,
                    'updated_by' => null,
                    'previous_status' => 'submitted',
                    'new_status' => 'for_review',
                    'remarks' => PublicHistoryWording::UNDER_REVIEW,
                    'is_public' => true,
                ]);
            }

            return $ai;
        });

        // Identifiers and codes only: never the description, the prompt, or provider output.
        Log::info($ai === null ? 'Concern AI analysis discarded: the concern no longer needs it.' : 'Concern AI analysis recorded.', [
            'concern_id' => $concernId,
            'ai_id' => $ai?->ai_id,
            'result_status' => $result->status,
            'error_code' => $result->errorCode,
            'provider' => $this->classifier->provider(),
        ]);

        return $ai;
    }

    /**
     * For staff information only (requirement CL-7): where the SUGGESTED category
     * would be routed by the municipal resolver, plus the rule's default personnel
     * when they may receive an assignment. Stored on the AI row, never on the
     * concern: the authoritative route is set only after a person confirms the
     * category (ConcernReviewService). Missing or ambiguous routing gives no
     * suggested destination.
     *
     * @return array{suggested_office_id: ?int, suggested_personnel_id: ?int, suggested_route: ?string}
     */
    private function suggestedDestination(ClassificationResult $result): array
    {
        $none = ['suggested_office_id' => null, 'suggested_personnel_id' => null, 'suggested_route' => null];
        if ($result->status !== ClassificationResult::COMPLETED || $result->categoryId === null) {
            return $none;
        }

        $rule = $this->routing->municipalDestination($result->categoryId)->rule;
        if ($rule === null) {
            return $none;
        }

        $personnel = RoutingConfigurationService::usableDefaultPersonnel($rule);
        $scope = 'Municipality-wide';

        return [
            'suggested_office_id' => $rule->office_id,
            'suggested_personnel_id' => $personnel['personnel_id'] ?? null,
            // A readable copy of the destination at analysis time, kept for traceability.
            'suggested_route' => mb_strimwidth(implode(' · ', array_filter([$rule->office?->office_name, $personnel['full_name'] ?? null, $scope])), 0, 255, '…'),
        ];
    }
}
