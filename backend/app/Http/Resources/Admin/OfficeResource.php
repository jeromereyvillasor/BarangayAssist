<?php

namespace App\Http\Resources\Admin;

use App\Models\Office;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Office */
class OfficeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'office_id' => $this->office_id,
            'office_name' => $this->office_name,
            'description' => $this->description,
            'level' => $this->barangay_id === null ? 'municipal' : 'barangay',
            'barangay' => $this->barangay_id === null ? null : [
                'barangay_id' => $this->barangay_id,
                'barangay_name' => $this->barangay?->barangay_name,
            ],
            'status' => $this->status,
            'active_personnel_count' => $this->whenCounted('active_personnel_count'),
            'active_routing_count' => $this->whenCounted('active_routing_count'),
            'created_at' => $this->created_at?->toAtomString(),
            'updated_at' => $this->updated_at?->toAtomString(),
        ];
    }
}
