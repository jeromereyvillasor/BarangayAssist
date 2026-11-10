<?php

namespace App\Http\Requests\Staff;

use App\Http\Requests\AcceptsSortParameter;
use App\Models\EventRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListEventRequestsRequest extends FormRequest
{
    use AcceptsSortParameter, NormalizesBooleanQuery;

    public function authorize(): bool
    {
        return $this->user()->can('viewAny', EventRequest::class);
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeBooleanQuery(['awaiting_decision']);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(EventRequest::STATUSES)],
            // Submitted, For Review, or For Revision: requests without a final decision.
            'awaiting_decision' => ['nullable', 'boolean'],
            'barangay_id' => ['nullable', 'integer', 'exists:barangays,barangay_id'],
            'search' => ['nullable', 'string', 'max:200'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'sort' => $this->sortRules(),
        ];
    }

    /** status sorts in workflow order (as declared), the same on MySQL and SQLite. */
    protected function sortable(): array
    {
        return [
            'submitted_at' => 'submitted_at',
            'proposed_date' => 'proposed_date',
            'status' => ['status', EventRequest::STATUSES],
            'event_title' => 'event_title',
        ];
    }
}
