<?php

namespace App\Http\Requests\EventRequests;

use App\Support\PhoneNumber;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Public event request submission (research FR 123–125). No account is
 * needed; the requester tracks the request with the reference number and the
 * mobile number given here.
 */
class StoreEventRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        EventRequestRules::clean($this, ['organizer_name', 'contact_number', ...EventRequestRules::EDITABLE]);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'barangay_id' => ['required', 'integer', Rule::exists('barangays', 'barangay_id')->where('status', 'active')],
            'organizer_name' => ['required', 'string', 'min:2', 'max:150'],
            'contact_number' => ['required', 'string', 'max:20', function (string $attribute, mixed $value, Closure $fail) {
                if (PhoneNumber::normalize(is_string($value) ? $value : null) === null) {
                    $fail('Enter a valid Philippine mobile number, for example 0917 123 4567.');
                }
            }],
            ...EventRequestRules::details(partial: false),
            ...EventRequestRules::documents(),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'barangay_id.required' => 'Select the barangay where the event will be held.',
            'barangay_id.exists' => 'Select a barangay from the list.',
            'organizer_name.required' => 'Enter the name of the organizer or requesting group.',
            'contact_number.required' => 'Enter a mobile number so the suggestion can be tracked.',
            ...EventRequestRules::messages(),
        ];
    }
}
