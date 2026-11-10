<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Reference number plus the contact number used at submission. Formats are
 * not validated here on purpose: a malformed value simply does not match,
 * and gets the same "not found" answer as any other mismatch.
 */
class TrackConcernRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'reference_no' => ['required', 'string', 'max:40'],
            'contact_number' => ['required', 'string', 'max:20'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reference_no.required' => 'Enter the reference number you received after submitting.',
            'contact_number.required' => 'Enter the mobile number you used when submitting.',
        ];
    }
}
