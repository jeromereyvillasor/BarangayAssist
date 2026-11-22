# Architecture

This document describes BarangayAssist **as it is currently implemented**. The current state is:
- Phases 1–6 are committed.
- Phase 7 (event requests) is implemented and committed (`9c74b80`).
- Phase 8 is in progress:
  - the concern status lifecycle (Assigned → In Progress → Resolved, by the current assignee) is merged (pull request #9);
  - assignment integrity is merged (pull request #10). `ConcernReviewService` is the only code that creates assignments, and the database guard M2 allows one current assignment per concern;
  - automatic municipal routing is implemented on `feature/automatic-routing`:
    - **Responsibilities:** the AI suggests a category; a person confirms it; `RoutingConfigurationService::municipalDestination()` (returning a `RoutingDecision`) decides the office; a reviewer chooses personnel of that office.
    - **One resolver** for the review, the AI suggestion, the reviewer's routing options, and the administrator preview and coverage.
    - **Lock order in an assignment:** the concern row, then the routing rule, then the office, the personnel record, and the accounts by ascending `user_id`. Administrator rule saves lock the category row before the rule.
  - automatic personnel assignment, dashboards, and reports are not implemented yet; see `REQUIREMENTS_SPECIFICATION.md`.

The system has been run only in local development (Laragon on Windows); **no production deployment has been done yet**. Deployment as one origin (Laravel serving the API and the built React app from `public/`) is prepared and rehearsed: see [DEPLOYMENT.md](DEPLOYMENT.md).

## Layers

| Layer | Technology | Responsibility |
|---|---|---|
| Presentation | React 19, TypeScript, Vite, Tailwind CSS v4 (`frontend/`) | Public pages (landing, concern and event request submission and tracking), the staff workspace, and administrative configuration |
| Application | Laravel 13 on PHP 8.4 (`backend/`) | REST API under `/api/v1` (with `/api` as a deprecated alias): authentication, role permissions, validation, the concern and event request workflows, AI-assisted classification, and file handling |
| Data | MySQL 8.4 (`barangayassist_db`), private file storage | 25 tables (including Laravel's framework tables) and uploaded files on a private disk |

The research document describes a "PHP and MySQL" application. The project owner chose Laravel as the PHP framework on 2026-11-03; see `DEVELOPMENT_NOTES.md`.

## How a request flows

1. **The browser talks only to the Vite dev server** (`http://localhost:5173`). Vite forwards `/api/*` and `/sanctum/*` to Laravel (`http://127.0.0.1:8000`), so the browser stays on one address and cookie authentication works without CORS.
2. **Sanctum SPA authentication.** Staff sessions use cookies: the frontend calls `GET /sanctum/csrf-cookie`, then `POST /api/v1/auth/login`. The session is stored in the `sessions` table. Every state-changing request carries the `X-XSRF-TOKEN` header; without it, Laravel answers `419`.
3. **Middleware.** Signed-in routes pass through `auth:sanctum`, then `active` (`EnsureAccountIsActive`, which refuses inactive or locked accounts), then `role:<keys>` (`EnsureUserHasRole`).
4. **Form requests** validate input, and for staff actions also check permission in `authorize()`, before any business logic runs.
5. **Policies** (`app/Policies`) decide record-level access, for example `ConcernPolicy` and `EventRequestPolicy`.
6. **Services** (`app/Services`) hold the business logic and run their writes in database transactions, using row locks where two people could act at the same moment.
7. **Versioning.** `routes/api.php` is served under `/api/v1`, the official prefix, and under the deprecated `/api` alias, which adds `Deprecation` and `Link` headers (`App\Http\Middleware\DeprecatedApiAlias`). There is one set of routes and controllers; see "Versioning" in `API_DOCUMENTATION.md`.
8. **API resources** (`app/Http/Resources`) shape every response. Successful responses use `{ "success": true, "data": … }`. Every error is rendered in `bootstrap/app.php` as `{ "success": false, "message": …, "errors"?: … }` with the right status code.

## Backend structure (`backend/app`)

| Folder | Contents |
|---|---|
| `Http/Controllers/Api` | `Public/` (concern and event request submission and tracking), `Staff/` (concerns, AI review, event requests, overview), `Admin/` (configuration), plus authentication and health |
| `Http/Requests` | Form requests, grouped as `Concerns`, `EventRequests`, `Staff`, `Admin`, `Auth` |
| `Http/Middleware` | `EnsureAccountIsActive`, `EnsureUserHasRole`, and `DeprecatedApiAlias` (global: adds the `Deprecation` and `Link` headers to responses under the deprecated `/api` alias) |
| `Http/Resources` | Public and staff resources. Public resources never contain contact details, staff names, internal remarks, or AI data. |
| `Policies` | Record-level permissions (concerns, event requests, configuration records) |
| `Services` | `AuthService`, `AttachmentStorageService`, `ReferenceNumberService`, `RoutingConfigurationService`, `SessionTerminationService`, `StaffOverviewService` |
| `Services/Concerns` | Concern submission, tracking, AI classification, human review |
| `Services/EventRequests` | Event request submission, tracking, requester updates, decisions, internal notes, the duplicate guard |
| `Services/Ai` | The AI classifier interface and its two implementations (see below) |
| `Jobs` | `ClassifyConcern` (queued AI analysis) |
| `Console/Commands` | `barangayassist:create-admin`, `barangayassist:create-staff`, `barangayassist:classify-pending` |
| `Support` | `ApiVersion` (the `/api/v1` prefix, the legacy alias, and its deprecation date), `PhoneNumber` (Philippine mobile number normalization), `Database/BaselineMigration` |

Outside `app`:
- **`backend/routes/api.php`:** every API route, without a version prefix; `bootstrap/app.php` serves it under `/api/v1` and the deprecated `/api` alias.
- **`backend/database/factories`:** test-only model factories. Production code never uses them.

**Configuration:**
- Project settings (upload limits, rate limits, the AI section and the event request section) are in `backend/config/barangayassist.php`.
- Values that may need tuning are read from environment variables. `backend/.env.example` lists them by name only.

## Frontend structure (`frontend/src`)

| Folder | Contents |
|---|---|
| `routes` | `AppRouter.tsx` (public and staff routes) and `ProtectedRoute.tsx` (role guard) |
| `layouts` | `PublicLayout`, `StaffLayout` (navigation filtered by role) |
| `pages/public`, `pages/concerns`, `pages/event-requests` | Public pages |
| `pages/personnel` | Staff dashboard, concern list and detail, event request list and detail |
| `pages/admin` | The six administrator configuration pages |
| `components` | Shared UI (`common`, `forms`, `feedback`, `tables`, `layout`) and feature components (`admin`, `concerns`, `eventRequests`) |
| `services` | API clients (Axios), one per area |
| `store` | Zustand stores for authentication and toast messages |
| `types`, `utils` | API response types, labels, formatting, phone-number check |

**Routes and page loading:**
- Administrator configuration pages and the event request review pages are **loaded on demand**. Their code is requested only after the role check passes.
- Forms use React Hook Form with Zod for immediate feedback. The server validates everything again and is the authority.

## Concern and event request workflows are separate

The two workflows use separate tables, models, services, controllers, and pages. They share only general utilities:
- the phone-number helper and the reference-number generator (`BA-C-…` for concerns, `BA-E-…` for event requests);
- the private upload disk and the JSON response format;
- the authentication and role middleware.

**AI is used only for concerns. It never approves, rejects, or decides anything.**

## AI-assisted classification

- **Interface:** `App\Services\Ai\Contracts\ConcernClassifier`.
  - `UnconfiguredClassifier` is the default, used whenever no provider is configured. Every analysis is recorded as `failed` / `not_configured`, and personnel classify the concern manually.
  - `FakeClassifier` is bound only when `APP_ENV=testing` and `AI_PROVIDER=fake`, for automated and isolated tests.
  - `ClaudeClassifier` (Anthropic Claude, official PHP SDK) is bound only when `AI_PROVIDER=anthropic`, `AI_API_KEY` is set, and `AI_EXTERNAL_CALLS_ENABLED=true`. The switch is off by default, and real resident data needs Data Protection Officer approval (D15) first.
- **Claude request:** model `claude-opus-5-5` (or `AI_MODEL`), low effort, a JSON schema that allows only the active category IDs or `null`, then `ClassifierResponseValidator`. The SDK sends through a Guzzle client that enforces `AI_TIMEOUT_SECONDS` and `AI_CONNECT_TIMEOUT_SECONDS` (the SDK's own timeout option is advisory only), with SDK retries off and tracing disabled.
- **Failures:** timeouts, connection errors, 429 and 5xx throw `TransientClassifierException` and the job retries; other HTTP errors, refusals and unusable answers are recorded as failed or invalid. Unexpected errors are rethrown with the original class name only, so the API key cannot reach a log through a stack trace.
- **How it runs:** a public submission queues one `ClassifyConcern` job after its transaction commits. A queue worker (`php artisan queue:work`) processes it; the job holds only the concern ID and reads the description and settings when it runs, so restart the worker (`php artisan queue:restart`) after changing `.env`.
- **What the AI may choose:** only a category from the active categories. The office and personnel come from the configured routing rules (`RoutingConfigurationService`), never from the AI.

## Files

- Resident photos (concerns) and supporting documents (event requests) are stored on the private `uploads` disk. Its default root is `backend/storage/app/private/uploads`; `UPLOADS_ROOT` overrides it.
- Stored file names are random UUIDs.
- Files are never served from `public/`. Staff download them through permission-checked controllers that send `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, and `Cache-Control: private, no-store`.

## Background processing and caching

- **Queue:** the database driver (`jobs` table). Only the AI analysis job uses it. Without a worker, jobs wait and concerns stay Submitted; manual review still works.
- **Cache:** the database store (`cache` and `cache_locks` tables). It is used by rate limiting and by the event request duplicate lock.

## Local development only

- `backend/.htaccess` denies all direct web access, because Laragon's Apache serves `C:\laragon\www`.
- The API is served by `php artisan serve`, and the frontend by `npm run dev`.
- Deployment configuration is prepared (`deploy/`, [DEPLOYMENT.md](DEPLOYMENT.md)): SPA fallback route (`SpaController`), security headers, queue cron through the scheduler, production `.env` template. HTTPS, the host web server, and backups are verified only once deployed.
