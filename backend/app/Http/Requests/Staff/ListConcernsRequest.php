<?php

namespace App\Http\Requests\Staff;

use App\Http\Requests\AcceptsSortParameter;
use App\Models\Concern;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ListConcernsRequest extends FormRequest
{
    use AcceptsSortParameter, NormalizesBooleanQuery;

    /**
     * Submission-date filters: the preferred name, then the older name it replaces.
     * The older names (from, to) remain accepted as aliases.
     */
    private const DATE_ALIASES = ['date_from' => 'from', 'date_to' => 'to'];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->normalizeBooleanQuery(['awaiting_review']);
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
            // Submission date (submitted_at), inclusive. date_from/date_to are preferred.
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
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
            'status' => ['status', Concern::STATUSES],
            'reference_no' => 'reference_no',
        ];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            // A preferred name and its alias may both be sent only with the same value.
            foreach (self::DATE_ALIASES as $preferred => $alias) {
                $a = $this->input($preferred);
                $b = $this->input($alias);
                if ($a !== null && $b !== null && $a !== $b) {
                    $validator->errors()->add($preferred, "Send either {$preferred} or {$alias}, or the same date in both.");
                }
            }
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            [$from, $to] = $this->submittedBetween();
            if ($from !== null && $to !== null && $to < $from) {
                // Report the error under the name the client used for the end date.
                $key = $this->input('date_to') !== null ? 'date_to' : 'to';
                $validator->errors()->add($key, 'The end date must be on or after the start date.');
            }
        }];
    }

    /**
     * The submission-date range from either name, as Y-m-d strings (inclusive).
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function submittedBetween(): array
    {
        return [
            $this->input('date_from') ?? $this->input('from'),
            $this->input('date_to') ?? $this->input('to'),
        ];
    }
}
