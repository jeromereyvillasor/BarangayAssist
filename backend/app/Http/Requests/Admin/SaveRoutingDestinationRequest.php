<?php

namespace App\Http\Requests\Admin;

use App\Models\ConcernCategory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\RoutingDestination;
use App\Services\RoutingConfigurationService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Creates (POST) or updates (PATCH) a routing destination: concern category
 * -> municipal office, for every barangay, with optional default personnel from
 * that office.
 *
 * Automatic routing (Phase 8):
 * - RT-3: new rules and changed rules are municipality-wide; a barangay scope is refused.
 * - D2: only municipal offices can be destinations; barangay offices are refused.
 * - RT-6: at most one ACTIVE municipality-wide rule per category. The controller
 *   repeats this check under a lock on the category row, so two administrators
 *   saving at the same moment cannot both succeed.
 * - RT-5: a legacy barangay-specific rule can only be deactivated or have its
 *   notes edited. It cannot be reactivated, moved to another scope, category,
 *   office, or default personnel, and it is never used for routing.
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

    public const BARANGAY_SCOPE_REFUSED = 'Routing rules apply to every barangay. Barangay-specific rules are no longer accepted; leave the barangay empty.';

    public const MUNICIPAL_OFFICE_ONLY = 'Only municipal offices can receive routed concerns. Choose a municipal office; barangay offices are not routing destinations.';

    public const LEGACY_RULE_LOCKED = 'This is a legacy barangay-specific rule. It is not used for routing, and it can only be deactivated or have its notes edited.';

    public const LEGACY_RULE_NOT_REACTIVATED = 'A legacy barangay-specific rule cannot be reactivated. Create a municipality-wide rule instead.';

    /** The status after this request (new rules start active). */
    public function resultingStatus(): string
    {
        return (string) ($this->input('status') ?? $this->rule()?->status ?? 'active');
    }

    /** Whether this request leaves an active municipality-wide rule whose category must be unique (RT-6). */
    public function needsSingleRuleCheck(): bool
    {
        $rule = $this->rule();

        return $this->resultingStatus() === 'active'
            && ($rule === null || $rule->barangay_id === null)
            && ($rule === null || $rule->status !== 'active' || $this->changed('category_id'));
    }

    public function resultingCategoryId(): int
    {
        return (int) $this->resolved('category_id');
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

            // RT-5: legacy barangay-specific rules are only ever deactivated or annotated.
            $rule = $this->rule();
            if ($rule !== null && $rule->barangay_id !== null) {
                foreach (['category_id', 'office_id', 'barangay_id', 'personnel_id'] as $field) {
                    if ($this->changed($field)) {
                        $validator->errors()->add($field, self::LEGACY_RULE_LOCKED);
                    }
                }
                if ($this->resultingStatus() === 'active' && $rule->status !== 'active') {
                    $validator->errors()->add('status', self::LEGACY_RULE_NOT_REACTIVATED);
                }

                return;
            }

            $categoryId = $this->resolved('category_id');
            $officeId = $this->resolved('office_id');
            $barangayId = $this->resolved('barangay_id');
            $personnelId = $this->resolved('personnel_id');
            $office = Office::find($officeId);

            // RT-3: every new or changed rule is municipality-wide.
            if ($barangayId !== null) {
                $validator->errors()->add('barangay_id', self::BARANGAY_SCOPE_REFUSED);
            }

            // New or changed links must point to active records.
            if ($this->changed('category_id') && ConcernCategory::whereKey($categoryId)->value('status') !== 'active') {
                $validator->errors()->add('category_id', 'The selected concern category is inactive.');
            }
            if ($this->changed('office_id') && $office?->status !== 'active') {
                $validator->errors()->add('office_id', 'The selected office is inactive.');
            }

            // D2: only municipal offices are destinations (also when an old rule is reactivated).
            if ($office?->barangay_id !== null && ($this->changed('office_id') || $this->resultingStatus() === 'active')) {
                $validator->errors()->add('office_id', self::MUNICIPAL_OFFICE_ONLY);
            }

            // RT-6: one active municipality-wide rule per category.
            if ($this->needsSingleRuleCheck()) {
                $existing = RoutingConfigurationService::activeMunicipalRuleFor((int) $categoryId, $rule?->routing_id);
                if ($existing !== null) {
                    $validator->errors()->add('category_id', RoutingConfigurationService::singleRuleMessage($existing));
                }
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

            // One rule per category and office (active or not). MySQL's unique index does
            // not cover the "every barangay" case (NULL), so it is enforced here.
            $duplicate = $barangayId === null && RoutingDestination::query()
                ->where('category_id', $categoryId)
                ->where('office_id', $officeId)
                ->whereNull('barangay_id')
                ->when($rule, fn ($q) => $q->whereKeyNot($rule->routing_id))
                ->exists();
            if ($duplicate) {
                $validator->errors()->add('office_id', 'This category already has a rule for this office. Edit or reactivate that rule instead.');
            }
        }];
    }
}
