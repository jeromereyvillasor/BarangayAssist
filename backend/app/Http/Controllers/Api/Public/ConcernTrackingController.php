<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\TrackConcernRequest;
use App\Http\Resources\PublicConcernTrackingResource;
use App\Services\Concerns\ConcernTrackingService;
use Illuminate\Http\JsonResponse;

class ConcernTrackingController extends Controller
{
    public function __invoke(TrackConcernRequest $request, ConcernTrackingService $tracking): JsonResponse
    {
        $concern = $tracking->find($request->validated('reference_no'), $request->validated('contact_number'));

        return $this->ok(new PublicConcernTrackingResource($concern));
    }
}
