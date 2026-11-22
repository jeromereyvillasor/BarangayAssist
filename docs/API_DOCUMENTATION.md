# API Documentation

**Backend:** Laravel 13, served by `php artisan serve` at `http://127.0.0.1:8000`.

**Frontend access:** in development the React app calls `http://localhost:5173/api/v1/...`, and Vite proxies those calls to the backend. Routes are defined in `backend/routes/api.php`. Run `php artisan route:list --path=api` to list them.

> **Terminology:** the feature is called **Event Suggestions** in everything users see. The code, API paths (`/api/v1/event-requests`, `/api/v1/staff/event-requests`), JSON fields, tables, and the `BA-E-` reference prefix keep the original `event_request` names for compatibility (REQUIREMENTS_SPECIFICATION.md 9.1). "Event request" in this document means an event suggestion.

## Versioning

**`/api/v1` is the official prefix.** Every endpoint below is documented under it, and the React app uses it (`baseURL` in `frontend/src/services/api/client.ts`).

- **One set of routes:** `backend/routes/api.php` holds the route definitions without a version. `bootstrap/app.php` serves them under `/api/v1`, and again under the deprecated `/api` alias. The prefix constants live in `App\Support\ApiVersion`.
- **Not versioned:** `GET /sanctum/csrf-cookie` (Sanctum's own route) and `GET /up` (Laravel's health page).
- **Same contract under both prefixes:** controllers, middleware (Sanctum sessions, CSRF, roles), policies, validation, the response envelope, and rate limits are identical. Rate limits are counted once per client, whichever prefix it uses.

**The deprecated `/api` alias.** The unversioned URLs used before versioning (for example `/api/staff/concerns`) still work, temporarily. Every response under them, including errors and unknown paths, carries:

```
Deprecation: @1794240000
Link: </api/v1/staff/concerns>; rel="successor-version"
```

- **`Deprecation`** follows RFC 9745: a date written as `@` followed by Unix seconds. `@1794240000` is **2026-11-10 00:00:00 Asia/Manila (+08:00)**, the date the project owner approved deprecating the `/api` alias. It is defined once, in `App\Support\ApiVersion::LEGACY_DEPRECATED_AT`. The date marks when the alias was deprecated; it is not a removal date.
- **`Link`** gives the matching `/api/v1` path, without the query string.
- Responses under `/api/v1` never carry these headers.

**No removal date has been set. A Sunset header will announce one when it is approved.** Until then the alias keeps working. Clients should use `/api/v1` now.

**Unknown versions** (for example `/api/v2/...`) return the standard JSON `404`.

**When a new version is needed.** A breaking change, such as removing or renaming a field or endpoint, or changing a field's meaning or type, would be added as `/api/v2` with its own route file for only the endpoints that change, and new controllers or resources for those alone. Adding optional fields or new endpoints is not a breaking change and stays in v1.

## Authentication

BarangayAssist uses **Laravel Sanctum SPA (cookie) authentication**.

1. The frontend calls `GET /sanctum/csrf-cookie`. The response is `204` and sets the `XSRF-TOKEN` and session cookies.
2. Later requests send the session cookie automatically. Axios copies `XSRF-TOKEN` into the `X-XSRF-TOKEN` header, because `withXSRFToken` is enabled in `frontend/src/services/api/client.ts`.
3. Protected routes use the `auth:sanctum` and `active` middleware. Role-restricted routes add `role:<role_key,...>`.

Role keys: `administrator`, `authorized_personnel`, `assigned_personnel`, `resident`. Only the first three may use the staff sign-in.

**Browser requests and other clients.** Sanctum treats a request as coming from the web app only when its `Referer` or `Origin` is an address in `SANCTUM_STATEFUL_DOMAINS`.
- **Requests from the web app** get a session. Every state-changing request (`POST`, `PATCH`) then needs the CSRF cookie and the `X-XSRF-TOKEN` header; without it the answer is `419`. This applies to sign-in, the public forms and tracking, and all staff actions.
- **Requests from any other client** get no session and no CSRF check:
  - sign-in is refused with `400`, and the API issues no access tokens, so staff endpoints cannot be used;
  - the public endpoints accept these requests and still apply the same validation, duplicate rules, tracking lockouts, and rate limits.
- CSRF protection stops other websites from using a signed-in browser's cookies. A request without those cookies has no session for it to protect.

### Calling the API directly

Outside the React app (for example with `curl` in Git Bash), repeat what the browser does. The isolated HTTP scripts in `backend/tests/Http` use exactly this sequence.

- **Same origin as the app.** Send a `Referer` (or `Origin`) from an address listed in `SANCTUM_STATEFUL_DOMAINS`. The simplest way is to call the API through the Vite dev server, as the browser does.
- **One cookie jar per user.** It keeps the session and `XSRF-TOKEN` cookies.
- **Fresh CSRF token for every state-changing request.** With the frontend `Referer`, every `POST` and `PATCH` needs the token. Read the `XSRF-TOKEN` cookie, URL-decode it, and send it as `X-XSRF-TOKEN`. Read it again before each request: sign-in rotates it.
- **Ask for JSON.** Send `Accept: application/json`.

```bash
BASE=http://localhost:5173   # the Vite dev server, which forwards /api and /sanctum to Laravel
JAR=cookies.txt
xsrf() { php -r 'echo urldecode($argv[1]);' "$(grep XSRF-TOKEN "$JAR" | awk '{print $7}')"; }
api() { curl -s -c "$JAR" -b "$JAR" -H 'Accept: application/json' -H "Referer: $BASE/" -H "X-XSRF-TOKEN: $(xsrf)" "$@"; }

curl -s -c "$JAR" -b "$JAR" "$BASE/sanctum/csrf-cookie"    # 204; sets XSRF-TOKEN and the session cookie
api -X POST -H 'Content-Type: application/json' \
    -d '{"email":"you@example.gov.ph","password":"your password"}' "$BASE/api/v1/auth/login"
api "$BASE/api/v1/auth/me"                                  # { "success": true, "data": { ... } }
api -X POST "$BASE/api/v1/auth/logout"
```

Read-only public endpoints (`GET /api/v1/health`, `GET /api/v1/public/...`) need no cookies. In this sequence, with the frontend `Referer`, a state-changing request without the `X-XSRF-TOKEN` header gets `419`. Without a frontend `Referer`, sign-in gets `400`, and public submissions are processed without a CSRF check (see "Browser requests and other clients" above).

Add `-i` to see the response headers, for example the `Deprecation` and `Link` headers on the legacy `/api/...` paths.

## Response envelope

