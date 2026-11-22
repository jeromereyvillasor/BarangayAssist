<?php

namespace App\Http\Requests\EventRequests;

use Illuminate\Foundation\Http\FormRequest;

/** Reference number plus the mobile number used at submission. */
class TrackEventRequestRequest extends FormRequest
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
            'reference_no.required' => 'Enter the reference number of your event suggestion.',
            'contact_number.required' => 'Enter the mobile number you used when submitting.',
        ];
    }
}
