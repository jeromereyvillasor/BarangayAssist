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

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'role_id');
    }
}
