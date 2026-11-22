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

    /**
     * Internal error codes stored in error_message, grouped into the general
     * reason that staff may see. The codes themselves are never sent to the
     * browser, and no provider output is stored.
     */
    public const ERROR_GROUPS = [
        'not_configured' => 'not_configured',
        'no_active_categories' => 'not_configured',
        'timeout' => 'service_unavailable',
        'connection_failed' => 'service_unavailable',
        'http_429' => 'service_unavailable',
        'http_5xx' => 'service_unavailable',
        'http_4xx' => 'service_unavailable',
        'unexpected_error' => 'service_unavailable',
        'refused' => 'service_unavailable',
        'invalid_json' => 'invalid_response',
        'schema_invalid' => 'invalid_response',
        'category_not_allowed' => 'invalid_response',
    ];

    /** A completed analysis that named a category, which reviewers can confirm or change. */
    public function hasUsableSuggestion(): bool
    {
        return $this->result_status === 'completed' && $this->suggested_category_id !== null;
    }

    /** Completed without a category, or below the configured confidence threshold (D5). */
    public function isUncertain(): bool
    {
        if ($this->result_status !== 'completed') {
            return false;
        }

        return $this->suggested_category_id === null
            || ($this->confidence !== null && (float) $this->confidence < (float) config('barangayassist.ai.low_certainty_threshold'));
    }

    /** General reason a suggestion is missing: not_configured, service_unavailable, or invalid_response. */
    public function unavailableReason(): ?string
    {
        if ($this->result_status === 'completed') {
            return null;
        }

        return self::ERROR_GROUPS[$this->error_message] ?? ($this->result_status === 'invalid' ? 'invalid_response' : 'service_unavailable');
    }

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
