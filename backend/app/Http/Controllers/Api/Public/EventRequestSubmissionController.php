<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\EventRequests\StoreEventRequestRequest;
use App\Services\EventRequests\EventRequestSubmissionService;
use Illuminate\Http\JsonResponse;

class EventRequestSubmissionController extends Controller
{
    /** Returns only what the requester needs to track the request; no personal information is echoed back. */
    public function __invoke(StoreEventRequestRequest $request, EventRequestSubmissionService $service): JsonResponse
    {
        $eventRequest = $service->submit($request->safe()->except('documents'), $request->file('documents', []));

        return $this->ok([
            'reference_no' => $eventRequest->reference_no,
            'status' => $eventRequest->status,
            'submitted_at' => $eventRequest->submitted_at?->toAtomString(),
        ], 201);
    }
}
