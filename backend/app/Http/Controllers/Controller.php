<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

abstract class Controller
{
    /**
     * Successful response in the shared API envelope: { "success": true, "data": ... }.
     * API resources keep their own "data" wrapper (and pagination "links" and "meta" when present).
     *
     * Only 2xx statuses are accepted. Failures are never built here: throw an exception
     * (for example ConflictHttpException) and bootstrap/app.php renders the failure
     * envelope { "success": false, "message": ... }. This keeps "success" in step with
     * the HTTP status, which the frontend relies on.
     */
    protected function ok(mixed $data, int $status = 200): JsonResponse
    {
        if ($status < 200 || $status > 299) {
            throw new LogicException("ok() only sends 2xx responses; got {$status}. Throw an HTTP exception for failures.");
        }

        if ($data instanceof JsonResource) {
            return $data->additional(['success' => true])->response()->setStatusCode($status);
        }

        return response()->json(['success' => true, 'data' => $data], $status);
    }
}
