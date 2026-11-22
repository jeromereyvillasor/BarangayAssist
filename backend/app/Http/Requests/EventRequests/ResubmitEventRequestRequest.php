<?php

namespace App\Http\Requests\EventRequests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The requester's update to a request returned For Revision (E2). Verified by
 * reference number plus mobile number, like tracking. The barangay, organizer
 * name, and mobile number cannot be changed here.
 */
class ResubmitEventRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        EventRequestRules::clean($this, ['response_note', ...EventRequestRules::EDITABLE]);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'reference_no' => ['required', 'string', 'max:40'],
            'contact_number' => ['required', 'string', 'max:20'],
            'response_note' => ['required', 'string', 'min:10', 'max:1000'],
            'barangay_id' => ['prohibited'],
            'organizer_name' => ['prohibited'],
            ...EventRequestRules::details(partial: true),
            ...EventRequestRules::documents(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'response_note.required' => 'Explain what you changed or answer the reviewer\'s request.',
            'response_note.min' => 'Write a response of at least 10 characters.',
            'response_note.max' => 'Keep the response under 1,000 characters.',
            'barangay_id.prohibited' => 'The barangay of a suggestion cannot be changed. Submit a new suggestion instead.',
            'organizer_name.prohibited' => 'The organizer of a suggestion cannot be changed. Submit a new suggestion instead.',
            ...EventRequestRules::messages(),
        ];
    }
}
