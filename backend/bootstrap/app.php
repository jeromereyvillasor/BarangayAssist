<?php

use App\Http\Middleware\DeprecatedApiAlias;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\SecurityHeaders;
use App\Support\ApiVersion;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // The official API: every route in routes/api.php under /api/v1.
        api: __DIR__.'/../routes/api.php',
        apiPrefix: ApiVersion::PREFIX,
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // The deprecated /api alias: the same route definitions with the same "api"
        // middleware group (Sanctum, throttling), so behavior and rate-limit budgets
        // are shared. DeprecatedApiAlias adds the Deprecation and Link headers.
        then: function () {
            Route::middleware('api')
                ->prefix(ApiVersion::LEGACY_PREFIX)
                ->group(base_path('routes/api.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA authentication: requests from the React app (stateful
        // domains) use the session cookie with CSRF protection.
        $middleware->statefulApi();

        $middleware->alias([
            'role' => EnsureUserHasRole::class,
            'active' => EnsureAccountIsActive::class,
        ]);

        // This backend is a JSON API: it never redirects unauthenticated requests.
        // Laravel's default calls route('login') for any request that does not ask
        // for JSON (a browser tab, an <img> tag), and no such route exists here, so
        // guests would get a 500. With no redirect, every unauthenticated request
        // gets a JSON 401 and the React app sends the user to its own /login page.
        $middleware->redirectGuestsTo(fn () => null);

        // Marks every response served through the deprecated /api alias, including
        // rendered errors and unknown paths (global, so it runs even without a route).
        $middleware->append(DeprecatedApiAlias::class);

        // Baseline security headers on every response (docs/SECURITY.md).
        $middleware->append(SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Keep a specific, intentionally written 403 message (e.g. "This account is not
        // active."); fall back to a generic one for framework defaults.
        $authorizationMessage = static function (Throwable $e): string {
            $message = $e->getMessage();

            return ($message === '' || $message === 'This action is unauthorized.')
                ? 'You do not have permission to perform this action.'
                : $message;
        };

        // Same idea for 404: keep intentional messages (e.g. the tracking "no match" text),
        // but never leak route paths or model class names.
        $notFoundMessage = static function (Throwable $e): string {
            if ($e->getPrevious() instanceof ModelNotFoundException) {
                return 'The requested resource was not found.';
            }
            $message = $e->getMessage();

            return ($message === '' || str_starts_with($message, 'The route '))
                ? 'The requested endpoint does not exist.'
                : $message;
        };

        // Every API error uses the same envelope as successful responses:
        //   { "success": false, "message": "...", "errors"?: { field: [messages] } }
        $exceptions->render(function (Throwable $e, Request $request) use ($authorizationMessage, $notFoundMessage) {
            // Authentication failures are always answered with JSON 401, whatever the
            // path or Accept header, so no code path can fall back to a login redirect.
            if ($e instanceof AuthenticationException) {
                return response()->json(['success' => false, 'message' => 'Authentication is required.'], 401);
            }

            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            [$status, $message, $errors] = match (true) {
                $e instanceof ValidationException => [422, 'Some fields need your attention.', $e->errors()],
                $e instanceof AuthorizationException,
                $e instanceof AccessDeniedHttpException => [403, $authorizationMessage($e), []],
                $e instanceof ModelNotFoundException => [404, 'The requested resource was not found.', []],
                $e instanceof NotFoundHttpException => [404, $notFoundMessage($e), []],
                $e instanceof MethodNotAllowedHttpException => [405, 'This method is not allowed for the requested resource.', []],
                $e instanceof TokenMismatchException,
                $e instanceof HttpExceptionInterface && $e->getStatusCode() === 419 => [419, 'Your session has expired. Refresh the page and try again.', []],
                $e instanceof ThrottleRequestsException => [429, 'Too many attempts. Please wait and try again.', []],
                $e instanceof HttpExceptionInterface => [$e->getStatusCode(), $e->getMessage() ?: 'The request could not be completed.', []],
                default => [500, 'An unexpected server error occurred. Please try again later.', []],
            };

            // Internal details are logged by Laravel; they are shown only in local debug mode.
            if ($status === 500 && config('app.debug') && app()->isLocal()) {
                $message .= ' ['.$e::class.': '.$e->getMessage().']';
            }

            $payload = ['success' => false, 'message' => $message];
            if ($errors !== []) {
                $payload['errors'] = $errors;
            }

            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

            return response()->json($payload, $status, $headers);
        });
    })->create();
