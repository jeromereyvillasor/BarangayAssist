<?php

namespace App\Services;

use App\Models\ConcernCategory;
use App\Models\RoutingDestination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reads the configured routing destinations (research Figure 3.11: "Each
 * Concern Category can be mapped to one or more operational groups /
 * personnel").
 *
 * A rule applies to one barangay, or to every barangay when its barangay is
 * empty. Only active rules pointing to an active office are usable; a default
 * personnel entry is offered only while that record and its account are active.
 * Phase 6 uses destinationsFor() to limit AI routing suggestions and the
 * reviewer's choices to configured destinations.
 */
class RoutingConfigurationService
{
    /**
     * Usable destinations for a concern, barangay-specific rules first.
     *
     * @return Collection<int, RoutingDestination>
     */
    public function destinationsFor(int $categoryId, ?int $barangayId): Collection
    {
        return $this->usableRules()
            ->where('category_id', $categoryId)
            ->where(fn (Builder $q) => $q->whereNull('barangay_id')->when($barangayId !== null, fn ($w) => $w->orWhere('barangay_id', $barangayId)))
            ->with(['office.barangay:barangay_id,barangay_name', 'personnel.user:user_id,full_name,account_status', 'barangay:barangay_id,barangay_name,status'])
            ->get()
            ->sortBy(fn (RoutingDestination $rule) => [$rule->barangay_id === null ? 1 : 0, $rule->office?->office_name])
            ->values();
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

    /** Default personnel is usable only while the record and its account are active. */
    public static function usableDefaultPersonnel(RoutingDestination $rule): ?array
    {
        $personnel = $rule->personnel;
        if ($personnel === null || $personnel->status !== 'active' || $personnel->user?->account_status !== 'active') {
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
}
