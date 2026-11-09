<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Table('event_request_attachments', key: 'attachment_id')]
#[Fillable(['event_request_id', 'file_path', 'original_name', 'mime_type', 'file_size'])]
#[Hidden(['file_path'])]
class EventRequestAttachment extends Model
{
    public const CREATED_AT = 'uploaded_at';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime'];
    }

    public function isPdf(): bool
    {
        return $this->mime_type === 'application/pdf';
    }

    /** @return BelongsTo<EventRequest, $this> */
    public function eventRequest(): BelongsTo
    {
        return $this->belongsTo(EventRequest::class, 'event_request_id');
    }
}
