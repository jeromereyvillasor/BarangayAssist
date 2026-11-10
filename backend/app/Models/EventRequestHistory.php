<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A review decision or status change. reviewed_by is NULL for requester-created entries. */
#[Table('event_request_history', key: 'history_id')]
#[Fillable(['event_request_id', 'reviewed_by', 'decision', 'previous_status', 'new_status', 'remarks', 'is_public'])]
class EventRequestHistory extends Model
{
    public const CREATED_AT = null;

    public const DECISIONS = [
        'submitted', 'under_review', 'approved', 'rejected',
        'request_information', 'request_revision', 'resubmitted', 'internal_note',
    ];

    /** Entries written by the requester (no reviewer). */
    public const REQUESTER_DECISIONS = ['submitted', 'resubmitted'];

    protected function casts(): array
    {
        return ['updated_at' => 'datetime', 'is_public' => 'boolean'];
    }

    /** @return BelongsTo<EventRequest, $this> */
    public function eventRequest(): BelongsTo
    {
        return $this->belongsTo(EventRequest::class, 'event_request_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
