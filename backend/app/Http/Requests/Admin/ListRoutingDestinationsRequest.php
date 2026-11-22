<?php

namespace App\Http\Requests\Admin;

class ListRoutingDestinationsRequest extends AdminListRequest
{
    protected function sortable(): array
    {
        return ['category_id' => 'category_id', 'status' => 'status', 'created_at' => 'created_at'];
    }

    /**
     * "barangay" is "all" for municipality-wide rules, "legacy" for every legacy
     * barangay-specific rule (the "Review needed" list), or a barangay ID.
     */
    protected function filters(): array
    {
        return [
            'category_id' => ['nullable', 'integer', 'exists:concern_categories,category_id'],
            'office_id' => ['nullable', 'integer', 'exists:offices,office_id'],
            'barangay' => ['nullable', 'regex:/^(all|legacy|\d+)$/'],
        ];
    }
}
