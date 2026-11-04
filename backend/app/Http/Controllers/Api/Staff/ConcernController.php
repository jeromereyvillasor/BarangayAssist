<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\ListConcernsRequest;
use App\Http\Resources\StaffConcernDetailResource;
use App\Http\Resources\StaffConcernListResource;
use App\Models\Concern;
use App\Services\ReferenceNumberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Read-only staff access to citizen concerns (Phase 4). Classification,
 * routing, assignment, and status changes are added in later phases.
 */
class ConcernController extends Controller
{
    public function index(ListConcernsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Concern::class);
        $filters = $request->validated();

        $concerns = Concern::query()
            ->visibleTo($request->user())
            ->with(['barangay:barangay_id,barangay_name', 'category:category_id,category_name', 'office:office_id,office_name'])
            ->withCount('attachments')
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['barangay_id'] ?? null, fn ($q, $id) => $q->where('barangay_id', $id))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where('reference_no', 'like', '%'.addcslashes(ReferenceNumberService::normalize($search), '%_\\').'%'))
            ->when($filters['from'] ?? null, fn ($q, $from) => $q->where('submitted_at', '>=', $from.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $to) => $q->where('submitted_at', '<=', $to.' 23:59:59'))
            ->orderByDesc('submitted_at')
            ->orderByDesc('concern_id')
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();

        return $this->ok(StaffConcernListResource::collection($concerns));
    }

    public function show(Concern $concern): JsonResponse
    {
        Gate::authorize('view', $concern);

        $concern->load([
            'barangay:barangay_id,barangay_name',
            'category:category_id,category_name',
            'office:office_id,office_name',
            'attachments',
            'statusHistory.updatedBy:user_id,full_name',
        ]);

        return $this->ok(new StaffConcernDetailResource($concern));
    }
}
