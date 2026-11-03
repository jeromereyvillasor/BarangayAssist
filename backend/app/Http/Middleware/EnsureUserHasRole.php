<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts a route to the given role keys, e.g. ->middleware('role:administrator,authorized_personnel').
 * Authorization is always enforced here on the server, regardless of what the frontend shows.
 */
class EnsureUserHasRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if ($user === null) {
            throw new AuthenticationException;
        }

        if (! $user->hasRole(...$roles)) {
            throw new AuthorizationException;
        }

        return $next($request);
    }
}
