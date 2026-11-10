<?php

namespace App\Models;

use Database\Factories\ConcernFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A citizen concern. category_id and office_id hold the FINAL human-confirmed
 * decision; the original AI suggestion is kept in ai_classifications.
 */
#[Table('concerns', key: 'concern_id')]
#[Fillable([
    'reference_no', 'user_id', 'barangay_id', 'category_id', 'office_id',
    'submitter_name', 'contact_number', 'contact_email', 'location', 'description',
    'status', 'classified_by', 'classified_at', 'classification_remarks',
])]
#[Hidden(['contact_number', 'contact_email'])]
class Concern extends Model
{
    /** @use HasFactory<ConcernFactory> */
    use HasFactory;

    public const CREATED_AT = 'submitted_at';

    public const STATUSES = ['submitted', 'for_review', 'assigned', 'in_progress', 'resolved'];

    protected function casts(): array
    {
        return [
            'classified_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    /**
     * Concerns the user may see in the staff workspace: administrators and
     * authorized personnel see all; assigned personnel see only concerns
     * currently assigned to them; any other role sees none.
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if ($user->hasRole(Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL)) {
            return;
        }

        if ($user->hasRole(Role::ASSIGNED_PERSONNEL)) {
            $query->whereHas('currentAssignment.personnel', fn (Builder $q) => $q->where('user_id', $user->user_id));

            return;
        }

        $query->whereRaw('1 = 0');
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

    /** @return BelongsTo<ConcernCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ConcernCategory::class, 'category_id');
    }

    /** @return BelongsTo<Office, $this> */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class, 'office_id');
    }

    /** @return BelongsTo<User, $this> */
    public function classifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'classified_by');
    }

    /** @return HasMany<Attachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class, 'concern_id');
    }

    /** @return HasMany<AiClassification, $this> */
    public function aiClassifications(): HasMany
    {
        return $this->hasMany(AiClassification::class, 'concern_id');
    }

    /** @return HasOne<AiClassification, $this> */
    public function latestAiClassification(): HasOne
    {
        return $this->hasOne(AiClassification::class, 'concern_id')->latestOfMany('ai_id');
    }

    /** @return HasMany<Assignment, $this> */
    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class, 'concern_id');
    }

    /** @return HasOne<Assignment, $this> */
    public function currentAssignment(): HasOne
    {
        return $this->hasOne(Assignment::class, 'concern_id')->where('is_current', true);
    }

    /** @return HasMany<ConcernStatusHistory, $this> */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(ConcernStatusHistory::class, 'concern_id')->orderBy('updated_at')->orderBy('history_id');
    }
}
