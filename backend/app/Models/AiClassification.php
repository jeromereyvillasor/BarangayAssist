<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The original, advisory AI output for a concern. Human review only fills
 * reviewed_by / reviewed_at / review_outcome; the suggestion is never edited.
 */
#[Table('ai_classifications', key: 'ai_id')]
#[Fillable([
    'concern_id', 'result_status', 'provider', 'model',
    'suggested_category_id', 'suggested_office_id', 'suggested_personnel_id', 'suggested_route',
    'confidence', 'explanation', 'error_message',
    'reviewed_by', 'reviewed_at', 'review_outcome',
])]
class AiClassification extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'confidence' => 'decimal:3',
            'reviewed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Concern, $this> */
    public function concern(): BelongsTo
    {
        return $this->belongsTo(Concern::class, 'concern_id');
    }

    /** @return BelongsTo<ConcernCategory, $this> */
    public function suggestedCategory(): BelongsTo
    {
        return $this->belongsTo(ConcernCategory::class, 'suggested_category_id');
    }

    /** @return BelongsTo<Office, $this> */
    public function suggestedOffice(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'suggested_office_id');
    }

    /** @return BelongsTo<Personnel, $this> */
    public function suggestedPersonnel(): BelongsTo
    {
        return $this->belongsTo(Personnel::class, 'suggested_personnel_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
