<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Table('roles', key: 'role_id')]
#[Fillable(['role_key', 'role_name', 'description'])]
#[WithoutTimestamps]
class Role extends Model
{
    public const ADMINISTRATOR = 'administrator';

    public const AUTHORIZED_PERSONNEL = 'authorized_personnel';

    public const ASSIGNED_PERSONNEL = 'assigned_personnel';

    public const RESIDENT = 'resident';

    /** Roles that may sign in to the staff workspace. */
    public const STAFF_ROLES = [self::ADMINISTRATOR, self::AUTHORIZED_PERSONNEL, self::ASSIGNED_PERSONNEL];

    /**
     * Roles that administrators may create and edit from the web interface and the
     * create-staff command. Administrator accounts are created only with the
     * create-admin command; resident accounts are not part of the staff workspace.
     */
    public const MANAGED_STAFF_ROLES = [self::AUTHORIZED_PERSONNEL, self::ASSIGNED_PERSONNEL];

    /**
     * Roles whose personnel records may receive a concern assignment. Personnel
     * linked to an administrator account are not assignable; administrators keep
     * review and configuration access without becoming operational assignees.
     */
    public const ASSIGNABLE_ROLES = [self::AUTHORIZED_PERSONNEL, self::ASSIGNED_PERSONNEL];

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'role_id');
    }
}
