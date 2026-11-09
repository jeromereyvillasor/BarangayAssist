<?php

namespace App\Http\Resources;

use App\Models\EventRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the staff event request list (research Figure 3.8: title,
 * organizer, barangay, proposed date, status, review decision). Contact
 * details are left out of the list.
 *
 * @mixin EventRequest
 */
class StaffEventRequestListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $last = $this->latestPublicHistory;

        return [
            'event_request_id' => $this->event_request_id,
            'reference_no' => $this->reference_no,
            'event_title' => $this->event_title,
            'event_type' => $this->event_type,
            'organizer_name' => $this->organizer_name,
            'barangay' => $this->barangay?->barangay_name,
            'proposed_date' => $this->proposed_date?->toDateString(),
            'proposed_start_time' => substr((string) $this->proposed_start_time, 0, 5),
            'status' => $this->status,
            'last_decision' => $last === null ? null : ['decision' => $last->decision, 'updated_at' => $last->updated_at?->toAtomString()],
            'document_count' => (int) ($this->attachments_count ?? 0),
            'submitted_at' => $this->submitted_at?->toAtomString(),
        ];
    }
}
