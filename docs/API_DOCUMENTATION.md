# API Documentation

**Backend:** Laravel 13, served by `php artisan serve` at `http://127.0.0.1:8000`.

**Frontend access:** in development the React app calls `http://localhost:5173/api/...`, and Vite proxies those calls to the backend. Routes are defined in `backend/routes/api.php`. Run `php artisan route:list --path=api` to list them.

## Authentication

BarangayAssist uses **Laravel Sanctum SPA (cookie) authentication**.

1. The frontend calls `GET /sanctum/csrf-cookie`. The response is `204` and sets the `XSRF-TOKEN` and session cookies.
2. Later requests send the session cookie automatically. Axios copies `XSRF-TOKEN` into the `X-XSRF-TOKEN` header, because `withXSRFToken` is enabled in `frontend/src/services/api/client.ts`.
3. Protected routes use the `auth:sanctum` and `active` middleware. Role-restricted routes add `role:<role_key,...>`.

Role keys: `administrator`, `authorized_personnel`, `assigned_personnel`, `resident`.

Login and logout endpoints are scheduled for Phase 3.

## Response envelope

Every endpoint returns JSON.

**Success:**

```json
{ "success": true, "data": { } }
```

Paginated lists will also include `links` and `meta`.

**Failure:**

```json
{ "success": false, "message": "Human-readable message", "errors": { "field": ["message"] } }
```

`errors` is present only on validation failures (HTTP 422).

## Status codes

| Code | Meaning |
|---|---|
| 200 / 201 / 204 | Success / created / no content |
| 401 | Authentication required |
| 403 | Not permitted, or the account is inactive |
| 404 | Resource or endpoint not found |
| 405 | Method not allowed for this endpoint |
| 419 | CSRF token missing or expired |
| 422 | Validation failed |
| 429 | Too many attempts (rate limited) |
| 503 | Database unavailable (health check) |
| 500 | Unexpected error. Details are logged in `storage/logs/laravel.log` only. |

## Endpoints

### System

#### `GET /api/health`
Authentication: none. Reports whether the API and database are reachable. The response contains no configuration details.

```json
{ "success": true, "data": { "api": "ok", "database": "connected", "time": "2026-11-03T22:09:55+08:00" } }
```

If the database cannot be reached, the endpoint returns HTTP 503 with `"database": "unavailable"`.

#### `GET /up`
Laravel's built-in liveness check (HTML). It is not part of the JSON API.

### Public reference data

#### `GET /api/public/barangays`
Authentication: none. Returns active barangays sorted by name.

```json
{ "data": [ { "barangay_id": 1, "barangay_name": "Anilao" } ], "success": true }
```

#### `GET /api/public/categories`
Authentication: none. Returns active concern categories sorted by name.

```json
{ "data": [ { "category_id": 1, "category_name": "Infrastructure", "description": "Roads, lights, facilities" } ], "success": true }
```

### Authentication

#### `GET /sanctum/csrf-cookie`
Provided by Sanctum. Returns `204` and sets the CSRF and session cookies.

#### `GET /api/auth/me`
Authentication: Sanctum session and an active account. Returns the signed-in user. The password hash is never included.

```json
{
  "data": {
    "user_id": 1,
    "full_name": "Juan Dela Cruz",
    "email": "juan@example.gov.ph",
    "account_status": "active",
    "role": { "role_key": "administrator", "role_name": "LGU Administrator" }
  },
  "success": true
}
```

Errors: `401` when not signed in; `403` when the account is inactive or locked.

## Planned (not yet implemented)

Login and logout (Phase 3), concerns and tracking (Phase 4), AI classification and review (Phase 5), configuration and assignment (Phase 6), event requests (Phase 7), and reports (Phase 8) will be documented here as they are built.
