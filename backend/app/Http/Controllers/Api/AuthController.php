<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Sanctum SPA authentication. The React app first calls GET /sanctum/csrf-cookie,
 * then signs in here; the session cookie authenticates later requests.
 */
class AuthController extends Controller
{
    public function __construct(private readonly AuthService $auth) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $this->ensureSession($request);

        $user = $this->auth->login($request, $request->validated('email'), $request->validated('password'));

        return $this->ok(new UserResource($user));
    }

    public function logout(Request $request): JsonResponse
    {
        $this->ensureSession($request);
        $this->auth->logout($request);

        return $this->ok(['signed_out' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        return $this->ok(new UserResource($request->user()->load('role')));
    }

    /**
     * Session (cookie) authentication only works for requests from the configured
     * frontend origins; anything else gets a clear error instead of a server fault.
     */
    private function ensureSession(Request $request): void
    {
        if (! $request->hasSession()) {
            throw new BadRequestHttpException('Sign-in is only available from the BarangayAssist web application.');
        }
    }
}
