<?php

namespace App\Services\Concerns;

use App\Models\Concern;
use App\Models\ConcernStatusHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Status changes after assignment (Phase 8, requirements ST-1 to ST-9):
 * Assigned → In Progress → Resolved, made only by the current assignee (D5).
 *
 * - No skipped or backward steps, and nothing after Resolved (D7): refused with 409.
 * - The client sends the status it saw (expected_status). If the concern changed
 *   in the meantime, the update is refused with 409 and the user reloads.
 * - Start work adds a public entry with interim wording. Resolve adds a public
 *   resolution entry with the staff remark (is_resolution = 1, D6). An optional
 *   internal note is a separate entry with is_public = 0 and no status change.
 *
 * Everything runs in one transaction. The concern row is locked first, then the
 * assignee's account row (CR-3, the same order as assignment), and the assignee
 * check is repeated under the lock. Deadlocks are retried (CR-5).
 */
class ConcernStatusService
{
    /** The only allowed move from each status. */
    public const TRANSITIONS = [
        'assigned' => 'in_progress',
        'in_progress' => 'resolved',
    ];

    public const NOT_ASSIGNEE_MESSAGE = 'Only the personnel currently assigned to this concern can update its status.';

    private const TRANSACTION_ATTEMPTS = 3;

    /** The status a concern in $status may move to next, or null when none. */
    public static function nextStatus(string $status): ?string
    {
        return self::TRANSITIONS[$status] ?? null;
    }

    /**
     * @param  array{status: string, expected_status: string, remarks?: ?string, internal_note?: ?string}  $data
     */
    public function update(Concern $concern, User $actor, array $data): Concern
    {
        return DB::transaction(function () use ($concern, $actor, $data) {
            $concern = Concern::whereKey($concern->concern_id)->lockForUpdate()->firstOrFail();
            $actor = User::with('role')->whereKey($actor->user_id)->lockForUpdate()->firstOrFail();

            // Repeated under the lock: the assignment, membership, or account may have
            // changed since the request was authorized.
            if (Gate::forUser($actor)->denies('updateStatus', $concern)) {
                throw new AccessDeniedHttpException(self::NOT_ASSIGNEE_MESSAGE);
            }

            $current = $concern->status;
            if ($current !== $data['expected_status']) {
                throw new ConflictHttpException('This concern was updated in the meantime. Reload it to see its current status.');
            }

            $target = $data['status'];
            if (self::nextStatus($current) !== $target) {
                throw new ConflictHttpException($current === 'resolved'
                    ? 'This concern is already resolved. A resolved concern cannot be changed.'
                    : 'A concern moves from Assigned to In Progress, then to Resolved, one step at a time.');
            }

            $concern->update(['status' => $target]);

            $resolving = $target === 'resolved';
            $this->history($concern, $actor, $current, $target, $resolving ? $data['remarks'] : PublicHistoryWording::IN_PROGRESS, public: true, resolution: $resolving);

            $note = $data['internal_note'] ?? null;
            if ($note !== null) {
                $this->history($concern, $actor, $target, $target, $note, public: false, resolution: false);
            }

            return $concern;
        }, self::TRANSACTION_ATTEMPTS);
    }

    private function history(Concern $concern, User $actor, string $from, string $to, string $remarks, bool $public, bool $resolution): void
    {
        ConcernStatusHistory::create([
            'concern_id' => $concern->concern_id,
            'updated_by' => $actor->user_id,
            'previous_status' => $from,
            'new_status' => $to,
            'remarks' => $remarks,
            'is_public' => $public,
            'is_resolution' => $resolution,
        ]);
    }
}
