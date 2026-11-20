<?php

namespace App\Http\Requests\Staff;

use App\Models\Concern;
use App\Services\Concerns\ConcernStatusService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A status update by the current assignee (Phase 8):
 * - status: the new status, in_progress or resolved;
 * - expected_status: the status the user saw, so a concern changed in the
 *   meantime is not updated by mistake;
 * - remarks: the resolution remark, required to resolve and shown to the
 *   resident (D6); not accepted when starting work;
 * - internal_note: optional, for staff only, never shown to the resident.
 *
 * Authorization (ConcernPolicy::updateStatus) runs before validation. Whether
 * the step is allowed is checked in ConcernStatusService under a row lock.
 */
class UpdateConcernStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Concern $concern */
        $concern = $this->route('concern');

        return $this->user()->can('updateStatus', $concern);
    }

    protected function failedAuthorization(): void
    {
        throw new AuthorizationException(ConcernStatusService::NOT_ASSIGNEE_MESSAGE);
    }

    protected function prepareForValidation(): void
    {
        foreach (['remarks', 'internal_note'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $value = trim($value);
                $this->merge([$field => $value === '' ? null : $value]);
            }
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::in(array_values(ConcernStatusService::TRANSITIONS))],
            'expected_status' => ['required', 'string', Rule::in(Concern::STATUSES)],
            'remarks' => ['nullable', 'required_if:status,resolved', 'prohibited_unless:status,resolved', 'string', 'min:10', 'max:1000'],
            'internal_note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'status.required' => 'Choose the new status.',
            'status.in' => 'The status can only be changed to In Progress or Resolved.',
            'expected_status.required' => 'Reload the concern and try again.',
            'expected_status.in' => 'Reload the concern and try again.',
            'remarks.required_if' => 'Describe how the concern was resolved. The resident will see this.',
            'remarks.prohibited_unless' => 'Resolution remarks are only used when resolving. Use the internal note instead.',
            'remarks.min' => 'Write at least 10 characters about how the concern was resolved.',
            'remarks.max' => 'Keep the resolution remarks under 1,000 characters.',
            'internal_note.max' => 'Keep the internal note under 1,000 characters.',
        ];
    }
}
