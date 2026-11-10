<?php

namespace App\Policies\Concerns;

use App\Models\Role;
use App\Models\User;

/**
 * Configuration records (Phase 5) may be viewed and changed only by an LGU
 * Administrator. Routes already require role:administrator; the policy is a
 * second, record-level check. There are no delete abilities: records are
 * deactivated instead, so history stays intact.
 */
trait AdministratorOnly
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(Role::ADMINISTRATOR);
    }

    public function view(User $user): bool
    {
        return $user->hasRole(Role::ADMINISTRATOR);
    }

    public function create(User $user): bool
    {
        return $user->hasRole(Role::ADMINISTRATOR);
    }

    public function update(User $user): bool
    {
        return $user->hasRole(Role::ADMINISTRATOR);
    }
}
