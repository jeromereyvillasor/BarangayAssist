<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListOfficesRequest;
use App\Http\Requests\Admin\SaveOfficeRequest;
use App\Http\Resources\Admin\OfficeResource;
use App\Models\Office;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Barangay offices and municipal offices or operational groups (research:
 * "barangay office, operational group"). Offices are never deleted.
 */
class OfficeController extends Controller
{
    public function index(ListOfficesRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Office::class);

        $barangay = $request->validated('barangay');
        $offices = Office::query()
            ->with('barangay:barangay_id,barangay_name')
            ->withCount([
                'personnel as active_personnel_count' => fn (Builder $q) => $q->where('status', 'active'),
                'routingDestinations as active_routing_count' => fn (Builder $q) => $q->where('status', 'active'),
            ])
            ->when($request->validated('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($barangay === 'municipal', fn ($q) => $q->whereNull('barangay_id'))
            ->when(is_numeric($barangay), fn ($q) => $q->where('barangay_id', (int) $barangay))
            ->when($request->searchPattern(), fn ($q, $pattern) => $q->where('office_name', 'like', $pattern))
            // ?sort= (allow-listed) or the default: by name, then ID so equal names page stably.
            ->tap(fn ($q) => $request->applySort($q, 'office_id', fn ($d) => $d->orderBy('office_name')->orderBy('office_id')))
            ->paginate($request->perPage())
            ->withQueryString();

        return $this->ok(OfficeResource::collection($offices));
    }

    public function store(SaveOfficeRequest $request): JsonResponse
    {
        Gate::authorize('create', Office::class);

        $office = Office::create([
            'status' => 'active',
            ...$request->safe()->only(['office_name', 'barangay_id', 'description', 'status']),
        ]);

        return $this->ok(new OfficeResource($this->withCounts($office)), 201);
    }

    public function update(SaveOfficeRequest $request, Office $office): JsonResponse
    {
        Gate::authorize('update', $office);

        $office->update($request->safe()->only(['office_name', 'barangay_id', 'description', 'status']));

        return $this->ok(new OfficeResource($this->withCounts($office)));
    }

    private function withCounts(Office $office): Office
    {
        return $office->load('barangay:barangay_id,barangay_name')->loadCount([
            'personnel as active_personnel_count' => fn (Builder $q) => $q->where('status', 'active'),
            'routingDestinations as active_routing_count' => fn (Builder $q) => $q->where('status', 'active'),
        ]);
    }
}
