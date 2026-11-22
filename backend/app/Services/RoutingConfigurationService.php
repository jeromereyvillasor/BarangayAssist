<?php

namespace App\Services;

use App\Models\ConcernCategory;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Reads the configured routing destinations (research Figure 3.11) and is the
 * only place that decides where a concern is routed. AI suggestions, the
 * reviewer's routing options, assignment validation, and the administrator
 * preview all use municipalDestination().
 *
 * Automatic routing (Phase 8, REQUIREMENTS_SPECIFICATION.md RT-1 to RT-8, D2):
 * - Only municipality-wide rules (barangay_id NULL) are used. Legacy
 *   barangay-specific rules are kept for review but never used.
 * - Only municipal offices (offices.barangay_id NULL) can be destinations.
 * - A rule is usable when it, its category, and its office are active.
 * - Exactly one usable rule routes the category; none is ROUTING_MISSING and
 *   more than one is ROUTING_AMBIGUOUS. The resolver never picks one of several.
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
     * Where concerns of this (human-confirmed) category are routed: exactly one
     * usable municipality-wide rule, or ROUTING_MISSING / ROUTING_AMBIGUOUS.
     * One query; the rules come with their office and default personnel.
     */
    public function municipalDestination(int $categoryId): RoutingDecision
    {
        return RoutingDecision::from(
            $this->usableMunicipalRules()
                ->where('category_id', $categoryId)
                ->with(['office:office_id,office_name,barangay_id,status', ...self::PERSONNEL_RELATIONS])
                ->orderBy('routing_id')
                ->get()
        );
    }

    /**
     * Another ACTIVE municipality-wide rule for the category (RT-6: at most one
     * per category, whatever the state of its office), or null. Used by the
     * administrator form; $exceptRoutingId is the rule being edited.
     */
    public static function activeMunicipalRuleFor(int $categoryId, ?int $exceptRoutingId = null): ?RoutingDestination
    {
        return RoutingDestination::query()
            ->with('office:office_id,office_name')
            ->where('category_id', $categoryId)
            ->whereNull('barangay_id')
            ->where('status', 'active')
            ->when($exceptRoutingId !== null, fn (Builder $q) => $q->whereKeyNot($exceptRoutingId))
            ->orderBy('routing_id')
            ->first();
    }

    /** The RT-6 refusal, naming the rule that already routes the category. */
    public static function singleRuleMessage(RoutingDestination $existing): string
    {
        return 'This category already has an active municipality-wide rule (to '.($existing->office?->office_name ?? 'another office')
            .'). Each category can have only one; deactivate that rule first.';
    }

    /**
     * Personnel of an office who may receive an assignment, by name.
     *
     * @return Collection<int, Personnel>
     */
    public function assignablePersonnel(int $officeId): Collection
    {
        return $this->assignablePersonnelQuery()
            ->where('office_id', $officeId)
            ->with('user:user_id,full_name')
            ->get()
            ->sortBy(fn (Personnel $personnel) => mb_strtolower($personnel->user->full_name))
            ->values();
    }

    /** @return Builder<Personnel> */
    private function assignablePersonnelQuery(): Builder
    {
        return Personnel::query()
            ->where('status', 'active')
            ->whereHas('office', fn (Builder $q) => $q->where('status', 'active'))
            ->whereHas('user', fn (Builder $q) => $q
                ->where('account_status', 'active')
                ->whereHas('role', fn (Builder $r) => $r->whereIn('role_key', Role::ASSIGNABLE_ROLES)));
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
     * Routing status per category for administrators: routed (with the office
     * and how many personnel can be assigned there), missing, or ambiguous, and
     * how many legacy barangay-specific rules still exist. A fixed number of
     * queries, whatever the number of categories.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function coverage(): Collection
    {
        $usable = $this->usableMunicipalRules()->with('office:office_id,office_name')->orderBy('routing_id')->get()->groupBy('category_id');
        $legacy = RoutingDestination::whereNotNull('barangay_id')->where('status', 'active')
            ->selectRaw('category_id, COUNT(*) AS n')->groupBy('category_id')->pluck('n', 'category_id');
        $officeIds = $usable->flatten()->pluck('office_id')->unique()->values()->all();
        $assignable = $officeIds === [] ? collect() : $this->assignablePersonnelQuery()->whereIn('office_id', $officeIds)
            ->selectRaw('office_id, COUNT(*) AS n')->groupBy('office_id')->pluck('n', 'office_id');

        return ConcernCategory::orderBy('category_name')->get()->map(function (ConcernCategory $category) use ($usable, $legacy, $assignable) {
            $decision = RoutingDecision::from($category->status === 'active' ? $usable->get($category->category_id, collect()) : collect());

            return [
                'category_id' => $category->category_id,
                'category_name' => $category->category_name,
                'category_status' => $category->status,
                'routing_status' => match ($decision->problem) {
                    RoutingDecision::MISSING => 'missing',
                    RoutingDecision::AMBIGUOUS => 'ambiguous',
                    default => 'routed',
                },
                'offices' => $decision->candidates->map(fn (RoutingDestination $rule) => [
                    'office_id' => $rule->office_id,
                    'office_name' => $rule->office?->office_name,
                ])->values()->all(),
                'assignable_personnel' => $decision->routed() ? (int) ($assignable[$decision->officeId()] ?? 0) : null,
                'legacy_barangay_rules' => (int) ($legacy[$category->category_id] ?? 0),
                // Kept for older clients: usable municipality-wide rules, and whether exactly one routes the category.
                'all_barangay_rules' => $decision->candidates->count(),
                'covered' => $decision->routed(),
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
     * Rules that may route a concern: active and municipality-wide, with an
     * active category and an active MUNICIPAL office. Legacy barangay-specific
     * rules and barangay offices are never usable.
     * RoutingDestinationResource::usable applies the same conditions.
     *
     * @return Builder<RoutingDestination>
     */
    private function usableMunicipalRules(): Builder
    {
        return RoutingDestination::query()
            ->where('status', 'active')
            ->whereNull('barangay_id')
            ->whereHas('office', fn (Builder $q) => $q->where('status', 'active')->whereNull('barangay_id'))
            ->whereHas('category', fn (Builder $q) => $q->where('status', 'active'));
    }
}
