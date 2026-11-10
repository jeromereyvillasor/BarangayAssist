<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListRoutingDestinationsRequest;
use App\Http\Requests\Admin\SaveRoutingDestinationRequest;
use App\Http\Resources\Admin\RoutingDestinationResource;
use App\Models\RoutingDestination;
use App\Services\RoutingConfigurationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Routing destinations: which office (and optional default personnel) receives
 * each concern category, for one barangay or for every barangay. This is
 * configuration only; no concern is routed or assigned here (Phase 6).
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

        $rule = RoutingDestination::create(['status' => 'active', ...$request->validated()]);

        return $this->ok(new RoutingDestinationResource($rule->load(self::RELATIONS)), 201);
    }

    public function update(SaveRoutingDestinationRequest $request, RoutingDestination $routingDestination): JsonResponse
    {
        Gate::authorize('update', $routingDestination);

        $routingDestination->update($request->validated());

        return $this->ok(new RoutingDestinationResource($routingDestination->fresh()->load(self::RELATIONS)));
    }

    /** Which categories have usable routing, and which have none yet. */
    public function coverage(): JsonResponse
    {
        Gate::authorize('viewAny', RoutingDestination::class);

        return $this->ok($this->routing->coverage());
    }

    /** Where a concern with this category and barangay would be routed (read-only check). */
    public function preview(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', RoutingDestination::class);
        $data = $request->validate([
            'category_id' => ['required', 'integer', 'exists:concern_categories,category_id'],
            'barangay_id' => ['nullable', 'integer', 'exists:barangays,barangay_id'],
        ]);

        $destinations = $this->routing->destinationsFor((int) $data['category_id'], isset($data['barangay_id']) ? (int) $data['barangay_id'] : null);

        return $this->ok($destinations->map(fn (RoutingDestination $rule) => [
            'routing_id' => $rule->routing_id,
            'office' => ['office_id' => $rule->office_id, 'office_name' => $rule->office?->office_name, 'barangay_name' => $rule->office?->barangay?->barangay_name],
            'scope' => $rule->barangay_id === null ? 'all_barangays' : 'barangay',
            'default_personnel' => RoutingConfigurationService::usableDefaultPersonnel($rule),
        ])->values());
    }
}
