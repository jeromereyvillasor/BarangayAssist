<?php

namespace App\Http\Resources;

use App\Models\EventRequest;
use App\Models\EventRequestHistory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The requester's view of an event request (research FR 128, E12). It holds
 * no organizer contact details, reviewer identities, internal notes, internal
 * IDs, file paths, or download links. Decision remarks are shown, because
 * they tell the requester what was decided or what to change.
 *
 * Requires barangay, attachments, and publicHistory to be loaded.
 *
 * @mixin EventRequest
 */
class PublicEventRequestResource extends JsonResource
{
    private const REVISION_DECISIONS = ['request_information', 'request_revision'];

    public function toArray(Request $request): array
    {
        $history = $this->publicHistory;
        $other = config('barangayassist.event_requests.other_type');
        $isOther = str_starts_with((string) $this->event_type, $other.': ');
        $revisionRequest = $this->status === 'for_revision'
            ? $history->filter(fn (EventRequestHistory $h) => in_array($h->decision, self::REVISION_DECISIONS, true))->last()
            : null;

        return [
            'reference_no' => $this->reference_no,
            'status' => $this->status,
            'event_title' => $this->event_title,
            'event_type' => $this->event_type,
            // The type as chosen on the form, so an update form can be prefilled.
            'event_type_option' => $isOther ? $other : $this->event_type,
            'event_type_other' => $isOther ? substr((string) $this->event_type, strlen($other) + 2) : null,
            'barangay' => $this->barangay?->barangay_name,
            'purpose' => $this->purpose,
            'proposed_date' => $this->proposed_date?->toDateString(),
            'proposed_start_time' => substr((string) $this->proposed_start_time, 0, 5),
            'proposed_end_time' => $this->proposed_end_time === null ? null : substr((string) $this->proposed_end_time, 0, 5),
            'proposed_venue' => $this->proposed_venue,
            'expected_attendees' => $this->expected_attendees,
            'submitted_at' => $this->submitted_at?->toAtomString(),
            'last_updated_at' => ($history->max('updated_at') ?? $this->submitted_at)?->toAtomString(),
            'documents' => $this->attachments->map(fn ($attachment) => [
                'name' => $attachment->original_name,
                'uploaded_at' => $attachment->uploaded_at?->toAtomString(),
            ])->values(),
            'can_resubmit' => $this->status === 'for_revision',
            'revision_request' => $revisionRequest === null ? null : [
                'type' => $revisionRequest->decision,
                'remarks' => $revisionRequest->remarks,
                'requested_at' => $revisionRequest->updated_at?->toAtomString(),
            ],
            'timeline' => $history->map(fn (EventRequestHistory $entry) => [
                'decision' => $entry->decision,
                'status' => $entry->new_status,
                'remarks' => $entry->remarks,
                'updated_at' => $entry->updated_at?->toAtomString(),
            ])->values(),
        ];
    }
}
