<?php

namespace App\Http\Requests\Admin;

class ListOfficesRequest extends AdminListRequest
{
    protected function sortable(): array
    {
        return ['office_name' => 'office_name', 'status' => 'status', 'created_at' => 'created_at'];
    }

    /** "municipal" for offices without a barangay, or a barangay ID. */
    protected function filters(): array
    {
        return ['barangay' => ['nullable', 'regex:/^(municipal|\d+)$/']];
    }
}
