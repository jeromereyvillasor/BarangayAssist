<?php

namespace App\Http\Resources;

use App\Models\Concern;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The resident-facing view of a concern (research Fig. 3.7). It contains no
 * submitter name, contact details, attachments, internal IDs, staff names,
 * internal remarks, or AI data. The category appears only after authorized
 * personnel have confirmed it, and the office only once the concern is assigned.
 *
 * @mixin Concern
 */
class PublicConcernTrackingResource extends JsonResource
{
    /** Statuses in which the resident may see the responsible office. */
    public const OFFICE_VISIBLE_STATUSES = ['assigned', 'in_progress', 'resolved'];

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
            // concerns.office_id is set when the category is confirmed (automatic routing),
            // but residents see the office only once the concern is assigned (Q1).
            'assigned_office' => in_array($this->status, self::OFFICE_VISIBLE_STATUSES, true) ? $this->office?->office_name : null,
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
