<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sanctum SPA authentication. Login and logout are implemented in Phase 3;
 * this endpoint lets the frontend ask who is signed in.
 */
class AuthController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        return $this->ok(new UserResource($request->user()->load('role')));
    }
}
