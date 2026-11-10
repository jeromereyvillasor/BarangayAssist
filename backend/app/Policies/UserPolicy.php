<?php

namespace App\Policies;

use App\Models\Role;
use App\Models\User;

/**
 * Staff account management from the web interface.
 *
 * Administrators may list all accounts, but may only create, edit, and reset
 * passwords for Authorized Personnel and Assigned Personnel accounts.
 * Administrator accounts are managed only with the create-admin command and
 * are read-only here, so no administrator can be created, promoted, demoted,
 * deactivated, or locked out through the web interface. Resident accounts are
 * not part of the staff workspace and are read-only as well.
 */
class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasRole(Role::ADMINISTRATOR);
    }

    public function create(User $actor): bool
    {
        return $actor->hasRole(Role::ADMINISTRATOR);
    }

    public function update(User $actor, User $account): bool
    {
        return $actor->hasRole(Role::ADMINISTRATOR) && self::isManaged($account);
    }

    public function resetPassword(User $actor, User $account): bool
    {
        return $this->update($actor, $account);
    }

    public static function isManaged(User $account): bool
    {
        return $account->hasRole(...Role::MANAGED_STAFF_ROLES);
    }
}
