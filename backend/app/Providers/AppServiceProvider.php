<?php

namespace App\Providers;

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
        //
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
    }
}
