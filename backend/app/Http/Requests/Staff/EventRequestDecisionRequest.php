<?php

namespace App\Http\Requests\Staff;

use App\Models\EventRequest;
use App\Services\EventRequests\EventRequestDecisionService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A reviewer's decision on an event request. expected_history_id is the newest
 * history entry the reviewer saw, so a decision is never made on a request
 * that changed in the meantime. Status rules are checked in
 * EventRequestDecisionService under a row lock.
 */
class EventRequestDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var EventRequest $eventRequest */
        $eventRequest = $this->route('eventRequest');

        return $this->user()->can('decide', $eventRequest);
    }

    protected function prepareForValidation(): void
    {
        $remarks = $this->input('remarks');
        $this->merge(['remarks' => is_string($remarks) && trim($remarks) !== '' ? trim($remarks) : null]);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(array_keys(EventRequestDecisionService::TRANSITIONS))],
            'remarks' => ['nullable', 'string', 'max:1000', Rule::requiredIf(fn () => in_array($this->input('action'), EventRequestDecisionService::REMARKS_REQUIRED, true))],
            'expected_history_id' => ['required', 'integer'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $remarks = $this->input('remarks');
            if (in_array($this->input('action'), EventRequestDecisionService::REMARKS_REQUIRED, true) && is_string($remarks) && mb_strlen($remarks) < 10) {
                $validator->errors()->add('remarks', 'Write at least 10 characters so the submitter understands the decision.');
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'action.required' => 'Choose a decision.',
            'action.in' => 'Choose a decision from the list.',
            'remarks.required' => $this->input('action') === 'reject'
                ? 'Give the reason for rejecting the suggestion.'
                : 'Explain what the submitter needs to provide or change.',
            'remarks.max' => 'Keep the remarks under 1,000 characters.',
            'expected_history_id.required' => 'Reload the suggestion and try again.',
        ];
    }
}
