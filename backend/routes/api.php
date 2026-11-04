<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\Public\ConcernSubmissionController;
use App\Http\Controllers\Api\Public\ConcernTrackingController;
use App\Http\Controllers\Api\PublicLookupController;
use App\Http\Controllers\Api\Staff\ConcernAttachmentController;
use App\Http\Controllers\Api\Staff\ConcernController;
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

// Public citizen concerns (no account; CSRF cookie required)
Route::prefix('public/concerns')->group(function () {
    Route::post('/', ConcernSubmissionController::class)->middleware('throttle:concern-submit');
    Route::post('/track', ConcernTrackingController::class)->middleware('throttle:concern-track');
});

// Staff sign-in (Sanctum session cookie; call GET /sanctum/csrf-cookie first)
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');

// Authenticated (Sanctum session cookie)
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Staff workspace: every staff role; record-level rules live in policies and services
    Route::middleware('role:'.implode(',', [Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL, Role::ASSIGNED_PERSONNEL]))
        ->prefix('staff')
        ->group(function () {
            Route::get('/overview', OverviewController::class);

            Route::get('/concerns', [ConcernController::class, 'index']);
            Route::get('/concerns/{concern}', [ConcernController::class, 'show']);
            Route::get('/concerns/{concern}/attachments/{attachment}', ConcernAttachmentController::class)->scopeBindings();
        });
});
