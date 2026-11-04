<?php

namespace App\Http\Requests\Admin;

use App\Models\Barangay;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Creates (POST) or updates (PATCH) a barangay record (subject to LGU confirmation). */
class SaveBarangayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $required = $this->route('barangay') ? 'sometimes' : 'required';

        return [
            'barangay_name' => [$required, 'string', 'min:2', 'max:120'],
            'status' => ['sometimes', 'in:active,inactive'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['barangay_name.required' => 'Enter the barangay name.'];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('barangay_name'))) {
            $this->merge(['barangay_name' => trim($this->input('barangay_name'))]);
        }
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || ! $this->has('barangay_name')) {
                return;
            }
            /** @var Barangay|null $barangay */
            $barangay = $this->route('barangay');
            $duplicate = Barangay::whereRaw('LOWER(barangay_name) = ?', [mb_strtolower($this->input('barangay_name'))])
                ->when($barangay, fn ($q) => $q->whereKeyNot($barangay->barangay_id))
                ->exists();
            if ($duplicate) {
                $validator->errors()->add('barangay_name', 'A barangay with this name already exists.');
            }
        }];
    }
}
