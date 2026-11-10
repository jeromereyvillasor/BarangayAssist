<?php

namespace App\Http\Requests\Admin;

class ListPersonnelRequest extends AdminListRequest
{
    protected function sortable(): array
    {
        return ['personnel_id' => 'personnel_id', 'position' => 'position', 'status' => 'status'];
    }

    protected function filters(): array
    {
        return ['office_id' => ['nullable', 'integer', 'exists:offices,office_id']];
    }
}
