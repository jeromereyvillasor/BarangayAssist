<?php

use App\Http\Controllers\SpaController;
use Illuminate\Support\Facades\Route;

/*
 * The React application (single origin with the API). "/" and every browser route
 * serve the built frontend/dist/index.html from backend/public; without a build,
 * "/" shows the Laravel welcome page.
 *
 * The fallback never answers API, Sanctum, health, storage, or asset paths, or any
 * path ending in a file extension: those keep Laravel's normal 404 (JSON for /api),
 * and unknown non-GET API requests stay 404 instead of 405.
 */
Route::get('/', SpaController::class);

Route::fallback(SpaController::class)
    ->where('fallbackPlaceholder', '(?!(?:api|sanctum|storage|assets|build)(?:/|$)|up$)(?!.*\.[A-Za-z0-9]+$).+');
