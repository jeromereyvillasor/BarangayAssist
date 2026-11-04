<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ResetPasswordRequest extends FormRequest
{
    /** Runs before validation, so a non-editable account is always a 403. */
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('resetPassword', $this->route('user'));
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return ['password' => ['required', 'string', 'min:12', 'max:255', 'confirmed']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['password.min' => 'The password must be at least 12 characters.'];
    }
}
