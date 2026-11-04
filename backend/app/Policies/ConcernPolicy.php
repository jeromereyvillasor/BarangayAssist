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

    /** Supporting photos follow the same rule as the concern itself. */
    public function downloadAttachment(User $user, Concern $concern): bool
    {
        return $this->view($user, $concern);
    }
}
