<?php

namespace App\Providers;

use App\Services\Ai\ClaudeClassifier;
use App\Services\Ai\Contracts\ConcernClassifier;
use App\Services\Ai\FakeClassifier;
use App\Services\Ai\UnconfiguredClassifier;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // AI classifier. Claude (Anthropic) is used only when AI_PROVIDER=anthropic,
        // AI_API_KEY is set, and the explicit switch AI_EXTERNAL_CALLS_ENABLED=true
        // (REQUIREMENTS_SPECIFICATION.md AI-2). The fake classifier is available only to
        // automated tests, so the live database never receives fake suggestions. Every
        // other setting means "not configured": staff classify manually.
        $this->app->singleton(ConcernClassifier::class, function ($app) {
            if (config('barangayassist.ai.provider') === FakeClassifier::PROVIDER && $app->environment('testing')) {
                return $app->make(FakeClassifier::class);
            }

            if (ClaudeClassifier::isConfigured()) {
                return $app->make(ClaudeClassifier::class);
            }

            return new UnconfiguredClassifier;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Coarse per-IP ceiling on the login endpoint. The per-account limit
        // (5 failures per email + IP) is enforced in AuthService.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));

        // Public concern endpoints, per IP. Tracking also limits failures per
        // reference number in ConcernTrackingService.
        RateLimiter::for('concern-submit', fn (Request $request) => Limit::perMinutes(
            config('barangayassist.rate_limits.concern_submit_decay_minutes'),
            config('barangayassist.rate_limits.concern_submit_max'),
        )->by($request->ip()));
        RateLimiter::for('concern-track', fn (Request $request) => Limit::perMinute(
            config('barangayassist.rate_limits.concern_track_per_minute'),
        )->by($request->ip()));

        // Public event request endpoints, per IP (Phase 7). Tracking and updates also
        // limit failures per reference number in EventRequestTrackingService.
        RateLimiter::for('event-submit', fn (Request $request) => Limit::perMinutes(
            config('barangayassist.rate_limits.event_submit_decay_minutes'),
            config('barangayassist.rate_limits.event_submit_max'),
        )->by($request->ip()));
        RateLimiter::for('event-track', fn (Request $request) => Limit::perMinute(
            config('barangayassist.rate_limits.event_track_per_minute'),
        )->by($request->ip()));
        RateLimiter::for('event-resubmit', fn (Request $request) => Limit::perMinutes(
            config('barangayassist.rate_limits.event_resubmit_decay_minutes'),
            config('barangayassist.rate_limits.event_resubmit_max'),
        )->by($request->ip()));

        // Staff requests for another AI analysis, per signed-in user. Each concern is
        // also limited to barangayassist.ai.max_analyses_per_concern analyses.
        RateLimiter::for('concern-analysis', fn (Request $request) => Limit::perMinute(10)->by('user:'.$request->user()?->getAuthIdentifier()));
    }
}
