<?php

namespace App\Http\Resources;

use App\Models\Concern;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The resident-facing view of a concern (research Fig. 3.7). It contains no
 * submitter name, contact details, attachments, internal IDs, staff names,
 * internal remarks, or AI data. Category and office appear only after
 * authorized personnel have confirmed them.
 *
 * @mixin Concern
 */
class PublicConcernTrackingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $history = $this->statusHistory;

        return [
            'reference_no' => $this->reference_no,
            'status' => $this->status,
            'barangay' => $this->barangay?->barangay_name,
            'location' => $this->location,
            'description' => $this->description,
            'category' => $this->category?->category_name,
            'assigned_office' => $this->office?->office_name,
            'submitted_at' => $this->submitted_at?->toAtomString(),
            'last_updated_at' => ($history->max('updated_at') ?? $this->submitted_at)?->toAtomString(),
            'timeline' => $history->map(fn ($entry) => [
                'status' => $entry->new_status,
                'remarks' => $entry->remarks,
                'is_resolution' => $entry->is_resolution,
                'updated_at' => $entry->updated_at?->toAtomString(),
            ])->values(),
        ];
    }
}
