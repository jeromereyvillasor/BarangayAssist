<?php

namespace App\Http\Resources;

use App\Models\Barangay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Barangay */
class BarangayResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'barangay_id' => $this->barangay_id,
            'barangay_name' => $this->barangay_name,
        ];
    }
}
