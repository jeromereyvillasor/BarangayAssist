<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminListRequest;
use App\Http\Requests\Admin\SaveConcernCategoryRequest;
use App\Models\ConcernCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Concern categories. The seeded five come from research Figure 3.11 and are
 * subject to LGU confirmation. Deactivating a category removes it from future
 * routing and classification choices; existing concerns keep it.
 */
class ConcernCategoryController extends Controller
{
    public function index(AdminListRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', ConcernCategory::class);

        $categories = $this->withCounts(ConcernCategory::query())
            ->when($request->validated('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->searchPattern(), fn ($q, $pattern) => $q->where('category_name', 'like', $pattern))
            ->orderBy('category_name')
            ->get();

        return $this->ok($categories->map(fn ($c) => $this->present($c)));
    }

    public function store(SaveConcernCategoryRequest $request): JsonResponse
    {
        Gate::authorize('create', ConcernCategory::class);

        $category = ConcernCategory::create(['status' => 'active', ...$request->validated()]);

        return $this->ok($this->present($this->withCounts(ConcernCategory::whereKey($category->category_id))->sole()), 201);
    }

    public function update(SaveConcernCategoryRequest $request, ConcernCategory $category): JsonResponse
    {
        Gate::authorize('update', $category);

        $category->update($request->validated());

        return $this->ok($this->present($this->withCounts(ConcernCategory::whereKey($category->category_id))->sole()));
    }

    /** @param Builder<ConcernCategory> $query */
    private function withCounts(Builder $query): Builder
    {
        return $query->withCount([
            'routingDestinations as active_routing_count' => fn (Builder $q) => $q->where('status', 'active'),
            'concerns as concern_count',
        ]);
    }

    /** @return array<string, mixed> */
    private function present(ConcernCategory $category): array
    {
        return [
            'category_id' => $category->category_id,
            'category_name' => $category->category_name,
            'description' => $category->description,
            'status' => $category->status,
            'active_routing_count' => (int) $category->active_routing_count,
            'concern_count' => (int) $category->concern_count,
            'updated_at' => $category->updated_at?->toAtomString(),
        ];
    }
}
