<?php

namespace App\Http\Middleware;

use App\Support\ApiVersion;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks responses served through the deprecated, unversioned /api alias:
 *
 *   Deprecation: @1794240000   (RFC 9745 date: ApiVersion::LEGACY_DEPRECATED_AT)
 *   Link: </api/v1/...>; rel="successor-version"
 *
 * No Sunset header is sent: no removal date has been approved.
 *
 * It is global middleware rather than route middleware so that every legacy
 * response carries the headers, including errors rendered from exceptions
 * (401, 404, 422) and 404s for paths that match no route. Versioned paths
 * (/api/v1, /api/v2, ...) are never marked. The body is never changed.
 */
class DeprecatedApiAlias
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $path = $request->path();
        if (! $this->isLegacyPath($path)) {
            return $response;
        }

        $successor = ApiVersion::path(substr($path, strlen(ApiVersion::LEGACY_PREFIX)));
        $response->headers->set('Deprecation', ApiVersion::legacyDeprecationHeader());
        $response->headers->set('Link', '<'.$successor.'>; rel="successor-version"', false);

        return $response;
    }

    /** "api" or "api/..." but not a versioned path such as "api/v1/...". */
    private function isLegacyPath(string $path): bool
    {
        $legacy = ApiVersion::LEGACY_PREFIX;
        if ($path !== $legacy && ! str_starts_with($path, $legacy.'/')) {
            return false;
        }

        return preg_match('#^'.preg_quote($legacy, '#').'/v\d+(/|$)#', $path) !== 1;
    }
}
