<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Barangay;
use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * Options for the configuration forms' drop-down lists. Every record is
 * returned with its status, so forms can show inactive records without
 * offering them for new links.
 */
class LookupController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return $this->ok([
            'roles' => Role::orderBy('role_id')->get()->map(fn (Role $role) => [
                'role_key' => $role->role_key,
                'role_name' => $role->role_name,
                'assignable' => in_array($role->role_key, Role::MANAGED_STAFF_ROLES, true),
            ]),
            'barangays' => Barangay::orderBy('barangay_name')->get(['barangay_id', 'barangay_name', 'status']),
            'categories' => ConcernCategory::orderBy('category_name')->get(['category_id', 'category_name', 'status']),
            'offices' => Office::with('barangay:barangay_id,barangay_name')->orderBy('office_name')->orderBy('office_id')->get()
                ->map(fn (Office $office) => [
                    'office_id' => $office->office_id,
                    'office_name' => $office->office_name,
                    'barangay_id' => $office->barangay_id,
                    'barangay_name' => $office->barangay?->barangay_name,
                    'status' => $office->status,
                ]),
            // Accounts that may be linked to an office as personnel.
            'staff_accounts' => User::with('role')
                ->whereHas('role', fn ($q) => $q->whereIn('role_key', Role::STAFF_ROLES))
                ->orderBy('full_name')
                ->orderBy('user_id')
                ->get()
                ->map(fn (User $user) => [
                    'user_id' => $user->user_id,
                    'full_name' => $user->full_name,
                    'email' => $user->email,
                    'role_key' => $user->role?->role_key,
                    'account_status' => $user->account_status,
                ]),
            'personnel' => Personnel::with('user:user_id,full_name')->orderBy('personnel_id')->get()
                ->map(fn (Personnel $p) => [
                    'personnel_id' => $p->personnel_id,
                    'office_id' => $p->office_id,
                    'full_name' => $p->user?->full_name,
                    'position' => $p->position,
                    'status' => $p->status,
                ]),
        ]);
    }
}
