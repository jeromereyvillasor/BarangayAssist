<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\UpdateConcernStatusRequest;
use App\Http\Resources\StaffConcernDetailResource;
use App\Models\Concern;
use App\Services\Concerns\ConcernStatusService;
use Illuminate\Http\JsonResponse;

/**
 * Status updates after assignment (Phase 8): Assigned → In Progress → Resolved,
 * by the current assignee only (ConcernPolicy::updateStatus).
 */
class ConcernStatusController extends Controller
{
    public function __invoke(UpdateConcernStatusRequest $request, Concern $concern, ConcernStatusService $statuses): JsonResponse
    {
        $concern = $statuses->update($concern, $request->user(), $request->validated());

        return $this->ok(new StaffConcernDetailResource($concern->fresh()->load(StaffConcernDetailResource::RELATIONS)));
    }
}
