# API Documentation

**Base URL (development):** `http://localhost:5173/api`, proxied by Vite to `http://localhost/Final_BarangayAssist/backend/public/api`.

## Response envelope

Every endpoint returns JSON:

```json
{ "success": true, "data": { }, "meta": { } }
```

`meta` is present only on paginated lists.

```json
{ "success": false, "message": "Human-readable message", "errors": { "field": ["message"] } }
```

`errors` is present only on validation failures (HTTP 422).

## Status codes

| Code | Meaning |
|---|---|
| 200 / 201 | Success / created |
| 400 | Malformed request (for example, invalid JSON) |
| 401 | Authentication required |
| 403 | Authenticated but not permitted |
| 404 | Resource or endpoint not found |
| 405 | Method not allowed for this endpoint |
| 422 | Validation failed |
| 503 | Database unavailable (health check) |
| 500 | Unexpected error. Details are logged server-side only. |

## Endpoints

### System

#### `GET /api/health`
Authentication: none.
Reports whether the API and database are reachable. The response contains no configuration details.

```json
{ "success": true, "data": { "api": "ok", "database": "connected", "time": "2026-11-03T21:25:53+08:00" } }
```

If the database cannot be reached, the endpoint returns HTTP 503 with `"database": "unavailable"`.

### Public reference data

#### `GET /api/public/barangays`
Authentication: none. Returns active barangays sorted by name.

```json
{ "success": true, "data": [ { "barangay_id": 1, "barangay_name": "Anilao" } ] }
```

#### `GET /api/public/categories`
Authentication: none. Returns active concern categories sorted by name.

```json
{ "success": true, "data": [ { "category_id": 1, "category_name": "Infrastructure", "description": "Roads, lights, facilities" } ] }
```

## Planned (not yet implemented)

Authentication (Phase 3), concerns and tracking (Phase 4), AI classification and review (Phase 5), configuration and assignment (Phase 6), event requests (Phase 7), and reports (Phase 8) will be documented here as they are built.
