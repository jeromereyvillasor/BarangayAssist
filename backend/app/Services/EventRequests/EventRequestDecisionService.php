<?php

namespace App\Services\EventRequests;

use App\Models\EventRequest;
use App\Models\EventRequestHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Review decisions by authorized personnel (research FR 126–127; E7, E8, E10).
 *
 * Every decision is recorded with the reviewer and is visible to the requester
 * (E12; the reviewer's identity is not shown publicly). Approved and Rejected
 * are final. A decision runs in one transaction with the request row locked,
 * and is refused with 409 when the action is not allowed in the current status
 * or when the request changed since the reviewer opened it.
 */
class EventRequestDecisionService
{
    public const STALE_MESSAGE = 'This event suggestion changed since you opened it. Reload to see the latest.';

    /**
     * Allowed transitions. Requester resubmission (for_revision → for_review)
     * is handled by EventRequestResubmissionService.
     */
    public const TRANSITIONS = [
        'start_review' => ['from' => ['submitted'], 'to' => 'for_review', 'decision' => 'under_review'],
        'request_information' => ['from' => ['submitted', 'for_review'], 'to' => 'for_revision', 'decision' => 'request_information'],
        'request_revision' => ['from' => ['submitted', 'for_review'], 'to' => 'for_revision', 'decision' => 'request_revision'],
        'approve' => ['from' => ['submitted', 'for_review'], 'to' => 'approved', 'decision' => 'approved'],
        'reject' => ['from' => ['submitted', 'for_review', 'for_revision'], 'to' => 'rejected', 'decision' => 'rejected'],
    ];

    /** Actions whose remarks are required (the requester needs a reason or instructions). */
    public const REMARKS_REQUIRED = ['request_information', 'request_revision', 'reject'];

    private const STATUS_LABELS = [
        'submitted' => 'Submitted',
        'for_review' => 'For Review',
        'for_revision' => 'For Revision',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];

    /** @return list<string> actions allowed in the request's current status */
    public function allowedActions(EventRequest $eventRequest): array
    {
        return array_keys(array_filter(self::TRANSITIONS, fn (array $t) => in_array($eventRequest->status, $t['from'], true)));
    }

    public function decide(EventRequest $eventRequest, User $reviewer, string $action, ?string $remarks, int $expectedHistoryId): EventRequest
    {
        return DB::transaction(function () use ($eventRequest, $reviewer, $action, $remarks, $expectedHistoryId) {
            $locked = EventRequest::whereKey($eventRequest->event_request_id)->lockForUpdate()->firstOrFail();
            $transition = self::TRANSITIONS[$action];

            if (! in_array($locked->status, $transition['from'], true)) {
                throw new ConflictHttpException('This action is not available while the suggestion is '.self::STATUS_LABELS[$locked->status].'.');
            }

            $latestId = (int) EventRequestHistory::where('event_request_id', $locked->event_request_id)->max('history_id');
            if ($latestId !== $expectedHistoryId) {
                throw new ConflictHttpException(self::STALE_MESSAGE);
            }

            $previous = $locked->status;
            $locked->update(['status' => $transition['to']]);

            EventRequestHistory::create([
                'event_request_id' => $locked->event_request_id,
                'reviewed_by' => $reviewer->user_id,
                'decision' => $transition['decision'],
                'previous_status' => $previous,
                'new_status' => $transition['to'],
                'remarks' => $remarks,
                'is_public' => true,
            ]);

            return $locked;
        });
    }
}
