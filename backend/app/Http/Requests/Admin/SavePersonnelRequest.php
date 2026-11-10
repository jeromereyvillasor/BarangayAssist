<?php

namespace App\Http\Requests\Admin;

use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Links a staff account to an office with a position (research: "Personnel
 * links authorized user accounts to their office assignments").
 *
 * The account and office of an existing record cannot change, because
 * assignment history (Phase 6) refers to personnel records. To move someone,
 * deactivate the old record and create a new one.
 */
class SavePersonnelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    private function personnel(): ?Personnel
    {
        return $this->route('personnel');
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $existing = $this->personnel() !== null;

        return [
            'user_id' => [$existing ? 'prohibited' : 'required', 'integer', 'exists:users,user_id'],
            'office_id' => [$existing ? 'prohibited' : 'required', 'integer', 'exists:offices,office_id'],
            'position' => [$existing ? 'sometimes' : 'required', 'string', 'min:2', 'max:120'],
            'status' => ['sometimes', 'in:active,inactive'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'user_id.required' => 'Select a staff account.',
            'office_id.required' => 'Select an office.',
            'position.required' => 'Enter the position.',
            'user_id.prohibited' => 'The account of a personnel record cannot be changed. Deactivate it and create a new record.',
            'office_id.prohibited' => 'The office of a personnel record cannot be changed. Deactivate it and create a new record.',
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('position'))) {
            $this->merge(['position' => trim($this->input('position'))]);
        }
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $personnel = $this->personnel();
            $becomesActive = $personnel === null
                ? $this->input('status', 'active') === 'active'
                : ($this->input('status') === 'active' && $personnel->status !== 'active');

            $account = User::with('role')->find($personnel?->user_id ?? $this->input('user_id'));
            $office = Office::find($personnel?->office_id ?? $this->input('office_id'));

            if ($personnel === null && ! $account?->hasRole(...Role::STAFF_ROLES)) {
                $validator->errors()->add('user_id', 'Only staff accounts can be linked to an office.');

                return;
            }

            if ($becomesActive && ! $account?->isActive()) {
                $validator->errors()->add($personnel ? 'status' : 'user_id', 'The staff account is not active.');
            }
            if ($becomesActive && $office?->status !== 'active') {
                $validator->errors()->add($personnel ? 'status' : 'office_id', 'The office is inactive.');
            }

            if ($personnel === null
                && Personnel::where('user_id', $account->user_id)->where('office_id', $office->office_id)->exists()) {
                $validator->errors()->add('office_id', 'This account is already linked to this office. Edit or reactivate the existing record instead.');
            }
        }];
    }
}
