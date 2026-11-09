<?php

namespace App\Services\EventRequests;

use App\Models\EventRequest;
use App\Models\EventRequestHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Staff-only internal notes (E1). A note never changes the status and is never
 * shown to the requester (is_public = false). Allowed in any status, including
 * Approved and Rejected.
 */
class EventRequestNoteService
{
    public function add(EventRequest $eventRequest, User $reviewer, string $note): EventRequest
    {
        return DB::transaction(function () use ($eventRequest, $reviewer, $note) {
            $locked = EventRequest::whereKey($eventRequest->event_request_id)->lockForUpdate()->firstOrFail();

            EventRequestHistory::create([
                'event_request_id' => $locked->event_request_id,
                'reviewed_by' => $reviewer->user_id,
                'decision' => 'internal_note',
                'previous_status' => $locked->status,
                'new_status' => $locked->status,
                'remarks' => $note,
                'is_public' => false,
            ]);

            return $locked;
        });
    }
}
