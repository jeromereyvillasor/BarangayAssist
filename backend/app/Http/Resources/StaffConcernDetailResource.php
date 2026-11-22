<?php

namespace App\Http\Resources;

use App\Models\Concern;
use App\Services\Concerns\ConcernClassificationService;
use App\Services\Concerns\ConcernStatusService;
use App\Services\RoutingDecision;
use App\Support\ApiVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Full concern record for staff who pass ConcernPolicy::view, including the
 * resident's contact details (needed for follow-up), every history entry
 * (internal ones too), the original AI suggestion, the human decision, and
 * the current assignment.
 *
 * @mixin Concern
 */
class StaffConcernDetailResource extends JsonResource
{
    /** Relations this resource reads; load them before building it. */
    public const RELATIONS = [
        'barangay:barangay_id,barangay_name',
        'category:category_id,category_name',
        'office:office_id,office_name',
        'classifiedBy:user_id,full_name',
        'attachments',
        'statusHistory.updatedBy:user_id,full_name',
        'latestAiClassification.suggestedCategory:category_id,category_name,status',
        'latestAiClassification.suggestedOffice:office_id,office_name,status',
        'latestAiClassification.suggestedPersonnel.user:user_id,full_name',
        'latestAiClassification.reviewer:user_id,full_name',
        'currentAssignment.personnel.user:user_id,full_name',
        'currentAssignment.personnel.office:office_id,office_name',
        'currentAssignment.confirmedBy:user_id,full_name',
    ];

    public function toArray(Request $request): array
    {
        $assignment = $this->currentAssignment;
        $user = $request->user();
        $classification = app(ConcernClassificationService::class);
        $awaitingReview = in_array($this->status, ConcernClassificationService::ANALYSABLE_STATUSES, true) && $assignment === null;
        $nextStatus = ConcernStatusService::nextStatus($this->status);
        $canUpdateStatus = $nextStatus !== null && (bool) $user?->can('updateStatus', $this->resource);

        return [
            'concern_id' => $this->concern_id,
            'reference_no' => $this->reference_no,
            'status' => $this->status,
            'barangay' => ['barangay_id' => $this->barangay_id, 'barangay_name' => $this->barangay?->barangay_name],
            'location' => $this->location,
            'description' => $this->description,
            'submitter' => [
                'name' => $this->submitter_name,
                'contact_number' => $this->contact_number,
                'contact_email' => $this->contact_email,
            ],
            // Final human-confirmed decision; empty until review (Phase 6).
            'category' => $this->category?->category_name,
            'category_id' => $this->category_id,
            'office' => $this->office?->office_name,
            'classified_at' => $this->classified_at?->toAtomString(),
            'classified_by' => $this->classifiedBy?->full_name,
            'classification_remarks' => $this->classification_remarks,
            // Automatic routing (Phase 8): the office set from the confirmed category, or
            // the latest internal ROUTING_* problem. Staff only; never on public tracking.
            'routing' => $this->routing(),
            // The original AI suggestion, kept separate from the decision above.
            'ai_recommendation' => $this->latestAiClassification === null ? null : new AiRecommendationResource($this->latestAiClassification),
            'assignment' => $assignment === null ? null : [
                'office' => $assignment->personnel?->office?->office_name,
                'personnel' => $assignment->personnel?->user?->full_name,
                'position' => $assignment->personnel?->position,
                'confirmed_by' => $assignment->confirmedBy?->full_name,
                'assigned_at' => $assignment->assigned_at?->toAtomString(),
            ],
            'permissions' => [
                'can_review' => $awaitingReview && (bool) $user?->can('review', $this->resource),
                'can_request_analysis' => (bool) $user?->can('requestAnalysis', $this->resource)
                    && $classification->classifierAvailable()
                    && $classification->analysisBlocker($this->resource) === null,
                // Phase 8: only the current assignee (ConcernPolicy::updateStatus), one step at a time.
                'can_start_work' => $canUpdateStatus && $nextStatus === 'in_progress',
                'can_resolve' => $canUpdateStatus && $nextStatus === 'resolved',
            ],
            'submitted_at' => $this->submitted_at?->toAtomString(),
            'updated_at' => $this->updated_at?->toAtomString(),
            'attachments' => $this->attachments->map(fn ($attachment) => [
                'attachment_id' => $attachment->attachment_id,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'file_size' => $attachment->file_size,
                'uploaded_at' => $attachment->uploaded_at?->toAtomString(),
                'url' => ApiVersion::path("staff/concerns/{$this->concern_id}/attachments/{$attachment->attachment_id}"),
            ])->values(),
            'history' => $this->statusHistory->map(fn ($entry) => [
                'history_id' => $entry->history_id,
                'previous_status' => $entry->previous_status,
                'new_status' => $entry->new_status,
                'remarks' => $entry->remarks,
                'is_public' => $entry->is_public,
                'is_resolution' => $entry->is_resolution,
                'updated_by' => $entry->updatedBy?->full_name,
                'updated_at' => $entry->updated_at?->toAtomString(),
            ])->values(),
        ];
    }

    /**
     * Null until a person confirms the category. Then either the routed office,
     * or the routing problem recorded by ConcernReviewService (code and message).
     *
     * @return array{status: string, office: ?string, problem: ?string, message: ?string}|null status: routed, missing, ambiguous, or not_routed
     */
    private function routing(): ?array
    {
        if ($this->classified_at === null) {
            return null;
        }
        if ($this->office_id !== null) {
            return ['status' => 'routed', 'office' => $this->office?->office_name, 'problem' => null, 'message' => null];
        }

        $entry = $this->statusHistory
            ->filter(fn ($h) => ! $h->is_public && preg_match('/^ROUTING_(MISSING|AMBIGUOUS): /', (string) $h->remarks) === 1)
            ->sortByDesc('history_id')
            ->first();
        if ($entry === null) {
            // Confirmed before automatic routing existed: confirming again routes it.
            return ['status' => 'not_routed', 'office' => null, 'problem' => null, 'message' => 'This category was confirmed before automatic routing. Confirm it again to route the concern.'];
        }
        [$code, $message] = explode(': ', $entry->remarks, 2);

        return [
            'status' => $code === RoutingDecision::AMBIGUOUS ? 'ambiguous' : 'missing',
            'office' => null,
            'problem' => $code,
            'message' => $message,
        ];
    }
}
