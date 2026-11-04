<?php

namespace App\Http\Resources;

use App\Models\Concern;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Full concern record for staff who pass ConcernPolicy::view, including the
 * resident's contact details (needed for follow-up) and every history entry.
 *
 * @mixin Concern
 */
class StaffConcernDetailResource extends JsonResource
{
    public function toArray(Request $request): array
    {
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
            // Final human-confirmed decision; empty until review (Phase 5).
            'category' => $this->category?->category_name,
            'office' => $this->office?->office_name,
            'classified_at' => $this->classified_at?->toAtomString(),
            'submitted_at' => $this->submitted_at?->toAtomString(),
            'updated_at' => $this->updated_at?->toAtomString(),
            'attachments' => $this->attachments->map(fn ($attachment) => [
                'attachment_id' => $attachment->attachment_id,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'file_size' => $attachment->file_size,
                'uploaded_at' => $attachment->uploaded_at?->toAtomString(),
                'url' => "/api/staff/concerns/{$this->concern_id}/attachments/{$attachment->attachment_id}",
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
}
