<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListRoutingDestinationsRequest;
use App\Http\Requests\Admin\SaveRoutingDestinationRequest;
use App\Http\Resources\Admin\RoutingDestinationResource;
use App\Models\ConcernCategory;
use App\Models\RoutingDestination;
use App\Services\RoutingConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Routing destinations: which municipal office (and optional default personnel)
 * receives each concern category, for every barangay. This is configuration
 * only; concerns are routed when a person confirms their category
 * (ConcernReviewService) and never assigned here. Legacy barangay-specific
 * rules are listed for review but can only be deactivated or annotated.
 */
class RoutingDestinationController extends Controller
{
    private const RELATIONS = [
        'category:category_id,category_name,status',
        'office.barangay:barangay_id,barangay_name',
        'barangay:barangay_id,barangay_name,status',
        ...RoutingConfigurationService::PERSONNEL_RELATIONS,
    ];

    public function __construct(private readonly RoutingConfigurationService $routing) {}

    public function index(ListRoutingDestinationsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', RoutingDestination::class);
        $barangay = $request->validated('barangay');

        $rules = RoutingDestination::query()
            ->with(self::RELATIONS)
            ->when($request->validated('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->when($request->validated('office_id'), fn ($q, $id) => $q->where('office_id', $id))
            ->when($barangay === 'all', fn ($q) => $q->whereNull('barangay_id'))
            ->when($barangay === 'legacy', fn ($q) => $q->whereNotNull('barangay_id'))
            ->when(is_numeric($barangay), fn ($q) => $q->where('barangay_id', (int) $barangay))
            ->when($request->validated('status'), fn ($q, $status) => $q->where('status', $status))
            // Category or office name; grouped so it narrows the other filters (AND).
            ->when($request->searchPattern(), fn ($q, $pattern) => $q->where(fn ($w) => $w
                ->whereHas('category', fn ($c) => $c->where('category_name', 'like', $pattern))
                ->orWhereHas('office', fn ($o) => $o->where('office_name', 'like', $pattern))))
            // ?sort= (allow-listed) or the default: category, all-barangay rules first, then ID.
            ->tap(fn ($q) => $request->applySort($q, 'routing_id', fn ($d) => $d->orderBy('category_id')->orderByRaw('barangay_id IS NULL DESC')->orderBy('routing_id')))
            ->paginate($request->perPage())
            ->withQueryString();

        return $this->ok(RoutingDestinationResource::collection($rules));
    }

    public function store(SaveRoutingDestinationRequest $request): JsonResponse
    {
        Gate::authorize('create', RoutingDestination::class);

        $rule = $this->saveWithSingleRuleCheck($request, null, fn () => RoutingDestination::create(['status' => 'active', ...$request->validated()]));

        return $this->ok(new RoutingDestinationResource($rule->load(self::RELATIONS)), 201);
    }

    public function update(SaveRoutingDestinationRequest $request, RoutingDestination $routingDestination): JsonResponse
    {
        Gate::authorize('update', $routingDestination);

        $this->saveWithSingleRuleCheck($request, $routingDestination, fn () => tap($routingDestination)->update($request->validated()));

        return $this->ok(new RoutingDestinationResource($routingDestination->fresh()->load(self::RELATIONS)));
    }

    /**
     * Saves inside a transaction that locks the category row and repeats the RT-6
     * check (one active municipality-wide rule per category). Two administrators
     * saving rules for the same category at the same moment are serialized, so the
     * second sees the first one's rule and gets the same 422 as the form check.
     */
    private function saveWithSingleRuleCheck(SaveRoutingDestinationRequest $request, ?RoutingDestination $rule, callable $save): RoutingDestination
    {
        return DB::transaction(function () use ($request, $rule, $save) {
            if ($request->needsSingleRuleCheck()) {
                ConcernCategory::whereKey($request->resultingCategoryId())->lockForUpdate()->first();
                $existing = RoutingConfigurationService::activeMunicipalRuleFor($request->resultingCategoryId(), $rule?->routing_id);
                if ($existing !== null) {
                    throw ValidationException::withMessages(['category_id' => RoutingConfigurationService::singleRuleMessage($existing)]);
                }
            }

            return $save();
        });
    }

    /** Which categories have usable routing, and which have none yet. */
    public function coverage(): JsonResponse
    {
        Gate::authorize('viewAny', RoutingDestination::class);

        return $this->ok($this->routing->coverage());
    }

    /**
     * Where a concern of this category would be routed, using the same municipal
     * resolver as the review (read-only check). The list has one entry when the
     * category is routed, none when routing is missing, and several when it is
     * ambiguous (the resolver then routes nowhere).
     *
     * barangay_id is still accepted for older clients but ignored: routing is
     * municipality-wide (Q8).
     */
    public function preview(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', RoutingDestination::class);
        $data = $request->validate([
            'category_id' => ['required', 'integer', 'exists:concern_categories,category_id'],
            'barangay_id' => ['nullable', 'integer', 'exists:barangays,barangay_id'],
        ]);

        $decision = $this->routing->municipalDestination((int) $data['category_id']);

        return $this->ok($decision->candidates->map(fn (RoutingDestination $rule) => [
            'routing_id' => $rule->routing_id,
            'office' => ['office_id' => $rule->office_id, 'office_name' => $rule->office?->office_name, 'barangay_name' => null],
            'scope' => 'all_barangays',
            'default_personnel' => RoutingConfigurationService::usableDefaultPersonnel($rule),
        ])->values());
    }
}
