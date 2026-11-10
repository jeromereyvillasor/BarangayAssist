<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListPersonnelRequest;
use App\Http\Requests\Admin\SavePersonnelRequest;
use App\Http\Resources\Admin\PersonnelResource;
use App\Models\Personnel;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** Personnel records: staff accounts linked to offices. Never deleted. */
class PersonnelController extends Controller
{
    private const RELATIONS = ['user.role', 'office.barangay:barangay_id,barangay_name'];

    public function index(ListPersonnelRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Personnel::class);

        $personnel = Personnel::query()
            ->with(self::RELATIONS)
            ->when($request->validated('office_id'), fn ($q, $id) => $q->where('office_id', $id))
            ->when($request->validated('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->searchPattern(), fn ($q, $pattern) => $q->where(fn ($w) => $w
                ->where('position', 'like', $pattern)
                ->orWhereHas('user', fn ($u) => $u->where('full_name', 'like', $pattern)->orWhere('email', 'like', $pattern))))
            ->tap(fn ($q) => $request->applySort($q, 'personnel_id', fn ($d) => $d->orderBy('personnel_id')))
            ->paginate($request->perPage())
            ->withQueryString();

        return $this->ok(PersonnelResource::collection($personnel));
    }

    public function store(SavePersonnelRequest $request): JsonResponse
    {
        Gate::authorize('create', Personnel::class);

        $personnel = Personnel::create(['status' => 'active', ...$request->validated()]);

        return $this->ok(new PersonnelResource($personnel->load(self::RELATIONS)), 201);
    }

    public function update(SavePersonnelRequest $request, Personnel $personnel): JsonResponse
    {
        Gate::authorize('update', $personnel);

        $personnel->update($request->safe()->only(['position', 'status']));

        return $this->ok(new PersonnelResource($personnel->load(self::RELATIONS)));
    }
}
