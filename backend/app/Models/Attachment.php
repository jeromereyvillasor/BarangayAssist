<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Supporting image for a concern, stored on the private uploads disk. */
#[Table('attachments', key: 'attachment_id')]
#[Fillable(['concern_id', 'file_path', 'original_name', 'mime_type', 'file_size'])]
#[Hidden(['file_path'])]
class Attachment extends Model
{
    public const CREATED_AT = 'uploaded_at';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime'];
    }

    /** @return BelongsTo<Concern, $this> */
    public function concern(): BelongsTo
    {
        return $this->belongsTo(Concern::class, 'concern_id');
    }
}
