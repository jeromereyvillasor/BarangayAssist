<?php

namespace App\Http\Requests\Admin;

class ListRoutingDestinationsRequest extends AdminListRequest
{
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
