<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class HealthController extends Controller
{
    /**
     * Reports whether the API and its database connection are reachable.
     * Deliberately reveals no credentials, hostnames, or version strings.
     */
    public function __invoke(): JsonResponse
    {
        try {
            DB::select('SELECT 1');
            $database = 'connected';
        } catch (Throwable) {
            $database = 'unavailable';
        }

        return $this->ok([
            'api' => 'ok',
            'database' => $database,
            'time' => now()->toAtomString(),
        ], $database === 'connected' ? 200 : 503);
    }
}
