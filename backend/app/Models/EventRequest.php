<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A barangay event or activity request. Reviewed by personnel only; never processed by AI. */
#[Table('event_requests', key: 'event_request_id')]
#[Fillable([
    'reference_no', 'user_id', 'barangay_id', 'organizer_name', 'contact_number', 'contact_email',
    'event_title', 'event_type', 'purpose', 'proposed_date', 'proposed_start_time', 'proposed_end_time',
    'proposed_venue', 'expected_attendees', 'status',
])]
#[Hidden(['contact_number', 'contact_email'])]
class EventRequest extends Model
{
    public const CREATED_AT = 'submitted_at';

    public const STATUSES = ['submitted', 'for_review', 'for_revision', 'approved', 'rejected'];

    protected function casts(): array
    {
        return [
            'proposed_date' => 'date',
            'expected_attendees' => 'integer',
            'submitted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Barangay, $this> */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class, 'barangay_id');
    }

    /** @return HasMany<EventRequestAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(EventRequestAttachment::class, 'event_request_id');
    }

    /** @return HasMany<EventRequestHistory, $this> */
    public function history(): HasMany
    {
        return $this->hasMany(EventRequestHistory::class, 'event_request_id')->orderBy('updated_at')->orderBy('history_id');
    }
}