Every `/api` endpoint returns JSON, with two exceptions: the attachment downloads (`…/attachments/{attachment}`) stream the file itself, and `GET /sanctum/csrf-cookie` returns `204` with no body.

**Success** (HTTP 2xx):

```json
{ "success": true, "data": { } }
```

- `data` is an object for a single record and an array for a list.
- Paginated lists also include `links` (`first`, `last`, `prev`, `next`) and `meta` (`current_page`, `last_page`, `per_page`, `total`, `from`, `to`, and Laravel's `path` and `links`).

**Failure** (HTTP 4xx or 5xx):

```json
{ "success": false, "message": "Human-readable message", "errors": { "field": ["message"] } }
```

- `errors` is present only on validation failures (HTTP 422).
- `message` is safe to show to users. It never contains model class names, route paths, file paths, or exception details.
- `429` responses carry a `Retry-After` header when the limit has a known reset time.

**Rules that always hold:**
- `success` matches the HTTP status: `true` only for 2xx, `false` for every 4xx and 5xx.
- Successful responses are built only by `Controller::ok()`, which refuses any non-2xx status. Failures are thrown as exceptions and rendered in one place, `backend/bootstrap/app.php`.
- `tests/Feature/ApiResponseContractTest.php` checks these rules.

**How the frontend reads it:** the helpers in `frontend/src/services/api/client.ts` (`apiGet`, `apiGetPaginated`, `apiPost`, `apiPatch`) return `data` (and `meta` for paginated lists). `toApiError` turns a failure into an `ApiError` with `message`, the HTTP status, and the field `errors`. Pages never read the envelope directly.

**Design note.** Some Laravel API guides use `{ "data", "message", "status" }`. BarangayAssist keeps `{ success, data }` / `{ success, message, errors }`: the HTTP status already carries the status code, field-level `errors` drive the form messages, and every frontend call depends on this shape.

## Status codes

| Code | Meaning |
|---|---|
| 200 | Success |
| 201 | Created (a new record, concern, event request, or internal note) |
| 202 | Accepted: the AI analysis was queued (`POST /api/v1/staff/concerns/{concern}/ai-analysis`) |
| 204 | No content (`GET /sanctum/csrf-cookie` only) |
| 400 | Bad request, for example a sign-in from an origin that is not the BarangayAssist web app |
| 401 | Authentication required. Always JSON, for every `Accept` header (including a browser tab or an `<img>` tag); the API never redirects to a login page. |
| 403 | Not permitted, or the account is inactive |
| 404 | Resource or endpoint not found (including unknown API versions) |
| 405 | Method not allowed for this endpoint |
| 409 | Conflict: the record changed since it was opened, the action is not allowed in its current status, or an identical event request is being submitted at the same moment |
| 413 | The request body is larger than PHP's `post_max_size` |
| 419 | CSRF token missing or expired |
| 422 | Validation failed |
| 429 | Too many attempts (rate limited) |
| 500 | Unexpected error. Details are written to `storage/logs/laravel.log`; they are added to the message only when `APP_ENV=local` and `APP_DEBUG=true`. |
| 503 | The database is unavailable (health check), or the application is in maintenance mode |

## List filters and pagination

These rules apply to every list endpoint below.

- **Filters combine with AND.** Each filter narrows the result.
- **Access scope comes first.** For example, Assigned Personnel see only the concerns currently assigned to them, so no filter can show anything outside a user's own access. `meta.total` counts only what the user may see.
- **Empty values are ignored** (`?status=`), and so are **unknown parameters** (for example `category_id` on the concern list, or `sort` on the categories and barangays lists). Nothing in the response says that a parameter was ignored.
- **Conflicting filters** return an empty list (`200`), not an error. For example, `status=assigned&awaiting_review=1` matches nothing.
- **Array values** (`status[]=…`) are refused with `422`. A **repeated parameter** (`status=a&status=b`) uses its last value, as PHP reads query strings.
- **Boolean flags** (`awaiting_review`, `awaiting_decision`) accept `1`, `0`, `true`, and `false` (any letter case). Any other value is `422`.
- **Dates** are `YYYY-MM-DD` and inclusive at both ends. The end date must not be before the start date (`422`).
- **Text search** escapes `%` and `_`, so they match literally. Searches ignore letter case.
- **Pagination:**
  - `page` is 1 or more;
  - a page past the last one returns an empty `data` list with `meta`;
  - `links` keep the filters;
  - `per_page` outside its range is `422`.

| List | Filters | Page size |
|---|---|---|
| `GET /api/v1/staff/concerns` | `status`, `awaiting_review`, `barangay_id`, `search` (reference number, up to 40 characters), `date_from` / `date_to` (submission date; `from` / `to` still accepted) | 5–50, default 15 |
| `GET /api/v1/staff/event-requests` | `status`, `awaiting_decision`, `barangay_id`, `search` (reference number or title, up to 200), `date_from` / `date_to` (proposed date) | 5–50, default 15 |
| `GET /api/v1/admin/offices` | `status`, `search` (office name), `barangay` (`municipal` or an ID) | 5–100, default 25 |
| `GET /api/v1/admin/users` | `status` (`active`, `inactive`, `locked`), `search` (name or email), `role` | 5–100, default 25 |
| `GET /api/v1/admin/personnel` | `status`, `search` (position, name, or email), `office_id` | 5–100, default 25 |
| `GET /api/v1/admin/routing-destinations` | `status`, `search` (category or office name), `category_id`, `office_id`, `barangay` (`all` or an ID) | 5–100, default 25 |
| `GET /api/v1/admin/categories` | `status`, `search` (category name) | Not paginated |
| `GET /api/v1/admin/barangays` | `status`, `search` (barangay name) | Not paginated |

Admin `search` values are up to 100 characters. On the two lists that are not paginated, valid `page` and `per_page` values are accepted but have no effect; out-of-range values return HTTP 422.

## Sorting

The six paginated lists accept a `sort` parameter. Without it, each list keeps its default order.

**Syntax.**
- Up to **two** comma-separated field names, with no spaces. A leading `-` means descending; no prefix means ascending.
- Examples: `sort=-submitted_at`, `sort=status,-submitted_at`.

**Tie-breaker.** The list's primary key is always added last, ascending. Rows with equal values therefore keep a fixed order, and paging through them never repeats or skips a row. The default orders end with the primary key too.

| List | Sort fields | Default order (no `sort`) |
|---|---|---|
| `GET /api/v1/staff/concerns` | `submitted_at`, `status`, `reference_no` | newest submission first (`submitted_at` desc, then `concern_id` desc) |
| `GET /api/v1/staff/event-requests` | `submitted_at`, `proposed_date`, `status`, `event_title` | newest submission first (`submitted_at` desc, then `event_request_id` desc) |
| `GET /api/v1/admin/offices` | `office_name`, `status`, `created_at` | `office_name`, then `office_id` |
| `GET /api/v1/admin/users` | `full_name`, `email`, `account_status`, `last_login_at` | `full_name`, then `user_id` |
| `GET /api/v1/admin/personnel` | `personnel_id`, `position`, `status` | `personnel_id` |
| `GET /api/v1/admin/routing-destinations` | `category_id`, `status`, `created_at` | `category_id`, then rules for every barangay first, then `routing_id` |

**How values compare.**
- **Status:** the concern and event request `status` fields sort in **workflow order**, not alphabetically:
  - concerns: Submitted, For Review, Assigned, In Progress, Resolved;
  - event requests: Submitted, For Review, For Revision, Approved, Rejected.
- **Other status fields:** `active`, `inactive`, `locked` sort in that order.
- **Text:** follows the database collation; on MySQL, letter case is ignored.
- **Empty values:** an empty `last_login_at` sorts first in ascending order and last in descending order.

**Refused with `422`** (error under `sort`):
- a field that is not in the list, including related names such as a barangay name;
- an empty field (`sort=status,` or `sort=-`);
- the same field twice (`sort=status,-status`);
- more than two fields;
- an array (`sort[]=…`);
- capital letters, spaces, or any character other than lower-case letters, underscores, and the leading `-`;
- more than 100 characters.

**Other behaviour.**
- An empty `sort=` is ignored like any empty filter, so the default order is used.
- `sort` combines with every filter. It never widens what a user may see, because the access scope is applied first.
- Pagination `links` keep `sort`.
- The deprecated `/api` alias sorts the same way.
- On `categories` and `barangays`, which are not paginated, `sort` is not supported and is ignored. They are always ordered by name.
- **How it is built:** each field name maps to a fixed database column defined in code. The text the client sends is never placed in the query.

## Endpoints

### System

#### `GET /api/v1/health`
Authentication: none. Reports whether the API and database are reachable. The response contains no configuration details.

```json
{ "success": true, "data": { "api": "ok", "database": "connected", "time": "2026-11-03T22:09:55+08:00" } }
```

If the database cannot be reached, the endpoint returns HTTP 503 with the standard failure envelope:

```json
{ "success": false, "message": "The database is unavailable." }
```

#### `GET /up`
Laravel's built-in liveness check (HTML). It is not part of the JSON API.

### Public reference data

#### `GET /api/v1/public/barangays`
Authentication: none. Returns active barangays sorted by name.

```json
{ "data": [ { "barangay_id": 1, "barangay_name": "Anilao" } ], "success": true }
```

#### `GET /api/v1/public/categories`
Authentication: none. Returns active concern categories sorted by name.

```json
{ "data": [ { "category_id": 1, "category_name": "Infrastructure", "description": "Roads, lights, facilities" } ], "success": true }
```

### Public citizen concerns

No account is needed. Requests from the web app need the CSRF cookie (`GET /sanctum/csrf-cookie`) and the `X-XSRF-TOKEN` header. Other clients get no CSRF check but the same validation and rate limits; see "Browser requests and other clients".

#### `POST /api/v1/public/concerns`
Submits a concern as `multipart/form-data` (research FR 1–3, Fig. 3.6). Rate limit: 5 per IP per 10 minutes (`CONCERN_SUBMIT_MAX`, `CONCERN_SUBMIT_DECAY_MINUTES`).

| Field | Rules |
|---|---|
| `barangay_id` | required; an **active** barangay |
| `submitter_name` | required, 2–150 characters |
| `contact_number` | required; a Philippine mobile number (`0917 123 4567`, `+63 917…`, `639…`, `917…`), stored as `09XXXXXXXXX` |
| `contact_email` | optional; valid email, up to 190 characters, lower-cased |
| `location` | required, 3–255 characters |
| `description` | required, 15–5,000 characters |
| `photo` | optional; one JPG, PNG, or WebP; at most `UPLOAD_MAX_KB` (5,120 KB); at most 6,000 × 6,000 px |

**Server-controlled fields.** Any value sent for `category_id`, `office_id`, `status`, `classified_by`, `user_id`, or `reference_no` is ignored:
- `status` is always `submitted`.
- `category_id`, `office_id`, and `classified_by` stay `null` until human review in later phases.

**Photo handling.** The photo is re-encoded, which removes all metadata including EXIF GPS. It is stored on the private `uploads` disk (`backend/storage/app/private/uploads`) as `concerns/{id}/{uuid}.{ext}`.

**Success (`201`).** Only what the resident needs is returned; no personal data is echoed:

```json
{ "success": true, "data": { "reference_no": "BA-C-2026-7K4MQ9XD", "status": "submitted", "submitted_at": "2026-11-03T23:50:03+08:00" } }
```

**Reference numbers.** The format is `BA-C-YYYY-XXXXXXXX`. The 8 characters are random (alphabet without 0/O/1/I), so references cannot be guessed by counting. Uniqueness is enforced by the database index, and a new number is drawn on a collision.

Errors: `422` (field errors), `419` (CSRF), `429` (rate limit, with `Retry-After`).

#### `POST /api/v1/public/concerns/track`
JSON body: `{ "reference_no": "...", "contact_number": "..." }`. The reference number is case-insensitive and spaces are ignored; the mobile number is normalized as above.

Rate limits:
- 10 lookups per IP per minute (`CONCERN_TRACK_PER_MINUTE`).
- 5 failed lookups per reference number per 15 minutes (`CONCERN_TRACK_FAILURES`). While a reference is locked, even the correct number returns `429`.

**Success (`200`).** The resident view (Fig. 3.7). It never includes the submitter's name, contact details, attachments, internal IDs, staff names, internal remarks, or AI data.

```json
{
  "data": {
    "reference_no": "BA-C-2026-7K4MQ9XD",
    "status": "submitted",
    "barangay": "Poblacion",
    "location": "Purok 3, near the basketball court",
    "description": "…",
    "category": null,
    "assigned_office": null,
    "submitted_at": "2026-11-03T23:50:03+08:00",
    "last_updated_at": "2026-11-03T23:50:03+08:00",
    "timeline": [ { "status": "submitted", "remarks": "Concern received through the BarangayAssist public portal.", "is_resolution": false, "updated_at": "…" } ]
  },
  "success": true
}
```

`category` stays `null` until authorized personnel confirm it. `assigned_office` stays `null` until the concern is **assigned** (status `assigned`, `in_progress`, or `resolved`), even though staff see the routed office as soon as the category is confirmed. Internal routing entries are never included. `timeline` contains only history entries marked `is_public`.

**No match (`404`).** An unknown reference, a wrong mobile number, and a malformed reference all return the **same** body:

```json
{ "success": false, "message": "No concern matches that reference number and mobile number. Check both and try again." }
```

### Public barangay event requests (Phase 7)

No account is needed. From the web app, `POST` endpoints need the CSRF cookie and header (`GET /sanctum/csrf-cookie` first). Other clients get no CSRF check but the same validation, duplicate rules, lockouts, and rate limits; see "Browser requests and other clients". Event requests are **never processed by AI**.

Values marked **[Interim]** are placeholders pending LGU confirmation, configurable in `config/barangayassist.php` through `EVENT_*` environment variables.

#### `GET /api/v1/public/event-types`
The event types for the form, as a list of strings. **[Interim]** The current list: Community assembly or meeting, Sports or recreational activity, Cultural, religious, or festival activity, Clean-up or environmental activity, Health, education, or outreach activity, Fundraising or livelihood activity, Other.

#### `POST /api/v1/public/event-requests`
Multipart form data. Rate limit: **5 per 10 minutes per IP** (`429`).

| Field | Rule |
|---|---|
| `barangay_id` | Required; an existing, **active** barangay |
| `organizer_name` | Required, 2–150 characters |
| `contact_number` | Required; a valid Philippine mobile number (stored normalized, e.g. `09171234567`) |
| `contact_email` | Optional; valid email, up to 190 characters (stored lower-case) |
| `event_title` | Required, 5–200 characters |
| `event_type` | Required; one of the event types |
| `event_type_other` | Required when `event_type` is `Other`; 3–80 characters. Stored as `Other: <text>`. |
| `purpose` | Required, 20–5,000 characters |
| `proposed_date` | Required, `YYYY-MM-DD`, from today + 3 days to today + 365 days (Asia/Manila) **[Interim]** |
| `proposed_start_time` | Required, `HH:MM` |
| `proposed_end_time` | Optional, `HH:MM`, later than the start time |
| `proposed_venue` | Required, 3–255 characters |
| `expected_attendees` | Required whole number, 1–100,000 **[Interim]** |
| `documents[]` | Optional; at most 3 files, each JPG, PNG, WebP, or PDF up to 5 MB |

**Text and documents:** text fields have control characters removed and are trimmed. Images are re-encoded. PDFs are refused if they do not start with `%PDF-` or contain script, launch, automatic-action, embedded-file, rich-media, or XFA entries (`422` on `documents.N`).

**Duplicates:** a request is refused (`422` on `event_title`) when an open request (Submitted, For Review, or For Revision) already has the same mobile number, date, and title (ignoring case and surrounding spaces). The existing reference number is not revealed.

**Simultaneous identical submissions:** they wait for each other through a database lock, so only one is created. If the lock stays busy for 5 seconds, the answer is `409` "An identical event request is being submitted right now…".

**Response `201`.** Only what the requester needs to track the request:
```json
{ "success": true, "data": { "reference_no": "BA-E-2026-7K4MQ9XD", "status": "submitted", "submitted_at": "2026-11-06T09:00:00+08:00" } }
```

#### `POST /api/v1/public/event-requests/track`
Body: `{ "reference_no", "contact_number" }`. The reference is matched regardless of case and spaces.

**Rate limits:**
- 10 per minute per IP;
- after **5 failed attempts for one reference within 15 minutes**, that reference answers `429` with `Retry-After` (failures from updates count too).

An unknown reference and a wrong mobile number return the same `404`: "No event suggestion matches that reference number and mobile number. Check both and try again."

**Response fields:**
- `reference_no`, `status`, `event_title`, `event_type`, `event_type_option`, `event_type_other`, `barangay`, `purpose`;
- `proposed_date`, `proposed_start_time`, `proposed_end_time`, `proposed_venue`, `expected_attendees`;
- `submitted_at`, `last_updated_at`;
- `documents[]` with `name` and `uploaded_at` only (no links);
- `can_resubmit`, which is `true` only while For Revision;
- `revision_request`, the latest request for information or revision, while For Revision;
- `timeline[]` with `decision`, `status`, `remarks`, `updated_at`, **public entries only**.

**Never included:** organizer contact details, reviewer names, internal notes, internal IDs, file paths.

#### `POST /api/v1/public/event-requests/resubmit`
The requester's update while the request is **For Revision**. Multipart form data. Rate limit: 5 per 10 minutes per IP, plus the per-reference failure lockout above.

| Field | Rule |
|---|---|
| `reference_no`, `contact_number` | Required; verified like tracking (`404` on mismatch) |
| `response_note` | Required, 10–1,000 characters |
| Event fields | Optional: `event_title`, `event_type` (+ `event_type_other`), `purpose`, `proposed_date`, `proposed_start_time`, `proposed_end_time`, `proposed_venue`, `expected_attendees`, `contact_email`. The rules are the same as for submission. The date limits apply only when the date changes, and a blank email keeps the stored one. |
| `barangay_id`, `organizer_name` | **Prohibited** (`422`): they cannot be changed |
| `documents[]` | Optional; existing plus new documents at most 3 |

**Rules:**
- `409` "This suggestion is not waiting for your update." if the request is not For Revision.
- The end time must be after the start time, after merging with the stored request.
- The duplicate rule (and its lock) applies when the title or date changes.

**On success (`200`, the public view):**
- the status returns to For Review;
- a public `resubmitted` history entry records "Requester response: …" and "Changes: …". The purpose and email are recorded only as "updated".

### Staff: citizen concerns

All staff concern endpoints require a Sanctum session, an active account, and a staff role. `ConcernPolicy` decides which records each user may see:
- `administrator` and `authorized_personnel` see every concern.
- `assigned_personnel` see only concerns currently assigned to them (an initial assignment is made during Phase 6 review).

Classification review and the initial assignment are described under "Staff: AI-assisted classification review (Phase 6)". Later status changes belong to Phase 8.

#### `GET /api/v1/staff/barangays`
Every barangay, **including inactive ones**, with `barangay_id`, `barangay_name`, and `status`, for filtering existing concerns. Requires a Sanctum session and a staff role. The public form keeps using the active-only `GET /api/v1/public/barangays`.

#### `GET /api/v1/staff/concerns`
Paginated list, newest first by default (see "Sorting" for `sort`). Contact details are not included.

**Query parameters:**

| Parameter | Rule |
|---|---|
| `status` | one of the five concern statuses |
| `awaiting_review` | `1` or `true` limits the list to `submitted` and `for_review` concerns; `0` or `false` applies no limit |
| `barangay_id` | an existing barangay (inactive ones included) |
| `search` | part of a reference number, up to 40 characters |
| `date_from`, `date_to` | `YYYY-MM-DD`, the **submission** date (`submitted_at`, Asia/Manila), inclusive; `date_to` must not be before `date_from` |
| `from`, `to` | Older names for `date_from` and `date_to`, still accepted. Sending an older name and its new name together is allowed only with the same value; different values are `422`. |
| `per_page` | 5–50 (default 15) |
| `page` | page number |
| `sort` | Optional; `submitted_at`, `status`, `reference_no` (see "Sorting") |

The response is `{ "data": [ … ], "links": { … }, "meta": { "current_page", "last_page", "per_page", "total", "from", "to", … }, "success": true }`.

Each item has `concern_id`, `reference_no`, `status`, `barangay`, `location`, `description_excerpt`, `category`, `office`, `has_attachment`, and `submitted_at`, plus (Phase 6):
- `confirmed`: whether authorized personnel have confirmed a category (`category` and `office` are always the human-confirmed values)
- `ai_status`: `none` (not analysed yet), `suggested`, or `no_suggestion`
- `ai_category`: the latest AI-suggested category name, or `null`

Errors: `401`, `403`, `422` (invalid filter).

#### `GET /api/v1/staff/concerns/{concern}`
Full record for users who pass `ConcernPolicy::view`. Includes:
- `submitter { name, contact_number, contact_email }`
- `attachments[]` with a download `url`; the storage path is never exposed
- every `history` entry, with `updated_by` (staff name or `null` for system entries) and `is_public`. Internal entries (`is_public: false`) record each review decision.
- the human-confirmed decision: `category`, `category_id`, `office`, `classified_at`, `classified_by`, `classification_remarks`
- `ai_recommendation`: the latest AI suggestion, or `null` when no analysis exists (see below)
- `assignment`: the current assignment (`office`, `personnel`, `position`, `confirmed_by`, `assigned_at`), or `null`
- `routing` (automatic routing, staff only): `null` until a person confirms the category; then `{ status, office, problem, message }`:
  - `routed` with the office name;
  - `missing` or `ambiguous` with the code (`ROUTING_MISSING`, `ROUTING_AMBIGUOUS`) and a staff explanation, from the latest internal routing entry;
  - `not_routed` for a category confirmed before automatic routing existed (confirming again routes it).
- `permissions` for the signed-in user:
  - `can_review` and `can_request_analysis`;
  - `can_start_work` and `can_resolve` (Phase 8): `true` only for the current assignee, when that step is next (see `POST /api/v1/staff/concerns/{concern}/status`)

**`ai_recommendation`** is advisory and never edited by review:
- `ai_id`, `result_status` (`completed` / `failed` / `invalid`), `has_suggestion`, `uncertain`
- `category`, `office`, `personnel` (each with its current `status` where relevant), `route_summary`, `reason`, `created_at`
- `reviewed_at`, `reviewed_by`, `review_outcome` (`confirmed` / `modified` / `null`)
- **Reviewers only** (`administrator`, `authorized_personnel`): `unavailable_reason` (`not_configured` / `service_unavailable` / `invalid_response`) and `source` (the provider name). Assigned Personnel receive `null` for both.
- **Never included:** the numeric confidence and the internal error code.

Errors: `401`, `403`, `404` ("The requested resource was not found.").

#### `GET /api/v1/staff/concerns/{concern}/attachments/{attachment}`
Streams the private photo after the same policy check. The route uses scoped bindings: an attachment ID that belongs to another concern is a `404`.

Response headers:
- `Content-Type` (the stored image type)
- `Content-Disposition: inline`
- `X-Content-Type-Options: nosniff`
- `Content-Security-Policy: default-src 'none'; sandbox`
- `Cache-Control: no-store, private`

Errors: `401`, `403`, `404` (including "The attachment file is not available." when the file is missing).

**Private storage.** Photos live on the private `uploads` disk, which is never served directly. Laravel's built-in `/storage/{path}` route is also disabled for the `local` disk (`'serve' => false`), so this permission-checked endpoint is the only way to retrieve a photo.

### Staff: AI-assisted classification review (Phase 6)

The AI only suggests a **category**, chosen from the active categories. The office and personnel come from the configured routing rules (`RoutingConfigurationService`), never from the AI. Authorized personnel confirm or change the suggestion; the AI never classifies, assigns, approves, rejects, resolves, or closes a concern.

**Analysis.** Each public submission queues one `ClassifyConcern` job after its transaction commits; the resident never waits for it. Each final outcome (`completed`, `failed`, or `invalid`) is stored once in `ai_classifications`. A `submitted` concern then moves to `for_review`, with the public history remark "Your concern is now under review." (interim wording pending LGU confirmation). The Claude (Anthropic) classifier is used only when `AI_PROVIDER=anthropic`, `AI_API_KEY`, and `AI_EXTERNAL_CALLS_ENABLED=true` are set; external calls are off by default, and then live analyses are recorded as `failed` / `not_configured` and personnel classify manually. A Claude refusal is reported as `service_unavailable`.

All three endpoints require a Sanctum session, an active account, and the `administrator` or `authorized_personnel` role (`ConcernPolicy::review`). Assigned Personnel and residents get `403`; signed-out requests get the JSON `401`. `POST` needs the CSRF header.

**Automatic routing.** Every confirmation routes the concern by the **confirmed** category (never by the AI suggestion) through `RoutingConfigurationService::municipalDestination()`. Exactly one active municipality-wide rule with an active municipal office routes the category; none is `ROUTING_MISSING` and more than one is `ROUTING_AMBIGUOUS`. The routed office is stored in `concerns.office_id`, the concern stays `for_review`, and no assignment is created. Barangay-specific rules and barangay offices are never used.

#### `GET /api/v1/staff/concerns/{concern}/routing-options?category_id=`
Where a concern of the given **active** category is routed, using the same resolver as the review:
- `routing`: `{ status, problem, message, office, candidates[] }`. `status` is `routed`, `missing`, or `ambiguous`; with a problem, `problem` is the code (`ROUTING_MISSING`, `ROUTING_AMBIGUOUS`), `message` a staff explanation, and `candidates` the competing offices.
- `destinations`: the routed office only, as one entry with `routing_id`, `scope` (`all_barangays`), `office { office_id, office_name, barangay_name: null }`, `default_personnel_id` (a suggestion, only when assignable), and `personnel[]` (`personnel_id`, `full_name`, `position`); empty when routing is missing or ambiguous. The reviewer never chooses an office. The concern's barangay plays no part.

Personnel are listed only when the personnel record, its office, and its account are active, and the account role is `authorized_personnel` or `assigned_personnel`. With no route, the category can still be confirmed, but no one can be assigned. Errors: `422` (missing or inactive category).

#### `POST /api/v1/staff/concerns/{concern}/review`
Saves the reviewer's decision. Body:

| Field | Rule |
|---|---|
| `ai_id` | **required key**; the `ai_id` of the suggestion the reviewer saw, or `null` when there was none |
| `category_id` | required; an active category |
| `office_id` | with `personnel_id`; must be the **routed office** of the confirmed category (any other office is `422`) |
| `personnel_id` | with `office_id`; assignable personnel of that office |
| `remarks` | up to 500 characters; **required when the decision differs from the AI suggestion** |

- **Category only:** confirms the classification. The concern stays (or becomes) `for_review` and can be revised until it is assigned.
- **With office and personnel:** also creates the initial `assignments` row and moves the concern to `assigned`, with the public history remark "Your concern has been assigned to the responsible office."
- **Routing:** every decision routes the confirmed category (see above). Reclassifying before assignment routes again; an earlier office is cleared when the new category has no route. Missing or ambiguous routing adds one internal history entry beginning with the code (`ROUTING_MISSING: …`), not repeated while nothing changed.
- **Confirm and assign with missing or ambiguous routing:** the category and the routing problem are saved (committed), the concern stays `for_review`, no one is assigned, and the response is `422` with `errors.office_id` explaining that routing must be resolved before assignment.
- **What counts as different:** another category, or other personnel when the AI suggested someone. (Since automatic routing the reviewer does not choose the office, so the office is not compared.) Then `review_outcome` is `modified`; a match is `confirmed`. When there was no usable suggestion (no analysis, `failed`, `invalid`, or no category), remarks are optional and `review_outcome` stays `null`.
- The decision is stored on the concern; on the AI row only `reviewed_by`, `reviewed_at`, and `review_outcome` are set. Each decision also adds an internal history entry.
- Runs in one transaction with the concern row locked.

**Assignment integrity (2026-11-21):**
- A concern has at most one current assignment. Besides the check under the concern lock, the database refuses a second one (migration M2); that refusal is answered with the same `409` and nothing is saved.
- With an office and personnel, the office, the personnel record, and the reviewer's and assignee's accounts are locked and checked again under the lock. An account, membership, or office deactivated meanwhile is refused with the usual `422` message, for example "The selected personnel's account is not active."
- A reviewer whose account was deactivated, or who lost the reviewer role, while the request ran gets `403` "Your account can no longer assign concerns." Nothing is saved.

**Routing integrity:** with an office and personnel, the routing rule is locked and checked again; a rule deactivated or changed meanwhile gives `409` "The routing configuration for this category changed. Reload the concern and try again." An office that is inactive or became a barangay office is refused with `422`.

Returns the updated concern detail. Errors: `409` when the concern is already assigned (or past review), or when `ai_id` is not the latest suggestion ("The AI suggestion for this concern has changed. Reload the concern to see the latest suggestion."); `422` for validation, with field messages such as "This office is not a configured routing destination for this category and barangay." or "Only personnel with an Authorized Personnel or Assigned Personnel account can be assigned."

#### `POST /api/v1/staff/concerns/{concern}/ai-analysis`
Queues another analysis. Returns `202` with `{ "queued": true }`. `409` when the AI service is not configured ("The AI service is not configured. Classify this concern manually."), the concern is classified, assigned, or past review, or it already has 3 analyses. Limited to 10 requests per minute per user (`429`).

### Staff: concern status updates (Phase 8)

#### `POST /api/v1/staff/concerns/{concern}/status`
Moves a concern one step along **Assigned → In Progress → Resolved**. Only the **current assignee** may do it (decision D5): `ConcernPolicy::updateStatus` requires all of these:
- the account is active;
- the account role is `authorized_personnel` or `assigned_personnel`;
- the concern's current assignment belongs to this user, through a personnel record (office membership) that is still active.

Administrators and Authorized Personnel who are not the assignee, former assignees, and users whose membership is inactive get `403` ("Only the personnel currently assigned to this concern can update its status."). The permission check runs before validation. `POST` needs the CSRF header.

Body:

| Field | Rule |
|---|---|
| `status` | required: `in_progress` or `resolved` |
| `expected_status` | required: the status the user saw (any concern status) |
| `remarks` | the **resolution remark**: required for `resolved`, 10–1,000 characters after trimming, **shown to the resident** (D6). Refused for `in_progress`. |
| `internal_note` | optional, up to 1,000 characters, **never shown to the resident** |

- **Start work** (`assigned` → `in_progress`) adds a public history entry with the interim wording "The responsible office has started working on your concern."
- **Resolve** (`in_progress` → `resolved`) adds a public history entry with the resolution remark and `is_resolution: true`.
- **Internal note:** when given, a second entry with `is_public: false` and no status change. Staff see it in the concern detail; public tracking never includes it.
- **One transaction:** the concern row is locked, then the assignee's account row, and the assignee check is repeated under the lock. Deadlocks are retried up to 3 times.

Returns the updated concern detail. Errors:
- `409` "This concern was updated in the meantime. Reload it to see its current status." when the status no longer matches `expected_status`;
- `409` "A concern moves from Assigned to In Progress, then to Resolved, one step at a time." for a skipped or backward step;
- `409` "This concern is already resolved. A resolved concern cannot be changed." (reopening is out of scope, D7);
- `422` for validation, for example "Describe how the concern was resolved. The resident will see this.";
- `401`, `403`, `404`.

### Staff: barangay event requests (Phase 7)

All endpoints need a Sanctum session, an active account, and the **`administrator` or `authorized_personnel`** role. The route middleware and `EventRequestPolicy` enforce this. Assigned Personnel and residents get `403`; signed-out requests get the JSON `401`. `POST` needs the CSRF header.

#### `GET /api/v1/staff/event-requests`
Paginated list, newest submission first by default (see "Sorting" for `sort`). Contact details are not included.

| Parameter | Rule |
|---|---|
| `status` | One of `submitted`, `for_review`, `for_revision`, `approved`, `rejected` |
| `awaiting_decision` | `1` or `true` limits the list to Submitted, For Review, and For Revision; `0` or `false` applies no limit |
| `barangay_id` | An existing barangay |
| `search` | Part of a reference number, or of the title (ignoring case), up to 200 characters |
| `date_from`, `date_to` | `YYYY-MM-DD`, the **proposed** date, inclusive; `date_to` not before `date_from` |
| `per_page` | 5–50 (default 15) |
| `page` | Page number |
| `sort` | Optional; `submitted_at`, `proposed_date`, `status`, `event_title` (see "Sorting") |

**Each item:** `event_request_id`, `reference_no`, `event_title`, `event_type`, `organizer_name`, `barangay`, `proposed_date`, `proposed_start_time`, `status`, `last_decision` (the latest public entry), `document_count`, `submitted_at`.

#### `GET /api/v1/staff/event-requests/{eventRequest}`
**Response fields:**
- the full request, with `organizer { name, contact_number, contact_email }`;
- `attachments[]` (with a download `url`);
- `history[]`, each entry with `decision`, statuses, `remarks`, `is_public`, `recorded_by` (the reviewer's name, `Requester`, or `System`), and `updated_at`;
- `latest_history_id`, `allowed_actions[]`, `can_add_note`;
- `same_date[]`: other requests on the same proposed date. **For information only; it never decides a request.**

#### `GET /api/v1/staff/event-requests/{eventRequest}/attachments/{attachment}`
Streams the document.
- **Scope:** an attachment of another request gives `404`, and so does a missing file.
- **How it is sent:** images inline, **PDFs always as `attachment`** (download).
- **Headers:** `Content-Type`, `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, `Cache-Control: private, no-store`.

#### `POST /api/v1/staff/event-requests/{eventRequest}/decision`
Body: `{ "action", "remarks", "expected_history_id" }`. `expected_history_id` is the `latest_history_id` the reviewer saw.

| `action` | Allowed from | New status | `remarks` |
|---|---|---|---|
| `start_review` | submitted | for_review | Optional, up to 1,000 characters |
| `request_information` | submitted, for_review | for_revision | **Required**, 10–1,000 |
| `request_revision` | submitted, for_review | for_revision | **Required**, 10–1,000 |
| `approve` | submitted, for_review | approved (final) | Optional, up to 1,000 |
| `reject` | submitted, for_review, for_revision | rejected (final) | **Required**, 10–1,000 |

**Responses:**
- **`200`:** the updated detail. The decision is recorded with the reviewer and is visible to the requester **without the reviewer's name**.
- **`409`** when the action is not allowed in the current status, or when a newer history entry exists ("This event suggestion changed since you opened it. Reload to see the latest.").
- **`422`** for an unknown action or missing remarks.

The decision runs in a transaction with the request row locked.

#### `POST /api/v1/staff/event-requests/{eventRequest}/notes`
Body: `{ "note" }`, 3–2,000 characters. Adds an **internal note**: decision `internal_note`, `is_public` false, status unchanged.
- Allowed in any status, including Approved and Rejected.
- Never shown to the requester.
- Returns `201` with the updated detail.

### Authentication

#### `GET /sanctum/csrf-cookie`
Provided by Sanctum. Returns `204` and sets the CSRF and session cookies.

#### `POST /api/v1/auth/login`
Authentication: none. Requires the CSRF cookie and the `X-XSRF-TOKEN` header.

**Request body:**

```json
{ "email": "juan@example.gov.ph", "password": "••••••••••••" }
```

The email is trimmed and lower-cased before it is checked.

**Success:** `200`, with the same body as `GET /api/v1/auth/me`. The session ID is regenerated, `users.last_login_at` is updated, and a successful row is written to `login_attempts`.

| Status | When | Message |
|---|---|---|
| 422 | A field is missing or invalid | Field errors under `errors.email` / `errors.password` |
| 422 | The email is unknown or the password is wrong | `errors.email`: "The email address or password is incorrect." (the same message in both cases) |
| 403 | The password is correct but the account is inactive or locked | "This account is not active. Contact the LGU administrator." |
| 403 | The password is correct but the role is not a staff role | "This sign-in is for authorized LGU and barangay personnel only." |
| 429 | 5 failed attempts for the same email and IP within 60 s | "Too many sign-in attempts. Try again in N seconds." plus a `Retry-After` header |
| 429 | More than 20 sign-in requests from one IP per minute | `throttle:login` limiter |
| 429 | 10 failed attempts for the same email (letter case ignored) from any IP within 15 minutes | Same message and `Retry-After`. Unregistered addresses are counted the same way, so this does not reveal whether an account exists. A successful sign-in clears the count. |
| 400 | The request did not come from a configured frontend origin | "Sign-in is only available from the BarangayAssist web application." |
| 419 | The CSRF token is missing or expired | The frontend refreshes the CSRF cookie and retries once |

Every attempt, successful or not, is recorded in `login_attempts` with the email, IP, and outcome.

#### `POST /api/v1/auth/logout`
Authentication: Sanctum session. Ends the session, invalidates it, and rotates the CSRF token.

```json
{ "data": { "signed_out": true }, "success": true }
```

Errors: `401` when not signed in.

#### `GET /api/v1/auth/me`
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

#### `GET /api/v1/staff/overview`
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
    "configuration": { "barangays": 36, "categories": 5, "offices": 0, "personnel": 0, "routing_destinations": 0, "staff_accounts": 1 },
    "ai_service_configured": false
  }
}
```

`ai_service_configured` (Phase 6) is a boolean for administrators and `null` for other roles. No setting value is ever returned.

Errors: `401` when not signed in; `403` for other roles.

### Administrative configuration (Phase 5)

Every endpoint below requires a Sanctum session, an active account, and the **`administrator`** role. Each record type also has an administrator-only policy.

- Other roles get `403`; signed-out requests get the JSON `401`.
- `POST` and `PATCH` need the CSRF header.
- **There are no delete endpoints.** Records are deactivated with `PATCH {"status": "inactive"}` (accounts use `account_status`), which keeps history intact.
- **Paginated lists** (`offices`, `users`, `personnel`, `routing-destinations`) accept `search`, `status`, `page`, and `per_page` (5–100, default 25), and return `data`, `links`, and `meta`. What `search` matches on each list is shown in "List filters and pagination". They also accept `sort` (see "Sorting").
- **`status` filter values per list:** `users` accepts `active`, `inactive`, or `locked`; every other list accepts only `active` or `inactive`. Any other value is a `422`.
- **`categories` and `barangays`** return every matching record without pagination. Valid `page` and `per_page` values are accepted but have no effect; out-of-range values return HTTP 422.

#### `GET /api/v1/admin/lookups`
Options for the configuration forms: `roles` (with `assignable`, true only for `authorized_personnel` and `assigned_personnel`), `barangays`, `categories`, `offices`, `staff_accounts`, and `personnel`. Every record includes its status. The response never includes password data.

#### Offices: `GET` / `POST /api/v1/admin/offices`, `PATCH /api/v1/admin/offices/{office}`

| Field | Rules |
|---|---|
| `office_name` | 2–150 characters; unique within its barangay, or among municipal offices (case-insensitive) |
| `barangay_id` | `null` for a municipal office or operational group; a new link must be an active barangay; cannot change once the office has personnel or routing rules |
| `description` | optional, up to 255 characters |
| `status` | `active` or `inactive` |

- **List filter:** `barangay` (`municipal` or a barangay ID).
- **Response:** includes `level` (`municipal` or `barangay`), `active_personnel_count`, and `active_routing_count`.

#### Staff accounts: `GET` / `POST /api/v1/admin/users`, `PATCH /api/v1/admin/users/{user}`, `POST /api/v1/admin/users/{user}/password`

- **Create:**
  - `full_name` (2–150 characters)
  - `email` (unique, lower-cased)
  - `role`: **only** `authorized_personnel` or `assigned_personnel`
  - `password` and `password_confirmation` (at least 12 characters, stored as bcrypt)
- **Update:** `full_name`, `email`, `role` (same two roles), `account_status` (`active`, `inactive`, or `locked`). A password cannot be changed here.
- **Password reset:** `password` and `password_confirmation`. Returns `{"password_reset": true}`; the password is never echoed. **All existing sessions of that account are ended** in the same transaction, so any device that was signed in must sign in again. Other users' sessions are not affected.
- **Administrator and resident accounts are read-only.** `PATCH` and password reset return `403`, before validation, including for the signed-in administrator's own account. Administrators are created only with `php artisan barangayassist:create-admin`.
- **List:** filter by `role`. Each account includes `editable`, `is_current_user`, and its office links. The response never includes password data.
- **Effect of deactivation:** changing an active account to `inactive` or `locked` **ends all of its sessions**. Its next request is a `401` (signed out), and signing in again is refused with `403` "This account is not active." Other edits (name, email, role, or setting the status it already has) keep existing sessions. Sessions are ended only with the `database` session driver, which is the configured default.

#### Personnel: `GET` / `POST /api/v1/admin/personnel`, `PATCH /api/v1/admin/personnel/{personnel}`

- **Create:** `user_id` (an active staff account: administrator, authorized personnel, or assigned personnel), `office_id` (an active office), `position` (2–120 characters). There can be only one record per account and office.
- **Update:** `position` and `status` only. `user_id` and `office_id` cannot change; to move someone, deactivate the record and create a new one. Reactivation requires an active account and office.
- **List filter:** `office_id`.

#### Routing destinations: `GET` / `POST /api/v1/admin/routing-destinations`, `PATCH /api/v1/admin/routing-destinations/{routingDestination}`

| Field | Rules |
|---|---|
| `category_id` | required; active for new or changed links |
| `office_id` | required; active for new or changed links |
| `barangay_id` | must be empty: rules apply to **every barangay**. A barangay scope is refused (`422`). |
| `personnel_id` | optional default personnel; must be active, have an active account, and belong to the rule's office |
| `notes` | optional, up to 255 characters |
| `status` | `active` or `inactive` |

- **Municipal offices only:** a barangay office is refused as a destination (`422`), also when an old rule pointing to one is reactivated.
- **One active rule per category:** creating, activating, or moving a rule into a category that already has an active municipality-wide rule is refused (`422`, naming that rule). The check is repeated inside a transaction that locks the category row, so two administrators cannot both succeed. Deactivating a rule is always allowed.
- **Uniqueness:** one rule per category and office (active or not), including the every-barangay case that MySQL's unique index does not cover.
- **Legacy barangay-specific rules** (`legacy: true`): kept for review, never used for routing. Only `notes` and deactivation are accepted; reactivating them or changing their category, office, barangay, or default personnel is refused (`422`). Nothing is deleted.
- **Default personnel:** only a suggestion shown to the reviewer; it never creates or changes an assignment.
- **List filters:** `category_id`, `office_id`, `barangay` (`all` for municipality-wide rules, `legacy` for legacy barangay-specific rules, or a barangay ID), and `search`, which matches the category name or the office name.
- **Response:** includes `scope`, `legacy`, `barangay.status`, `usable`, and `default_personnel.usable`. A rule is `usable` when it is active and municipality-wide and its category and its (municipal) office are active. Whether it routes also requires it to be the only one (see coverage).

#### `GET /api/v1/admin/routing-destinations/coverage`
One row per category: `routing_status` (`routed`, `missing`, `ambiguous`), `offices[]` (the routed office, or the competing ones), `assignable_personnel` (in the routed office; `null` when not routed), `legacy_barangay_rules` (active legacy rules to review), and, for older clients, `all_barangay_rules` (usable municipality-wide rules) and `covered` (true only when routed). The older `barangay_specific_rules` field was replaced by `legacy_barangay_rules`.

#### `GET /api/v1/admin/routing-destinations/preview?category_id=&barangay_id=`
Where a concern of this category is routed, using the same resolver as the review: one entry when routed, none when routing is missing, and several when it is ambiguous (then nothing is routed). Entries are always municipality-wide (`scope` `all_barangays`) and never barangay offices. Each entry includes the default personnel when it is usable. `barangay_id` is still accepted and validated for older clients, but **ignored**: routing is the same for every barangay.

#### Concern categories: `GET` / `POST /api/v1/admin/categories`, `PATCH /api/v1/admin/categories/{category}`
- **Fields:** `category_name` (2–120 characters, unique regardless of case), `description` (up to 255), `status`.
- **Response:** includes `active_routing_count` and `concern_count`.
- **Deactivation:** removes the category from coverage and from future routing and classification choices.

#### Barangays: `GET` / `POST /api/v1/admin/barangays`, `PATCH /api/v1/admin/barangays/{barangay}`
- **Fields:** `barangay_name` (2–120 characters, unique regardless of case), `status`.
- **Response:** includes `office_count` and `concern_count`.
- **Deactivation:** removes the barangay from `GET /api/v1/public/barangays` and from new configuration links.

## Planned (not yet implemented)

Reassignment (out of scope for this release, decision D12), automatic personnel assignment, workload dashboards, and reports (Phase 8) will be documented here when they are built. See `REQUIREMENTS_SPECIFICATION.md`. No external AI provider endpoint and no notifications (email or SMS) exist.
