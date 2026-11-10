<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Table('concern_status_history', key: 'history_id')]
#[Fillable(['concern_id', 'updated_by', 'previous_status', 'new_status', 'remarks', 'is_resolution', 'is_public'])]
class ConcernStatusHistory extends Model
{
    public const CREATED_AT = null;

    protected function casts(): array
    {
        return [
            'is_resolution' => 'boolean',
            'is_public' => 'boolean',
            'updated_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Concern, $this> */
    public function concern(): BelongsTo
    {
        return $this->belongsTo(Concern::class, 'concern_id');
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
