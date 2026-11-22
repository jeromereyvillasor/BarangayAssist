<?php

namespace App\Http\Resources\Admin;

use App\Models\RoutingDestination;
use App\Services\RoutingConfigurationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RoutingDestination */
class RoutingDestinationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $personnel = $this->personnel;

        return [
            'routing_id' => $this->routing_id,
            'category' => ['category_id' => $this->category_id, 'category_name' => $this->category?->category_name, 'status' => $this->category?->status],
            'office' => [
                'office_id' => $this->office_id,
                'office_name' => $this->office?->office_name,
                'barangay_name' => $this->office?->barangay?->barangay_name,
                'status' => $this->office?->status,
            ],
            // null barangay = the rule applies to every barangay.
            'barangay' => $this->barangay_id === null ? null : [
                'barangay_id' => $this->barangay_id,
                'barangay_name' => $this->barangay?->barangay_name,
                'status' => $this->barangay?->status,
            ],
            'scope' => $this->barangay_id === null ? 'all_barangays' : 'barangay',
            // Legacy barangay-specific rule (RT-5): kept for review, never used for routing,
            // and only deactivated or annotated.
            'legacy' => $this->barangay_id !== null,
            'default_personnel' => $personnel === null ? null : [
                'personnel_id' => $personnel->personnel_id,
                'full_name' => $personnel->user?->full_name,
                'position' => $personnel->position,
                'usable' => RoutingConfigurationService::usableDefaultPersonnel($this->resource) !== null,
            ],
            'notes' => $this->notes,
            'status' => $this->status,
            // Same conditions as RoutingConfigurationService::usableMunicipalRules(): an active
            // municipality-wide rule with an active category and an active MUNICIPAL office.
            // Whether it actually routes also depends on it being the only one (see coverage).
            'usable' => $this->status === 'active'
                && $this->barangay_id === null
                && $this->office?->status === 'active'
                && $this->office?->barangay_id === null
                && $this->category?->status === 'active',
            'created_at' => $this->created_at?->toAtomString(),
            'updated_at' => $this->updated_at?->toAtomString(),
        ];
    }
}
