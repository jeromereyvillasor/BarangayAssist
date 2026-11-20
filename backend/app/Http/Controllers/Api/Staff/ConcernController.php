<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\ListConcernsRequest;
use App\Http\Resources\StaffConcernDetailResource;
use App\Http\Resources\StaffConcernListResource;
use App\Models\Concern;
use App\Services\Concerns\ConcernClassificationService;
use App\Services\ReferenceNumberService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Staff access to citizen concerns (Phase 4). Review, classification, and
 * initial assignment are in ConcernReviewController (Phase 6); status updates
 * after assignment are in ConcernStatusController (Phase 8).
 */
class ConcernController extends Controller
{
    public function index(ListConcernsRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Concern::class);
        $filters = $request->validated();
        [$from, $to] = $request->submittedBetween();

        $concerns = Concern::query()
            ->visibleTo($request->user())
            ->with([
                'barangay:barangay_id,barangay_name',
                'category:category_id,category_name',
                'office:office_id,office_name',
                'latestAiClassification.suggestedCategory:category_id,category_name',
            ])
            ->withCount('attachments')
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['awaiting_review'] ?? false, fn ($q) => $q->whereIn('status', ConcernClassificationService::ANALYSABLE_STATUSES))
            ->when($filters['barangay_id'] ?? null, fn ($q, $id) => $q->where('barangay_id', $id))
            ->when($filters['search'] ?? null, fn ($q, $search) => $q->where('reference_no', 'like', '%'.addcslashes(ReferenceNumberService::normalize($search), '%_\\').'%'))
            // Inclusive submission-date range (date_from/date_to, or the older from/to).
            ->when($from, fn ($q) => $q->where('submitted_at', '>=', $from.' 00:00:00'))
            ->when($to, fn ($q) => $q->where('submitted_at', '<=', $to.' 23:59:59'))
            // ?sort= (allow-listed) or the default: newest submission first.
            ->tap(fn ($q) => $request->applySort($q, 'concern_id', fn ($d) => $d->orderByDesc('submitted_at')->orderByDesc('concern_id')))
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();

        return $this->ok(StaffConcernListResource::collection($concerns));
    }

    public function show(Concern $concern): JsonResponse
    {
        Gate::authorize('view', $concern);

        return $this->ok(new StaffConcernDetailResource($concern->load(StaffConcernDetailResource::RELATIONS)));
    }
}
