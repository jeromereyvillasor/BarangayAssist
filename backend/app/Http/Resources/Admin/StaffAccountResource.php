<?php

namespace App\Http\Resources\Admin;

use App\Models\User;
use App\Policies\UserPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An account as shown on the configuration pages. The password hash is never
 * included. "editable" is false for administrator and resident accounts,
 * which cannot be changed from the web interface.
 *
 * @mixin User
 */
class StaffAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'user_id' => $this->user_id,
            'full_name' => $this->full_name,
            'email' => $this->email,
            'role' => [
                'role_key' => $this->role?->role_key,
                'role_name' => $this->role?->role_name,
            ],
            'account_status' => $this->account_status,
            'editable' => UserPolicy::isManaged($this->resource),
            'is_current_user' => $request->user()?->user_id === $this->user_id,
            'offices' => $this->whenLoaded('personnel', fn () => $this->personnel->map(fn ($p) => [
                'personnel_id' => $p->personnel_id,
                'office_name' => $p->office?->office_name,
                'position' => $p->position,
                'status' => $p->status,
            ])->values()),
            'last_login_at' => $this->last_login_at?->toAtomString(),
            'created_at' => $this->created_at?->toAtomString(),
        ];
    }
}
