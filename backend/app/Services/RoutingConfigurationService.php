<?php

namespace App\Services;

use App\Models\ConcernCategory;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reads the configured routing destinations (research Figure 3.11: "Each
 * Concern Category can be mapped to one or more operational groups /
 * personnel"). It is the only source of routing rules: AI suggestions and
 * reviewer choices are limited to what it returns.
 *
 * A rule applies to one barangay, or to every barangay when its barangay is
 * empty. Only active rules pointing to an active office are usable.
 *
 * Personnel may receive an assignment only when all of these hold (the
 * deactivation of an office or account does not cascade to its personnel):
 * the personnel record, its office, and its account are active, the account
 * has an assignable role (Role::ASSIGNABLE_ROLES), and the record belongs to
 * the destination office.
 */
class RoutingConfigurationService
{
    /** Relations needed to check a rule's default personnel without extra queries. */
    public const PERSONNEL_RELATIONS = [
        'personnel.user:user_id,full_name,account_status,role_id',
        'personnel.user.role:role_id,role_key',
        'personnel.office:office_id,status',
    ];

    /**
     * Usable destinations for a concern, barangay-specific rules first.
     *
     * @return Collection<int, RoutingDestination>
     */
    public function destinationsFor(int $categoryId, ?int $barangayId): Collection
    {
        return $this->scopedTo($this->usableRules()->where('category_id', $categoryId), $barangayId)
            ->with(['office.barangay:barangay_id,barangay_name', 'barangay:barangay_id,barangay_name,status', ...self::PERSONNEL_RELATIONS])
            ->get()
            ->sortBy(fn (RoutingDestination $rule) => [$rule->barangay_id === null ? 1 : 0, $rule->office?->office_name])
            ->values();
    }

    /** Whether the office is a usable destination for this category and barangay. */
    public function isUsableDestination(int $categoryId, ?int $barangayId, int $officeId): bool
    {
        return $this->scopedTo($this->usableRules()->where('category_id', $categoryId)->where('office_id', $officeId), $barangayId)->exists();
    }

    /**
     * Personnel of an office who may receive an assignment, by name.
     *
     * @return Collection<int, Personnel>
     */
    public function assignablePersonnel(int $officeId): Collection
    {
        return Personnel::query()
            ->where('office_id', $officeId)
            ->where('status', 'active')
            ->whereHas('office', fn (Builder $q) => $q->where('status', 'active'))
            ->whereHas('user', fn (Builder $q) => $q
                ->where('account_status', 'active')
                ->whereHas('role', fn (Builder $r) => $r->whereIn('role_key', Role::ASSIGNABLE_ROLES)))
            ->with('user:user_id,full_name')
            ->get()
            ->sortBy(fn (Personnel $personnel) => mb_strtolower($personnel->user->full_name))
            ->values();
    }

    /**
     * Why the personnel cannot receive an assignment to the office, or null
     * when they can. Used for clear validation messages.
     */
    public static function assignmentProblem(?Personnel $personnel, int $officeId): ?string
    {
        return match (true) {
            $personnel === null => 'Select personnel from the list.',
            (int) $personnel->office_id !== $officeId => 'The selected personnel do not belong to the selected office.',
            $personnel->status !== 'active' => 'The selected personnel record is inactive.',
            $personnel->office?->status !== 'active' => "The selected personnel's office is inactive.",
            $personnel->user?->account_status !== 'active' => "The selected personnel's account is not active.",
            ! $personnel->user->hasRole(...Role::ASSIGNABLE_ROLES) => 'Only personnel with an Authorized Personnel or Assigned Personnel account can be assigned.',
            default => null,
        };
    }

    /**
     * Routing coverage per category, so administrators can see which
     * categories have no usable destination yet.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function coverage(): Collection
    {
        $rules = $this->usableRules()->get(['routing_id', 'category_id', 'barangay_id'])->groupBy('category_id');

        return ConcernCategory::orderBy('category_name')->get()->map(function (ConcernCategory $category) use ($rules) {
            $forCategory = $rules->get($category->category_id, collect());

            return [
                'category_id' => $category->category_id,
                'category_name' => $category->category_name,
                'category_status' => $category->status,
                'all_barangay_rules' => $forCategory->whereNull('barangay_id')->count(),
                'barangay_specific_rules' => $forCategory->whereNotNull('barangay_id')->count(),
                'covered' => $forCategory->isNotEmpty(),
            ];
        });
    }

    /**
     * A rule's default personnel, only while they may receive an assignment to
     * the rule's office (see assignmentProblem()).
     */
    public static function usableDefaultPersonnel(RoutingDestination $rule): ?array
    {
        $personnel = $rule->personnel;
        if ($personnel === null || self::assignmentProblem($personnel, $rule->office_id) !== null) {
            return null;
        }

        return ['personnel_id' => $personnel->personnel_id, 'full_name' => $personnel->user->full_name, 'position' => $personnel->position];
    }

    /**
     * Rules that may be used: active, with an active category and office, and
     * either municipality-wide (no barangay) or scoped to an active barangay.
     * RoutingDestinationResource::usable applies the same conditions.
     *
     * @return Builder<RoutingDestination>
     */
    private function usableRules(): Builder
    {
        return RoutingDestination::query()
            ->where('status', 'active')
            ->whereHas('office', fn (Builder $q) => $q->where('status', 'active'))
            ->whereHas('category', fn (Builder $q) => $q->where('status', 'active'))
            ->where(fn (Builder $q) => $q
                ->whereNull('barangay_id')
                ->orWhereHas('barangay', fn (Builder $b) => $b->where('status', 'active')));
    }

    /**
     * Rules that apply to the barangay: municipality-wide ones and, when a
     * barangay is given, the ones scoped to it.
     *
     * @param  Builder<RoutingDestination>  $query
     * @return Builder<RoutingDestination>
     */
    private function scopedTo(Builder $query, ?int $barangayId): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('barangay_id')->when($barangayId !== null, fn ($w) => $w->orWhere('barangay_id', $barangayId)));
    }
}
