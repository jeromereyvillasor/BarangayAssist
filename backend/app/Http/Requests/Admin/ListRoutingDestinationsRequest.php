<?php

namespace App\Http\Requests\Admin;

class ListRoutingDestinationsRequest extends AdminListRequest
{
    protected function sortable(): array
    {
        return ['category_id' => 'category_id', 'status' => 'status', 'created_at' => 'created_at'];
    }

    /** "barangay" is "all" for every-barangay rules, or a barangay ID. */
    protected function filters(): array
    {
        return [
            'category_id' => ['nullable', 'integer', 'exists:concern_categories,category_id'],
            'office_id' => ['nullable', 'integer', 'exists:offices,office_id'],
            'barangay' => ['nullable', 'regex:/^(all|\d+)$/'],
        ];
    }
}
