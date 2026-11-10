<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;

abstract class Controller
{
    /**
     * Successful response in the shared API envelope: { "success": true, "data": ... }.
     * API resources keep their own "data" wrapper (and pagination "meta" when present).
     */
    protected function ok(mixed $data, int $status = 200): JsonResponse
    {
        if ($data instanceof JsonResource) {
            return $data->additional(['success' => true])->response()->setStatusCode($status);
        }

        return response()->json(['success' => true, 'data' => $data], $status);
    }
}
