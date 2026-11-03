<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'user_id' => $this->user_id,
            'full_name' => $this->full_name,
            'email' => $this->email,
            'account_status' => $this->account_status,
            'last_login_at' => $this->last_login_at?->toAtomString(),
            'role' => [
                'role_key' => $this->role?->role_key,
                'role_name' => $this->role?->role_name,
            ],
        ];
    }
}
