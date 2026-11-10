<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminListRequest;
use App\Http\Requests\Admin\SaveBarangayRequest;
use App\Models\Barangay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Barangay records (the seeded 36 are subject to LGU confirmation).
 * Deactivating a barangay removes it from the public forms and from new
 * configuration links; existing records keep it.
 */
class BarangayController extends Controller
{
    public function index(AdminListRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Barangay::class);

        $barangays = $this->withCounts(Barangay::query())
            ->when($request->validated('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->searchPattern(), fn ($q, $pattern) => $q->where('barangay_name', 'like', $pattern))
            ->orderBy('barangay_name')
            ->get();

        return $this->ok($barangays->map(fn ($b) => $this->present($b)));
    }

    public function store(SaveBarangayRequest $request): JsonResponse
    {
        Gate::authorize('create', Barangay::class);

        $barangay = Barangay::create(['status' => 'active', ...$request->validated()]);

        return $this->ok($this->present($this->withCounts(Barangay::whereKey($barangay->barangay_id))->sole()), 201);
    }

    public function update(SaveBarangayRequest $request, Barangay $barangay): JsonResponse
    {
        Gate::authorize('update', $barangay);

        $barangay->update($request->validated());

        return $this->ok($this->present($this->withCounts(Barangay::whereKey($barangay->barangay_id))->sole()));
    }

    /** @param Builder<Barangay> $query */
    private function withCounts(Builder $query): Builder
    {
        return $query->withCount([
            'offices as office_count',
            'concerns as concern_count',
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Barangay $barangay): array
    {
        return [
            'barangay_id' => $barangay->barangay_id,
            'barangay_name' => $barangay->barangay_name,
            'status' => $barangay->status,
            'office_count' => (int) $barangay->office_count,
            'concern_count' => (int) $barangay->concern_count,
            'updated_at' => $barangay->updated_at?->toAtomString(),
        ];
    }
}
