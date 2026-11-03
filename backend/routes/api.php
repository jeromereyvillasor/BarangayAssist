<?php

declare(strict_types=1);

use App\Controllers\HealthController;
use App\Controllers\PublicLookupController;

/** @var App\Core\Router $router */

// System
$router->get('/api/health', [HealthController::class, 'show']);

// Public reference data used by resident submission forms
$router->get('/api/public/barangays', [PublicLookupController::class, 'barangays']);
$router->get('/api/public/categories', [PublicLookupController::class, 'categories']);
