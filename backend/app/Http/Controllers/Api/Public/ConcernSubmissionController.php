<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Http\Requests\Concerns\StoreConcernRequest;
use App\Services\Concerns\ConcernSubmissionService;
use Illuminate\Http\JsonResponse;

class ConcernSubmissionController extends Controller
{
    /**
     * Returns only what the resident needs to track the concern; no
     * personal information is echoed back.
     */
    public function __invoke(StoreConcernRequest $request, ConcernSubmissionService $service): JsonResponse
    {
        $concern = $service->submit($request->safe()->except('photo'), $request->file('photo'));

        return $this->ok([
            'reference_no' => $concern->reference_no,
            'status' => $concern->status,
            'submitted_at' => $concern->submitted_at?->toAtomString(),
        ], 201);
    }
}
