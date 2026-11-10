<?php

namespace App\Models;

use Database\Factories\EventRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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
    /** @use HasFactory<EventRequestFactory> */
    use HasFactory;

    public const CREATED_AT = 'submitted_at';

    public const STATUSES = ['submitted', 'for_review', 'for_revision', 'approved', 'rejected'];

    /** Requests still being processed: duplicates are checked against these (E9). */
    public const OPEN_STATUSES = ['submitted', 'for_review', 'for_revision'];

    /** Recorded decisions that cannot be changed (E7). */
    public const FINAL_STATUSES = ['approved', 'rejected'];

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

    /** Entries the requester may see: decisions and remarks, never internal notes (E12). */
    public function publicHistory(): HasMany
    {
        return $this->history()->where('is_public', true);
    }

    /** The newest entry the requester can see: the last recorded decision or update. */
    public function latestPublicHistory(): HasOne
    {
        return $this->hasOne(EventRequestHistory::class, 'event_request_id')
            ->ofMany(['history_id' => 'max'], fn ($query) => $query->where('is_public', true));
    }

    /** The newest history entry, used to detect changes made by someone else since a page was opened. */
    public function latestHistory(): HasOne
    {
        return $this->hasOne(EventRequestHistory::class, 'event_request_id')->latestOfMany('history_id');
    }
}
