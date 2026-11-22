<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Http\Requests\Staff\ReviewConcernRequest;
use App\Http\Resources\StaffConcernDetailResource;
use App\Jobs\ClassifyConcern;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\Personnel;
use App\Models\RoutingDestination;
use App\Services\Concerns\ConcernClassificationService;
use App\Services\Concerns\ConcernReviewService;
use App\Services\RoutingConfigurationService;
use App\Services\RoutingDecision;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Human review of AI-assisted classification and routing (Phase 6), for
 * Administrators and Authorized Personnel. The AI never calls these actions.
 */
class ConcernReviewController extends Controller
{
    /**
     * Where a concern of this category would be routed (the same municipal resolver
     * the review uses), with the personnel of that office who may be assigned.
     * - routing.status: routed, missing, or ambiguous; with a problem, the code and
     *   a staff explanation, and no destination (assignment is blocked).
     * - destinations: the routed office only (0 or 1 entries; the list shape is kept
     *   for older clients). The reviewer never chooses another office.
     */
    public function routingOptions(Request $request, Concern $concern, RoutingConfigurationService $routing): JsonResponse
    {
        Gate::authorize('review', $concern);
        $data = $request->validate(['category_id' => ['required', 'integer']], ['category_id.required' => 'Select a category.']);

        $category = ConcernCategory::whereKey($data['category_id'])->where('status', 'active')->first();
        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => 'Select an active category.']);
        }

        $decision = $routing->municipalDestination($category->category_id);
        $rule = $decision->rule;

        return $this->ok([
            'category_id' => $category->category_id,
            'routing' => [
                'status' => match ($decision->problem) {
                    RoutingDecision::MISSING => 'missing',
                    RoutingDecision::AMBIGUOUS => 'ambiguous',
                    default => 'routed',
                },
                'problem' => $decision->problem,
                'message' => $decision->problemMessage($category->category_name),
                'office' => $rule === null ? null : ['office_id' => $rule->office_id, 'office_name' => $rule->office?->office_name],
                'candidates' => $decision->candidates->map(fn (RoutingDestination $r) => ['office_id' => $r->office_id, 'office_name' => $r->office?->office_name])->values(),
            ],
            'destinations' => $rule === null ? [] : [[
                'routing_id' => $rule->routing_id,
                'scope' => 'all_barangays',
                'office' => ['office_id' => $rule->office_id, 'office_name' => $rule->office?->office_name, 'barangay_name' => null],
                'default_personnel_id' => RoutingConfigurationService::usableDefaultPersonnel($rule)['personnel_id'] ?? null,
                'personnel' => $routing->assignablePersonnel($rule->office_id)->map(fn (Personnel $p) => [
                    'personnel_id' => $p->personnel_id,
                    'full_name' => $p->user->full_name,
                    'position' => $p->position,
                ])->values(),
            ]],
        ]);
    }

    public function review(ReviewConcernRequest $request, Concern $concern, ConcernReviewService $reviews): JsonResponse
    {
        $concern = $reviews->review($concern, $request->user(), $request->validated());

        return $this->ok(new StaffConcernDetailResource($concern->fresh()->load(StaffConcernDetailResource::RELATIONS)));
    }

    /** Queues another AI analysis for a concern that has not been classified yet. */
    public function requestAnalysis(Concern $concern, ConcernClassificationService $classification): JsonResponse
    {
        Gate::authorize('requestAnalysis', $concern);

        if (! $classification->classifierAvailable()) {
            throw new ConflictHttpException('The AI service is not configured. Classify this concern manually.');
        }
        $blocker = $classification->analysisBlocker($concern);
        if ($blocker !== null) {
            throw new ConflictHttpException($blocker);
        }

        ClassifyConcern::dispatch($concern->concern_id);

        return $this->ok(['queued' => true], 202);
    }
}
