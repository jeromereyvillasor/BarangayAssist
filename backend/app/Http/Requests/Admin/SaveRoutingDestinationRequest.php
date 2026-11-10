<?php

namespace App\Http\Requests\Admin;

use App\Models\Barangay;
use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\RoutingDestination;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Creates (POST) or updates (PATCH) a routing destination: concern category
 * -> office, for one barangay or for every barangay (empty barangay), with
 * optional default personnel from that office.
 */
class SaveRoutingDestinationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    private function rule(): ?RoutingDestination
    {
        return $this->route('routingDestination');
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        $required = $this->rule() ? 'sometimes' : 'required';

        return [
            'category_id' => [$required, 'integer', 'exists:concern_categories,category_id'],
            'office_id' => [$required, 'integer', 'exists:offices,office_id'],
            'barangay_id' => ['sometimes', 'nullable', 'integer', 'exists:barangays,barangay_id'],
            'personnel_id' => ['sometimes', 'nullable', 'integer', 'exists:personnel,personnel_id'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'in:active,inactive'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'category_id.required' => 'Select a concern category.',
            'office_id.required' => 'Select the office that receives these concerns.',
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('notes'))) {
            $notes = trim($this->input('notes'));
            $this->merge(['notes' => $notes === '' ? null : $notes]);
        }
    }

    /** The value after this request: the submitted one, or the existing one. */
    private function resolved(string $field): mixed
    {
        return $this->has($field) ? $this->input($field) : $this->rule()?->{$field};
    }

    private function changed(string $field): bool
    {
        return $this->rule() === null || ($this->has($field) && (string) $this->input($field) !== (string) $this->rule()->{$field});
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $categoryId = $this->resolved('category_id');
            $officeId = $this->resolved('office_id');
            $barangayId = $this->resolved('barangay_id');
            $personnelId = $this->resolved('personnel_id');
            $office = Office::find($officeId);

            // New or changed links must point to active records.
            if ($this->changed('category_id') && ConcernCategory::whereKey($categoryId)->value('status') !== 'active') {
                $validator->errors()->add('category_id', 'The selected concern category is inactive.');
            }
            if ($this->changed('office_id') && $office?->status !== 'active') {
                $validator->errors()->add('office_id', 'The selected office is inactive.');
            }
            if ($barangayId !== null && $this->changed('barangay_id') && Barangay::whereKey($barangayId)->value('status') !== 'active') {
                $validator->errors()->add('barangay_id', 'The selected barangay is inactive.');
            }

            // A barangay office only receives concerns from its own barangay.
            if ($office?->barangay_id !== null && (int) $barangayId !== (int) $office->barangay_id) {
                $validator->errors()->add('barangay_id', 'A barangay office can only receive concerns from its own barangay. Select that barangay, or choose a municipal office.');
            }

            // Default personnel must work in the selected office and be usable.
            if ($personnelId !== null && ($this->changed('personnel_id') || $this->changed('office_id'))) {
                $personnel = Personnel::with('user')->find($personnelId);
                if ((int) $personnel?->office_id !== (int) $officeId) {
                    $validator->errors()->add('personnel_id', 'The default personnel must belong to the selected office.');
                } elseif ($personnel->status !== 'active' || ! $personnel->user?->isActive()) {
                    $validator->errors()->add('personnel_id', 'The selected personnel record or account is inactive.');
                }
            }

            // One rule per category, office, and barangay scope. MySQL's unique index does
            // not cover the "every barangay" case (NULL), so it is enforced here.
            $duplicate = RoutingDestination::query()
                ->where('category_id', $categoryId)
                ->where('office_id', $officeId)
                ->when($barangayId === null, fn ($q) => $q->whereNull('barangay_id'), fn ($q) => $q->where('barangay_id', $barangayId))
                ->when($this->rule(), fn ($q) => $q->whereKeyNot($this->rule()->routing_id))
                ->exists();
            if ($duplicate) {
                $validator->errors()->add('office_id', $barangayId === null
                    ? 'This category is already routed to this office for every barangay.'
                    : 'This category is already routed to this office for the selected barangay.');
            }
        }];
    }
}
