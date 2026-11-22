<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline security headers on every Laravel response (API, SPA page, errors).
 * Headers a response already sets (for example the file downloads' own policy)
 * are kept. HSTS is sent only over HTTPS and only when SECURITY_HSTS=true, so a
 * site is never pinned to HTTPS before its certificate is confirmed.
 * Static files served directly by the web server get the same headers from
 * public/.htaccess.
 */
class SecurityHeaders
{
    private const HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        if ($request->isSecure() && config('barangayassist.security.hsts')) {
            $response->headers->set('Strict-Transport-Security', 'max-age='.(int) config('barangayassist.security.hsts_max_age'));
        }

        return $response;
    }
}
