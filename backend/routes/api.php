<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\PublicLookupController;
use App\Http\Controllers\Api\Staff\OverviewController;
use App\Models\Role;
use Illuminate\Support\Facades\Route;

// System
Route::get('/health', HealthController::class);

// Public reference data used by resident submission forms
Route::prefix('public')->controller(PublicLookupController::class)->group(function () {
    Route::get('/barangays', 'barangays');
    Route::get('/categories', 'categories');
});

// Staff sign-in (Sanctum session cookie; call GET /sanctum/csrf-cookie first)
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Authenticated (Sanctum session cookie)
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Staff workspace: every staff role, with data scoped per role in the service
    Route::middleware('role:'.implode(',', [Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL, Role::ASSIGNED_PERSONNEL]))
        ->prefix('staff')
        ->group(function () {
            Route::get('/overview', OverviewController::class);
        });
});
