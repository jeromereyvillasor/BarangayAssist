<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

#[Table('users', key: 'user_id')]
#[Fillable(['role_id', 'full_name', 'email', 'password_hash', 'account_status', 'last_login_at'])]
#[Hidden(['password_hash'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory;

    /** The existing schema stores the hash in password_hash. */
    protected $authPasswordName = 'password_hash';

    /** The schema has no remember_token column; "remember me" is not used. */
    protected $rememberTokenName = '';

    protected function casts(): array
    {
        return [
            'password_hash' => 'hashed',
            'last_login_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    /** @return HasMany<Personnel, $this> */
    public function personnel(): HasMany
    {
        return $this->hasMany(Personnel::class, 'user_id');
    }

    public function hasRole(string ...$roleKeys): bool
    {
        return in_array($this->role?->role_key, $roleKeys, true);
    }

    public function isActive(): bool
    {
        return $this->account_status === 'active';
    }
}
