<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\PublicLookupController;
use Illuminate\Support\Facades\Route;

// System
Route::get('/health', HealthController::class);

// Public reference data used by resident submission forms
Route::prefix('public')->controller(PublicLookupController::class)->group(function () {
    Route::get('/barangays', 'barangays');
    Route::get('/categories', 'categories');
});

// Authenticated (Sanctum session cookie)
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
});
