<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BarangayResource;
use App\Http\Resources\ConcernCategoryResource;
use App\Models\Barangay;
use App\Models\ConcernCategory;
use Illuminate\Http\JsonResponse;

/** Active configuration records needed by the public resident forms. */
class PublicLookupController extends Controller
{
    public function barangays(): JsonResponse
    {
        return $this->ok(BarangayResource::collection(
            Barangay::active()->orderBy('barangay_name')->get()
        ));
    }

    public function categories(): JsonResponse
    {
        return $this->ok(ConcernCategoryResource::collection(
            ConcernCategory::active()->orderBy('category_name')->get()
        ));
    }
}
