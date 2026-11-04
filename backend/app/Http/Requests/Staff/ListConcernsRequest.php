<?php

namespace App\Http\Requests\Staff;

use App\Models\Concern;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListConcernsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(Concern::STATUSES)],
            // Submitted or For Review: concerns still waiting for a human decision or assignment.
            'awaiting_review' => ['nullable', 'boolean'],
            'barangay_id' => ['nullable', 'integer', 'exists:barangays,barangay_id'],
            'search' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
