<?php

namespace App\Http\Requests\Admin;

class ListOfficesRequest extends AdminListRequest
{
    /** "municipal" for offices without a barangay, or a barangay ID. */
    protected function filters(): array
    {
        return ['barangay' => ['nullable', 'regex:/^(municipal|\d+)$/']];
    }
}
