<?php

namespace App\Http\Resources;

use App\Models\EventRequest;
use App\Models\EventRequestHistory;
use App\Services\EventRequests\EventRequestDecisionService;
use App\Support\ApiVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Full event request for reviewers (EventRequestPolicy::view): organizer
 * contact details, documents, the complete history (internal notes included,
 * each marked public or internal), the actions allowed now, and other
 * requests on the same date (informational only, E14).
 *
 * @mixin EventRequest
 */
class StaffEventRequestDetailResource extends JsonResource
{
    /** Relations this resource reads; load them before building it. */
    public const RELATIONS = [
        'barangay:barangay_id,barangay_name',
        'attachments',
        'history.reviewer:user_id,full_name',
    ];

    public function toArray(Request $request): array
    {
        $history = $this->history;
        $user = $request->user();

        return [
            'event_request_id' => $this->event_request_id,
            'reference_no' => $this->reference_no,
            'status' => $this->status,
            'event_title' => $this->event_title,
            'event_type' => $this->event_type,
            'purpose' => $this->purpose,
            'barangay' => ['barangay_id' => $this->barangay_id, 'barangay_name' => $this->barangay?->barangay_name],
            'proposed_date' => $this->proposed_date?->toDateString(),
            'proposed_start_time' => substr((string) $this->proposed_start_time, 0, 5),
            'proposed_end_time' => $this->proposed_end_time === null ? null : substr((string) $this->proposed_end_time, 0, 5),
            'proposed_venue' => $this->proposed_venue,
            'expected_attendees' => $this->expected_attendees,
            'organizer' => [
                'name' => $this->organizer_name,
                'contact_number' => $this->contact_number,
                'contact_email' => $this->contact_email,
            ],
            'submitted_at' => $this->submitted_at?->toAtomString(),
            'updated_at' => $this->updated_at?->toAtomString(),
            'attachments' => $this->attachments->map(fn ($attachment) => [
                'attachment_id' => $attachment->attachment_id,
                'original_name' => $attachment->original_name,
                'mime_type' => $attachment->mime_type,
                'file_size' => $attachment->file_size,
                'uploaded_at' => $attachment->uploaded_at?->toAtomString(),
                'url' => ApiVersion::path("staff/event-requests/{$this->event_request_id}/attachments/{$attachment->attachment_id}"),
            ])->values(),
            'history' => $history->map(fn (EventRequestHistory $entry) => [
                'history_id' => $entry->history_id,
                'decision' => $entry->decision,
                'previous_status' => $entry->previous_status,
                'new_status' => $entry->new_status,
                'remarks' => $entry->remarks,
                'is_public' => $entry->is_public,
                'recorded_by' => $entry->reviewer?->full_name
                    ?? (in_array($entry->decision, EventRequestHistory::REQUESTER_DECISIONS, true) ? 'Requester' : 'System'),
                'updated_at' => $entry->updated_at?->toAtomString(),
            ])->values(),
            'latest_history_id' => $history->max('history_id'),
            'allowed_actions' => $user?->can('decide', $this->resource) ? app(EventRequestDecisionService::class)->allowedActions($this->resource) : [],
            'can_add_note' => (bool) $user?->can('addNote', $this->resource),
            'same_date' => EventRequest::query()
                ->whereDate('proposed_date', $this->proposed_date)
                ->whereKeyNot($this->event_request_id)
                ->with('barangay:barangay_id,barangay_name')
                ->orderBy('proposed_start_time')
                ->orderBy('event_request_id')
                ->get(['event_request_id', 'reference_no', 'event_title', 'proposed_venue', 'proposed_start_time', 'status', 'barangay_id'])
                ->map(fn (EventRequest $other) => [
                    'event_request_id' => $other->event_request_id,
                    'reference_no' => $other->reference_no,
                    'event_title' => $other->event_title,
                    'proposed_venue' => $other->proposed_venue,
                    'proposed_start_time' => substr((string) $other->proposed_start_time, 0, 5),
                    'barangay' => $other->barangay?->barangay_name,
                    'status' => $other->status,
                ])->values(),
        ];
    }
}
