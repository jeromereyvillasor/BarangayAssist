<?php

namespace App\Http\Controllers\Api\Staff;

use App\Http\Controllers\Controller;
use App\Models\Barangay;
use Illuminate\Http\JsonResponse;

/**
 * Reference data for staff filters. Unlike the public lookups, it includes
 * inactive records, so existing concerns from a deactivated barangay can still
 * be filtered. New public submissions keep using the active-only public list.
 */
class StaffLookupController extends Controller
{
    public function barangays(): JsonResponse
    {
        return $this->ok(Barangay::orderBy('barangay_name')->get(['barangay_id', 'barangay_name', 'status']));
    }
}
