<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

class HealthController extends Controller
{
    /**
     * Reports whether the API and its database connection are reachable.
     * Deliberately reveals no credentials, hostnames, or version strings.
     *
     * When the database cannot be reached, the answer is the standard failure
     * envelope with HTTP 503, so "success" always matches the HTTP status.
     */
    public function __invoke(): JsonResponse
    {
        try {
            DB::select('SELECT 1');
        } catch (Throwable) {
            throw new ServiceUnavailableHttpException(null, 'The database is unavailable.');
        }

        return $this->ok([
            'api' => 'ok',
            'database' => 'connected',
            'time' => now()->toAtomString(),
        ]);
    }
}
