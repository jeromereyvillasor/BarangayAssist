<?php

namespace App\Http\Resources;

use App\Models\Concern;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the staff concern list (research Figure 3.8: AI recommendation and
 * confirmed result side by side). Contact details are left out of the list and
 * shown only on the detail view.
 *
 * @mixin Concern
 */
class StaffConcernListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $ai = $this->latestAiClassification;

        return [
            'concern_id' => $this->concern_id,
            'reference_no' => $this->reference_no,
            'status' => $this->status,
            'barangay' => $this->barangay?->barangay_name,
            'location' => $this->location,
            'description_excerpt' => mb_strimwidth($this->description, 0, 140, '…'),
            // Final human-confirmed decision.
            'category' => $this->category?->category_name,
            'office' => $this->office?->office_name,
            'confirmed' => $this->classified_at !== null,
            // The latest advisory AI suggestion: none (not analysed yet), suggested, or no_suggestion.
            'ai_status' => $ai === null ? 'none' : ($ai->hasUsableSuggestion() ? 'suggested' : 'no_suggestion'),
            'ai_category' => $ai?->hasUsableSuggestion() ? $ai->suggestedCategory?->category_name : null,
            'has_attachment' => (bool) ($this->attachments_count ?? 0),
            'submitted_at' => $this->submitted_at?->toAtomString(),
        ];
    }
}
