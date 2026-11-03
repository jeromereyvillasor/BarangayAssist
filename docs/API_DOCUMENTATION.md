# API Documentation

**Backend:** Laravel 13, served by `php artisan serve` at `http://127.0.0.1:8000`.

**Frontend access:** in development the React app calls `http://localhost:5173/api/...`, and Vite proxies those calls to the backend. Routes are defined in `backend/routes/api.php`. Run `php artisan route:list --path=api` to list them.

## Authentication

BarangayAssist uses **Laravel Sanctum SPA (cookie) authentication**.

1. The frontend calls `GET /sanctum/csrf-cookie`. The response is `204` and sets the `XSRF-TOKEN` and session cookies.
2. Later requests send the session cookie automatically. Axios copies `XSRF-TOKEN` into the `X-XSRF-TOKEN` header, because `withXSRFToken` is enabled in `frontend/src/services/api/client.ts`.
3. Protected routes use the `auth:sanctum` and `active` middleware. Role-restricted routes add `role:<role_key,...>`.

Role keys: `administrator`, `authorized_personnel`, `assigned_personnel`, `resident`. Only the first three may use the staff sign-in.

Cookie authentication only works for requests from the configured frontend origins (`SANCTUM_STATEFUL_DOMAINS`). A sign-in request from any other origin receives `400`.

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

#### `POST /api/auth/login`
Authentication: none. Requires the CSRF cookie and the `X-XSRF-TOKEN` header.

**Request body:**

```json
{ "email": "juan@example.gov.ph", "password": "••••••••••••" }
```

The email is trimmed and lower-cased before it is checked.

**Success:** `200`, with the same body as `GET /api/auth/me`. The session ID is regenerated, `users.last_login_at` is updated, and a successful row is written to `login_attempts`.

| Status | When | Message |
|---|---|---|
| 422 | A field is missing or invalid | Field errors under `errors.email` / `errors.password` |
| 422 | The email is unknown or the password is wrong | `errors.email`: "The email address or password is incorrect." (the same message in both cases) |
| 403 | The password is correct but the account is inactive or locked | "This account is not active. Contact the LGU administrator." |
| 403 | The password is correct but the role is not a staff role | "This sign-in is for authorized LGU and barangay personnel only." |
| 429 | 5 failed attempts for the same email and IP within 60 s | "Too many sign-in attempts. Try again in N seconds." plus a `Retry-After` header |
| 429 | More than 20 sign-in requests from one IP per minute | `throttle:login` limiter |
| 400 | The request did not come from a configured frontend origin | "Sign-in is only available from the BarangayAssist web application." |
| 419 | The CSRF token is missing or expired | The frontend refreshes the CSRF cookie and retries once |

Every attempt, successful or not, is recorded in `login_attempts` with the email, IP, and outcome.

#### `POST /api/auth/logout`
Authentication: Sanctum session. Ends the session, invalidates it, and rotates the CSRF token.

```json
{ "data": { "signed_out": true }, "success": true }
```

Errors: `401` when not signed in.

#### `GET /api/auth/me`
Authentication: Sanctum session and an active account. Returns the signed-in user. The password hash is never included.

```json
{
  "data": {
    "user_id": 1,
    "full_name": "Juan Dela Cruz",
    "email": "juan@example.gov.ph",
    "account_status": "active",
    "last_login_at": "2026-11-03T23:21:50+08:00",
    "role": { "role_key": "administrator", "role_name": "LGU Administrator" }
  },
  "success": true
}
```

Errors: `401` when not signed in; `403` ("This account is not active.") when the account was deactivated after sign-in.

### Staff workspace

#### `GET /api/staff/overview`
Authentication: Sanctum session, an active account, and the `administrator`, `authorized_personnel`, or `assigned_personnel` role. Returns real counts, scoped by role:

| Role | `scope` | `concerns` | `event_requests` | `configuration` |
|---|---|---|---|---|
| administrator | `all` | all concerns by status | all requests by status | readiness counts |
| authorized_personnel | `all` | all concerns by status | all requests by status | `null` |
| assigned_personnel | `assigned` | only concerns currently assigned to them | `null` | `null` |

```json
{
  "success": true,
  "data": {
    "scope": "all",
    "concerns": { "total": 0, "by_status": { "submitted": 0, "for_review": 0, "assigned": 0, "in_progress": 0, "resolved": 0 } },
    "event_requests": { "total": 0, "by_status": { "submitted": 0, "for_review": 0, "for_revision": 0, "approved": 0, "rejected": 0 } },
    "configuration": { "barangays": 36, "categories": 5, "offices": 0, "personnel": 0, "routing_destinations": 0, "staff_accounts": 1 }
  }
}
```

Errors: `401` when not signed in; `403` for other roles.

## Planned (not yet implemented)

Concerns and tracking (Phase 4), AI classification and review (Phase 5), configuration and assignment (Phase 6), event requests (Phase 7), and reports (Phase 8) will be documented here as they are built.
