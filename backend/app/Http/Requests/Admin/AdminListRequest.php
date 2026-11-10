<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\AcceptsSortParameter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Common filters for configuration list endpoints. */
class AdminListRequest extends FormRequest
{
    use AcceptsSortParameter;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in($this->statusValues())],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            // Only lists that define sortable fields accept `sort` (the paginated ones);
            // on the others it stays an ignored, unknown parameter.
            ...($this->sortable() === [] ? [] : ['sort' => $this->sortRules()]),
            ...$this->filters(),
        ];
    }

    /** Endpoint-specific filters. @return array<string, array<int, mixed>> */
    protected function filters(): array
    {
        return [];
    }

    /**
     * Status values this record type supports. Offices, personnel, routing
     * destinations, categories, and barangays are active or inactive.
     *
     * @return array<int, string>
     */
    protected function statusValues(): array
    {
        return ['active', 'inactive'];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? 25);
    }

    /** The search text with LIKE wildcards escaped. */
    public function searchPattern(): ?string
    {
        $search = trim((string) $this->validated('search'));

        return $search === '' ? null : '%'.addcslashes($search, '%_\\').'%';
    }
}
