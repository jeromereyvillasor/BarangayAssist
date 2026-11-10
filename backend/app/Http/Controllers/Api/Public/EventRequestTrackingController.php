<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\EventRequests\ResubmitEventRequestRequest;
use App\Http\Requests\EventRequests\TrackEventRequestRequest;
use App\Http\Resources\PublicEventRequestResource;
use App\Services\EventRequests\EventRequestResubmissionService;
use App\Services\EventRequests\EventRequestTrackingService;
use Illuminate\Http\JsonResponse;

/** Requester tracking and updates, both verified by reference number plus mobile number. */
class EventRequestTrackingController extends Controller
{
    public function track(TrackEventRequestRequest $request, EventRequestTrackingService $tracking): JsonResponse
    {
        return $this->ok(new PublicEventRequestResource(
            $tracking->find($request->validated('reference_no'), $request->validated('contact_number'))
        ));
    }

    public function resubmit(ResubmitEventRequestRequest $request, EventRequestTrackingService $tracking, EventRequestResubmissionService $resubmission): JsonResponse
    {
        $verified = $tracking->verify($request->validated('reference_no'), $request->validated('contact_number'));
        $data = $request->safe()->except(['reference_no', 'contact_number', 'documents']);

        $updated = $resubmission->resubmit($verified, $data, $request->file('documents', []));

        return $this->ok(new PublicEventRequestResource($updated->load(EventRequestTrackingService::PUBLIC_RELATIONS)));
    }
}
