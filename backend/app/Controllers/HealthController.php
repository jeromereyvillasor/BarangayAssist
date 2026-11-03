<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config\Database;
use App\Core\Request;
use App\Core\Response;
use Throwable;

final class HealthController
{
    /**
     * Reports whether the API and its database connection are reachable.
     * Deliberately reveals no credentials, hostnames, or version strings.
     */
    public function show(Request $request): never
    {
        $database = 'unavailable';
        try {
            Database::connection()->query('SELECT 1')->fetchColumn();
            $database = 'connected';
        } catch (Throwable) {
            // Detail is intentionally withheld from the client.
        }

        Response::json([
            'api'      => 'ok',
            'database' => $database,
            'time'     => date(DATE_ATOM),
        ], $database === 'connected' ? 200 : 503);
    }
}
