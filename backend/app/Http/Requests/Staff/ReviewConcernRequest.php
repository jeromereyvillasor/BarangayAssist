<?php

namespace App\Http\Requests\Staff;

use App\Models\Concern;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The reviewer's decision on a concern (Phase 6):
 * - category only: confirms the classification; or
 * - category, office, and personnel together: also makes the initial assignment.
 *
 * ai_id is the AI suggestion the reviewer saw (null when there was none), so a
 * newer suggestion cannot be confirmed by mistake. Checks that depend on the
 * current records (active category, usable destination, assignable personnel,
 * remarks when the decision differs) run in ConcernReviewService under a row lock.
 */
class ReviewConcernRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Concern $concern */
        $concern = $this->route('concern');

        return $this->user()->can('review', $concern);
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
            'ai_id' => ['present', 'nullable', 'integer'],
            'category_id' => ['required', 'integer'],
            'office_id' => ['nullable', 'integer', 'required_with:personnel_id'],
            'personnel_id' => ['nullable', 'integer', 'required_with:office_id'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'ai_id.present' => 'Reload the concern and try again.',
            'category_id.required' => 'Select a category.',
            'office_id.required_with' => 'Select the office for the assignment.',
            'personnel_id.required_with' => 'Select the personnel to assign.',
            'remarks.max' => 'Keep the remarks under 500 characters.',
        ];
    }
}
