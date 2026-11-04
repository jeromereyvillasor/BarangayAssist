<?php

namespace App\Http\Resources;

use App\Models\Concern;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the staff concern list. Contact details are left out of the
 * list and shown only on the detail view.
 *
 * @mixin Concern
 */
class StaffConcernListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'concern_id' => $this->concern_id,
            'reference_no' => $this->reference_no,
            'status' => $this->status,
            'barangay' => $this->barangay?->barangay_name,
            'location' => $this->location,
            'description_excerpt' => mb_strimwidth($this->description, 0, 140, '…'),
            'category' => $this->category?->category_name,
            'office' => $this->office?->office_name,
            'has_attachment' => (bool) ($this->attachments_count ?? 0),
            'submitted_at' => $this->submitted_at?->toAtomString(),
        ];
    }
}
