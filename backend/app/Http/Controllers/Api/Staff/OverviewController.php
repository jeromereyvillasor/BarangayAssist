<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Services\StaffOverviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OverviewController extends Controller
{
    public function __invoke(Request $request, StaffOverviewService $overview): JsonResponse
    {
        return $this->ok($overview->for($request->user()));
    }
}
