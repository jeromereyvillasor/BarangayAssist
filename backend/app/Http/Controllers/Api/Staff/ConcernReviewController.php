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
     * Configured destinations for this concern's barangay and a category, each
     * with the personnel who may be assigned. Empty when no rule applies (D6).
     */
    public function routingOptions(Request $request, Concern $concern, RoutingConfigurationService $routing): JsonResponse
    {
        Gate::authorize('review', $concern);
        $data = $request->validate(['category_id' => ['required', 'integer']], ['category_id.required' => 'Select a category.']);

        if (! ConcernCategory::whereKey($data['category_id'])->where('status', 'active')->exists()) {
            throw ValidationException::withMessages(['category_id' => 'Select an active category.']);
        }

        // One entry per office; barangay-specific rules come first and win.
        $destinations = $routing->destinationsFor((int) $data['category_id'], $concern->barangay_id)->unique('office_id');

        return $this->ok([
            'category_id' => (int) $data['category_id'],
            'destinations' => $destinations->map(fn (RoutingDestination $rule) => [
                'routing_id' => $rule->routing_id,
                'scope' => $rule->barangay_id === null ? 'all_barangays' : 'barangay',
                'office' => ['office_id' => $rule->office_id, 'office_name' => $rule->office?->office_name, 'barangay_name' => $rule->office?->barangay?->barangay_name],
                'default_personnel_id' => RoutingConfigurationService::usableDefaultPersonnel($rule)['personnel_id'] ?? null,
                'personnel' => $routing->assignablePersonnel($rule->office_id)->map(fn (Personnel $p) => [
                    'personnel_id' => $p->personnel_id,
                    'full_name' => $p->user->full_name,
                    'position' => $p->position,
                ])->values(),
            ])->values(),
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
