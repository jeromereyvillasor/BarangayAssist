<?php

use App\Http\Controllers\Api\Admin\BarangayController;
use App\Http\Controllers\Api\Admin\ConcernCategoryController;
use App\Http\Controllers\Api\Admin\LookupController;
use App\Http\Controllers\Api\Admin\OfficeController;
use App\Http\Controllers\Api\Admin\PersonnelController;
use App\Http\Controllers\Api\Admin\RoutingDestinationController;
use App\Http\Controllers\Api\Admin\StaffAccountController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\Public\ConcernSubmissionController;
use App\Http\Controllers\Api\Public\ConcernTrackingController;
use App\Http\Controllers\Api\Public\EventRequestSubmissionController;
use App\Http\Controllers\Api\Public\EventRequestTrackingController;
use App\Http\Controllers\Api\PublicLookupController;
use App\Http\Controllers\Api\Staff\ConcernAttachmentController;
use App\Http\Controllers\Api\Staff\ConcernController;
use App\Http\Controllers\Api\Staff\ConcernReviewController;
use App\Http\Controllers\Api\Staff\ConcernStatusController;
use App\Http\Controllers\Api\Staff\EventRequestAttachmentController;
use App\Http\Controllers\Api\Staff\EventRequestController;
use App\Http\Controllers\Api\Staff\OverviewController;
use App\Http\Controllers\Api\Staff\StaffLookupController;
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

// Public barangay event requests (no account; CSRF cookie required). Phase 7.
Route::get('/public/event-types', [PublicLookupController::class, 'eventTypes']);
Route::prefix('public/event-requests')->group(function () {
    Route::post('/', EventRequestSubmissionController::class)->middleware('throttle:event-submit');
    Route::post('/track', [EventRequestTrackingController::class, 'track'])->middleware('throttle:event-track');
    Route::post('/resubmit', [EventRequestTrackingController::class, 'resubmit'])->middleware('throttle:event-resubmit');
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
            Route::get('/barangays', [StaffLookupController::class, 'barangays']);

            Route::get('/concerns', [ConcernController::class, 'index']);
            Route::get('/concerns/{concern}', [ConcernController::class, 'show']);
            Route::get('/concerns/{concern}/attachments/{attachment}', ConcernAttachmentController::class)->scopeBindings();

            // AI-assisted classification review and initial assignment (Administrators and
            // Authorized Personnel, enforced by ConcernPolicy::review / requestAnalysis)
            Route::get('/concerns/{concern}/routing-options', [ConcernReviewController::class, 'routingOptions']);
            Route::post('/concerns/{concern}/review', [ConcernReviewController::class, 'review']);
            Route::post('/concerns/{concern}/ai-analysis', [ConcernReviewController::class, 'requestAnalysis'])->middleware('throttle:concern-analysis');

            // Status updates after assignment (Phase 8): the current assignee only,
            // enforced by ConcernPolicy::updateStatus
            Route::post('/concerns/{concern}/status', ConcernStatusController::class);
        });

    // Barangay event request review (Administrators and Authorized Personnel, Phase 7;
    // EventRequestPolicy applies the same rule). There are no delete routes.
    Route::middleware('role:'.implode(',', [Role::ADMINISTRATOR, Role::AUTHORIZED_PERSONNEL]))
        ->prefix('staff/event-requests')
        ->controller(EventRequestController::class)
        ->group(function () {
            Route::get('/', 'index');
            Route::get('/{eventRequest}', 'show');
            Route::post('/{eventRequest}/decision', 'decide');
            Route::post('/{eventRequest}/notes', 'addNote');
            Route::get('/{eventRequest}/attachments/{attachment}', EventRequestAttachmentController::class)->scopeBindings();
        });

    // Administrative configuration (LGU Administrators only; each record type also has
    // an administrator-only policy). There are no delete routes: records are deactivated.
    Route::middleware('role:'.Role::ADMINISTRATOR)
        ->prefix('admin')
        ->group(function () {
            Route::get('/lookups', LookupController::class);

            Route::get('/offices', [OfficeController::class, 'index']);
            Route::post('/offices', [OfficeController::class, 'store']);
            Route::patch('/offices/{office}', [OfficeController::class, 'update']);

            Route::get('/users', [StaffAccountController::class, 'index']);
            Route::post('/users', [StaffAccountController::class, 'store']);
            Route::patch('/users/{user}', [StaffAccountController::class, 'update']);
            Route::post('/users/{user}/password', [StaffAccountController::class, 'resetPassword']);

            Route::get('/personnel', [PersonnelController::class, 'index']);
            Route::post('/personnel', [PersonnelController::class, 'store']);
            Route::patch('/personnel/{personnel}', [PersonnelController::class, 'update']);

            Route::get('/routing-destinations', [RoutingDestinationController::class, 'index']);
            Route::get('/routing-destinations/coverage', [RoutingDestinationController::class, 'coverage']);
            Route::get('/routing-destinations/preview', [RoutingDestinationController::class, 'preview']);
            Route::post('/routing-destinations', [RoutingDestinationController::class, 'store']);
            Route::patch('/routing-destinations/{routingDestination}', [RoutingDestinationController::class, 'update']);

            Route::get('/categories', [ConcernCategoryController::class, 'index']);
            Route::post('/categories', [ConcernCategoryController::class, 'store']);
            Route::patch('/categories/{category}', [ConcernCategoryController::class, 'update']);

            Route::get('/barangays', [BarangayController::class, 'index']);
            Route::post('/barangays', [BarangayController::class, 'store']);
            Route::patch('/barangays/{barangay}', [BarangayController::class, 'update']);
        });
});
