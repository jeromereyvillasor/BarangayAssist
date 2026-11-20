<?php

namespace App\Policies;

use App\Models\Concern;
use App\Models\Role;
use App\Models\User;

/**
 * Record-level access to citizen concerns in the staff workspace.
 * Residents never reach these checks: they use reference-number tracking.
 */
class ConcernPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL, Role::ASSIGNED_PERSONNEL);
    }

    public function view(User $user, Concern $concern): bool
    {
        if ($user->hasRole(Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL)) {
            return true;
        }

        if ($user->hasRole(Role::ASSIGNED_PERSONNEL)) {
            return $concern->currentAssignment()
                ->whereHas('personnel', fn ($q) => $q->where('user_id', $user->user_id))
                ->exists();
        }

        return false;
    }

    /**
     * Confirming or changing the classification and routing, and making the
     * initial assignment (Phase 6). Assigned Personnel may view the AI
     * recommendation for concerns assigned to them but never review.
     * Workflow conditions (status, existing assignment) are checked in
     * ConcernReviewService and answered with 409.
     */
    public function review(User $user, Concern $concern): bool
    {
        return $user->hasRole(Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL);
    }

    /**
     * Moving a concern to In Progress or Resolved (Phase 8). Only the current
     * assignee may do it (D5), never Administrators or Authorized Personnel in
     * general. All of these must hold:
     * - the account is active;
     * - the role can receive assignments (Role::ASSIGNABLE_ROLES);
     * - the concern's current assignment belongs to this user, through a
     *   personnel record (office membership) that is still active.
     * A former assignee or a deactivated membership fails. Which step is allowed
     * next is checked in ConcernStatusService (409).
     */
    public function updateStatus(User $user, Concern $concern): bool
    {
        if (! $user->isActive() || ! $user->hasRole(...Role::ASSIGNABLE_ROLES)) {
            return false;
        }

        return $concern->currentAssignment()
            ->whereHas('personnel', fn ($q) => $q->where('user_id', $user->user_id)->where('status', 'active'))
            ->exists();
    }

    /** Asking for another AI analysis follows the same rule as review. */
    public function requestAnalysis(User $user, Concern $concern): bool
    {
        return $this->review($user, $concern);
    }

    /** Supporting photos follow the same rule as the concern itself. */
    public function downloadAttachment(User $user, Concern $concern): bool
    {
        return $this->view($user, $concern);
    }
}
