<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListStaffAccountsRequest;
use App\Http\Requests\Admin\ResetPasswordRequest;
use App\Http\Requests\Admin\SaveStaffAccountRequest;
use App\Http\Resources\Admin\StaffAccountResource;
use App\Models\Role;
use App\Models\User;
use App\Services\SessionTerminationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Staff accounts (research: "Administrators manage user accounts").
 *
 * Only Authorized Personnel and Assigned Personnel accounts can be created or
 * changed here. Administrator accounts are created with the create-admin
 * command and are read-only on the web, so no one can be promoted to
 * administrator and no administrator can be locked out from this interface.
 * Accounts are never deleted; they are deactivated.
 */
class StaffAccountController extends Controller
{
    public function index(ListStaffAccountsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', User::class);

        $accounts = User::query()
            ->with(['role', 'personnel.office:office_id,office_name'])
            ->when($request->validated('role'), fn ($q, $role) => $q->whereHas('role', fn ($r) => $r->where('role_key', $role)))
            ->when($request->validated('status'), fn ($q, $status) => $q->where('account_status', $status))
            ->when($request->searchPattern(), fn ($q, $pattern) => $q->where(fn ($w) => $w->where('full_name', 'like', $pattern)->orWhere('email', 'like', $pattern)))
            // ?sort= (allow-listed) or the default: by name, then ID so equal names page stably.
            ->tap(fn ($q) => $request->applySort($q, 'user_id', fn ($d) => $d->orderBy('full_name')->orderBy('user_id')))
            ->paginate($request->perPage())
            ->withQueryString();

        return $this->ok(StaffAccountResource::collection($accounts));
    }

    public function store(SaveStaffAccountRequest $request): JsonResponse
    {
        Gate::authorize('create', User::class);
        $data = $request->validated();

        $account = User::create([
            'role_id' => Role::where('role_key', $data['role'])->value('role_id'),
            'full_name' => $data['full_name'],
            'email' => $data['email'],
            'password_hash' => $data['password'], // hashed by the model's "hashed" cast
            'account_status' => 'active',
        ]);

        return $this->ok(new StaffAccountResource($account->load(['role', 'personnel.office'])), 201);
    }

    public function update(SaveStaffAccountRequest $request, User $user, SessionTerminationService $sessions): JsonResponse
    {
        Gate::authorize('update', $user);
        $data = $request->validated();

        $changes = collect($data)->only(['full_name', 'email', 'account_status'])->all();
        if (isset($data['role'])) {
            $changes['role_id'] = Role::where('role_key', $data['role'])->value('role_id');
        }

        // Deactivating or locking also ends the account's existing sessions. (The
        // "active" middleware already refuses such accounts on their next request.)
        $endsSessions = in_array($changes['account_status'] ?? null, ['inactive', 'locked'], true)
            && $user->account_status === 'active';

        DB::transaction(function () use ($user, $changes, $endsSessions, $sessions) {
            $user->update($changes);
            if ($endsSessions) {
                $sessions->endAllFor($user);
            }
        });

        return $this->ok(new StaffAccountResource($user->fresh()->load(['role', 'personnel.office'])));
    }

    /** Sets a new password and signs the account out of every existing session. */
    public function resetPassword(ResetPasswordRequest $request, User $user, SessionTerminationService $sessions): JsonResponse
    {
        Gate::authorize('resetPassword', $user);

        DB::transaction(function () use ($user, $request, $sessions) {
            $user->update(['password_hash' => $request->validated('password')]);
            $sessions->endAllFor($user);
        });

        return $this->ok(['password_reset' => true]);
    }
}
