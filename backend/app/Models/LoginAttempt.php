<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

#[Table('login_attempts', key: 'attempt_id')]
#[Fillable(['email', 'ip_address', 'succeeded'])]
class LoginAttempt extends Model
{
    public const CREATED_AT = 'attempted_at';

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'succeeded' => 'boolean',
            'attempted_at' => 'datetime',
        ];
    }
}
