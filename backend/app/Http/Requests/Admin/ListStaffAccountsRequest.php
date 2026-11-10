<?php

namespace App\Http\Requests\Admin;

use App\Models\Role;
use Illuminate\Validation\Rule;

class ListStaffAccountsRequest extends AdminListRequest
{
    protected function sortable(): array
    {
        return ['full_name' => 'full_name', 'email' => 'email', 'account_status' => 'account_status', 'last_login_at' => 'last_login_at'];
    }

    protected function filters(): array
    {
        return ['role' => ['nullable', Rule::in([...Role::STAFF_ROLES, Role::RESIDENT])]];
    }

    /** Accounts can also be locked (users.account_status). */
    protected function statusValues(): array
    {
        return ['active', 'inactive', 'locked'];
    }
}
