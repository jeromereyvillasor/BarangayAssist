<?php

namespace App\Http\Resources\Admin;

use App\Models\Personnel;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Personnel */
class PersonnelResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'personnel_id' => $this->personnel_id,
            'position' => $this->position,
            'status' => $this->status,
            'account' => [
                'user_id' => $this->user_id,
                'full_name' => $this->user?->full_name,
                'email' => $this->user?->email,
                'role_key' => $this->user?->role?->role_key,
                'account_status' => $this->user?->account_status,
            ],
            'office' => [
                'office_id' => $this->office_id,
                'office_name' => $this->office?->office_name,
                'barangay_name' => $this->office?->barangay?->barangay_name,
                'status' => $this->office?->status,
            ],
            'created_at' => $this->created_at?->toAtomString(),
            'updated_at' => $this->updated_at?->toAtomString(),
        ];
    }
}
