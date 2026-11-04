<?php

namespace App\Http\Requests\Admin;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Creates (POST) or updates (PATCH) an Authorized Personnel or Assigned
 * Personnel account. The administrator and resident roles can never be
 * assigned from the web interface.
 */
class SaveStaffAccountRequest extends FormRequest
{
    /** Runs before validation, so a non-editable account is always a 403. */
    public function authorize(): bool
    {
        $account = $this->account();

        return $account
            ? (bool) $this->user()?->can('update', $account)
            : (bool) $this->user()?->can('create', User::class);
    }

    private function account(): ?User
    {
        return $this->route('user');
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $account = $this->account();
        $required = $account ? 'sometimes' : 'required';

        return [
            'full_name' => [$required, 'string', 'min:2', 'max:150'],
            'email' => [$required, 'string', 'email', 'max:190', Rule::unique('users', 'email')->ignore($account?->user_id, 'user_id')],
            'role' => [$required, Rule::in(Role::MANAGED_STAFF_ROLES)],
            'account_status' => [$account ? 'sometimes' : 'prohibited', 'in:active,inactive,locked'],
            // A password is set only when the account is created; later changes use the reset endpoint.
            'password' => [$account ? 'prohibited' : 'required', 'string', 'min:12', 'max:255', 'confirmed'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'role.in' => 'Choose Authorized Personnel or Assigned Personnel. Administrator accounts are created only with the create-admin command.',
            'email.unique' => 'An account with this email address already exists.',
            'password.min' => 'The password must be at least 12 characters.',
            'password.prohibited' => 'Use the password reset action to change a password.',
            'account_status.prohibited' => 'New accounts are created as active.',
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('full_name'))) {
            $this->merge(['full_name' => trim($this->input('full_name'))]);
        }
        if (is_string($this->input('email'))) {
            $this->merge(['email' => strtolower(trim($this->input('email')))]);
        }
    }
}
