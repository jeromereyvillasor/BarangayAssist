<?php

namespace App\Http\Resources;

use App\Models\AiClassification;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The original, advisory AI suggestion as staff see it (research Figure 3.9:
 * AI suggestions displayed separately from the final decision).
 *
 * - Never includes the numeric confidence (D5) or internal error codes (D10);
 *   "uncertain" is the only certainty signal.
 * - The general reason a suggestion is missing (not_configured,
 *   service_unavailable, invalid_response) and the provider name are shown to
 *   reviewers only; Assigned Personnel see that it is unavailable.
 * - Status flags let reviewers see when a suggested record is no longer active.
 *
 * @mixin AiClassification
 */
class AiRecommendationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isReviewer = $request->user()?->hasRole(Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL) ?? false;
        $personnel = $this->suggestedPersonnel;

        return [
            'ai_id' => $this->ai_id,
            'result_status' => $this->result_status,
            'has_suggestion' => $this->hasUsableSuggestion(),
            'uncertain' => $this->isUncertain(),
            'unavailable_reason' => $isReviewer ? $this->unavailableReason() : null,
            'category' => $this->suggested_category_id === null ? null : [
                'category_id' => $this->suggested_category_id,
                'category_name' => $this->suggestedCategory?->category_name,
                'status' => $this->suggestedCategory?->status,
            ],
            'office' => $this->suggested_office_id === null ? null : [
                'office_id' => $this->suggested_office_id,
                'office_name' => $this->suggestedOffice?->office_name,
                'status' => $this->suggestedOffice?->status,
            ],
            'personnel' => $personnel === null ? null : [
                'personnel_id' => $personnel->personnel_id,
                'full_name' => $personnel->user?->full_name,
                'position' => $personnel->position,
            ],
            'route_summary' => $this->suggested_route,
            'reason' => $this->explanation,
            'source' => $isReviewer ? $this->provider : null,
            'created_at' => $this->created_at?->toAtomString(),
            'reviewed_at' => $this->reviewed_at?->toAtomString(),
            'reviewed_by' => $this->reviewer?->full_name,
            'review_outcome' => $this->review_outcome,
        ];
    }
}
