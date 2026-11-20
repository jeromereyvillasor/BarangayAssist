<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * A human-confirmed assignment. Re-assignment adds a row and clears is_current on
 * the old one, so earlier assignments stay as history.
 *
 * Integrity (REQUIREMENTS_SPECIFICATION.md D9):
 * - At most one current assignment per concern, enforced by the database
 *   (uq_assignments_current_concern, migration M2) as well as by the row lock in
 *   ConcernReviewService, the only code that creates assignments.
 * - A saved assignment is history: through this model, only is_current may change,
 *   and only from current to not current. Deleting an assignment is refused.
 */
#[Table('assignments', key: 'assignment_id')]
#[Fillable(['concern_id', 'assigned_personnel_id', 'confirmed_by', 'remarks', 'is_current'])]
class Assignment extends Model
{
    public const CREATED_AT = 'assigned_at';

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(function (Assignment $assignment): void {
            $changed = array_keys($assignment->getDirty());
            if (array_diff($changed, ['is_current']) !== [] || ($assignment->isDirty('is_current') && $assignment->is_current)) {
                throw new LogicException('An assignment is history: only ending it (is_current from true to false) is allowed.');
            }
        });

        static::deleting(function (): void {
            throw new LogicException('Assignments are history and are never deleted.');
        });
    }

    protected function casts(): array
    {
        return [
            'is_current' => 'boolean',
            'assigned_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Concern, $this> */
    public function concern(): BelongsTo
    {
        return $this->belongsTo(Concern::class, 'concern_id');
    }

    /** @return BelongsTo<Personnel, $this> */
    public function personnel(): BelongsTo
    {
        return $this->belongsTo(Personnel::class, 'assigned_personnel_id');
    }

    /** @return BelongsTo<User, $this> */
    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }
}
