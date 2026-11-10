<?php

namespace App\Http\Requests\Admin;

use App\Models\Barangay;
use App\Models\Office;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Creates (POST) or updates (PATCH) an office. An office belongs to one
 * barangay, or to none when it is a municipal-level office or operational group.
 */
class SaveOfficeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    private function office(): ?Office
    {
        return $this->route('office');
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $required = $this->office() ? 'sometimes' : 'required';

        return [
            'office_name' => [$required, 'string', 'min:2', 'max:150'],
            'barangay_id' => ['sometimes', 'nullable', 'integer', 'exists:barangays,barangay_id'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'in:active,inactive'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'office_name.required' => 'Enter the office name.',
            'barangay_id.exists' => 'Select a barangay from the list, or leave it empty for a municipal office.',
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['office_name', 'description'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
        if ($this->input('description') === '') {
            $this->merge(['description' => null]);
        }
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $office = $this->office();
            $barangayId = $this->has('barangay_id') ? $this->input('barangay_id') : $office?->barangay_id;
            $barangayChanged = $office && $this->has('barangay_id') && (int) $office->barangay_id !== (int) $barangayId;

            // A new link must point to an active barangay.
            if ($barangayId !== null && ($office === null || $barangayChanged)
                && Barangay::where('barangay_id', $barangayId)->value('status') !== 'active') {
                $validator->errors()->add('barangay_id', 'The selected barangay is inactive.');
            }

            // Personnel and routing rules depend on where an office is; moving it would
            // silently change them. Deactivate it and create a new office instead.
            if ($barangayChanged && ($office->personnel()->exists() || $office->routingDestinations()->exists())) {
                $validator->errors()->add('barangay_id', 'This office already has personnel or routing rules, so its barangay cannot be changed. Deactivate it and create a new office instead.');
            }

            // Unique name within the same barangay, or among municipal offices (MySQL's
            // unique index does not cover the municipal case because of NULL).
            // Case-insensitive, matching MySQL's utf8mb4_unicode_ci collation.
            $name = (string) $this->input('office_name', $office?->office_name);
            $duplicate = Office::query()
                ->whereRaw('LOWER(office_name) = ?', [mb_strtolower($name)])
                ->when($barangayId === null, fn ($q) => $q->whereNull('barangay_id'), fn ($q) => $q->where('barangay_id', $barangayId))
                ->when($office, fn ($q) => $q->whereKeyNot($office->office_id))
                ->exists();
            if ($duplicate) {
                $validator->errors()->add('office_name', $barangayId === null
                    ? 'A municipal office with this name already exists.'
                    : 'An office with this name already exists in the selected barangay.');
            }
        }];
    }
}
