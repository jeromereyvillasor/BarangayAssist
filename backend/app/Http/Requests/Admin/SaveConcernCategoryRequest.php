<?php

namespace App\Http\Requests\Admin;

use App\Models\ConcernCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** Creates (POST) or updates (PATCH) a concern category. */
class SaveConcernCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $required = $this->route('category') ? 'sometimes' : 'required';

        return [
            'category_name' => [$required, 'string', 'min:2', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'in:active,inactive'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['category_name.required' => 'Enter the category name.'];
    }

    protected function prepareForValidation(): void
    {
        foreach (['category_name', 'description'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
        if ($this->input('description') === '') {
            $this->merge(['description' => null]);
        }
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty() || ! $this->has('category_name')) {
                return;
            }
            /** @var ConcernCategory|null $category */
            $category = $this->route('category');
            $duplicate = ConcernCategory::whereRaw('LOWER(category_name) = ?', [mb_strtolower($this->input('category_name'))])
                ->when($category, fn ($q) => $q->whereKeyNot($category->category_id))
                ->exists();
            if ($duplicate) {
                $validator->errors()->add('category_name', 'A category with this name already exists.');
            }
        }];
    }
}
