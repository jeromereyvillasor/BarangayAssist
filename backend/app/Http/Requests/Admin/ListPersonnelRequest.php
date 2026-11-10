<?php

namespace App\Http\Requests\Admin;

class ListPersonnelRequest extends AdminListRequest
{
    protected function filters(): array
    {
        return ['office_id' => ['nullable', 'integer', 'exists:offices,office_id']];
    }
}
