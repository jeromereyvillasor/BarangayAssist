# Development Notes

The source of truth for requirements is the revised research documentation (`BarangayAssist_Revised_Draft`, Chapters 1–3). These notes track implementation progress against it.

## Phase status

| Phase | Scope | Status |
|---|---|---|
| 1 | Requirements review and project foundation | **Complete** (moved to Laravel on 2026-11-03, see below) |
| 2 | UI/UX design system and public landing page | **Complete.** Tokens, core components, landing page, and the staff workspace layout. |
| 3 | Database and core backend (authentication, authorization) | **Complete** (2026-11-03). Sanctum cookie sign-in, logout, current user, rate limiting, attempt logging, role-protected routes, the Staff Login page, and the staff dashboard. Record-level policies arrive with the first record endpoints (Phase 4). |
| 4 | Concern management (submission, reference numbers, tracking) | Pending |
| 5 | AI integration and the human review screen | Pending |
| 6 | Routing, assignment, and configuration modules | Pending |
| 7 | Event request management | Pending |
| 8 | Status management and summary reports | Pending |
| 9 | Testing and ISO/IEC 25010 evaluation preparation | Pending |

## Backend migration: native PHP to Laravel (2026-11-03)

The project owner made Laravel the official backend framework, replacing the original native PHP instruction. The React frontend is unchanged apart from its API proxy target.

**What was done, in order**

1. The native PHP version was committed to git (`3cdb32f` on `main`). The work continued on branch `laravel-migration`.
2. `barangayassist_db` was backed up with `mysqldump` to `database-backups/` (git-ignored).
3. Composer was updated from 2.9.4 to 2.11.1 to clear 9 security advisories. `extension=zip` was enabled in Laragon's PHP 8.4 `php.ini`; the original was saved as `php.ini.bak-2026-11-03`.
4. Laravel 13.39 and Sanctum 4.3 were installed.
5. **Baseline migrations.** One migration was written per existing table (17 in total). Each extends `App\Support\Database\BaselineMigration`:
   - `up()` creates the table only if it is missing.
   - `down()` refuses to run, so `migrate:rollback` cannot drop tables that hold records.
6. **Schema proof.** The migrations were run into a scratch database, `barangayassist_db_verify`. `SHOW CREATE TABLE` was compared for all 17 tables against the live database, and every one was identical (types, enums, defaults, indexes, foreign key names, charset).
7. **Rollback guard proof.** On the scratch database, `migrate:rollback` stopped at the first baseline table, and every table survived.
8. **Live database.** `php artisan migrate` was run on `barangayassist_db`. The baseline migrations were recorded without changes. Laravel's own tables were added: `migrations`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `sessions`, and `personal_access_tokens`.
9. **Seeding.** `php artisan db:seed` was run on the live database. `CHECKSUM TABLE` for `roles`, `barangays`, `concern_categories`, and `users` was identical before and after. Counts remain 4 / 36 / 5 / 0 and IDs are unchanged.
10. **Endpoints.** The three native endpoints were rebuilt as Laravel controllers with API resources, keeping the same `{ success, data }` envelope. `GET /api/auth/me` was added as the first Sanctum-protected route.
11. **Admin script.** `bin/create-admin.php` was replaced by `php artisan barangayassist:create-admin`, with hidden, confirmed password input.
12. **Old files removed.** The native PHP backend files and `schema.sql` / `seed.sql` were removed; they remain in git history.

**Rule for the live database:** never run `migrate:fresh`, `migrate:refresh`, `db:wipe`, `DROP DATABASE`, or `TRUNCATE`.

## Phase 3 — authentication and core backend (2026-11-03)

**No schema change was needed.** `login_attempts` (email, IP, succeeded, attempted_at) and `users.last_login_at` already existed.

- **Backend**
  - `POST /api/auth/login`, `POST /api/auth/logout`, `GET /api/auth/me`, and `GET /api/staff/overview`, protected by `auth:sanctum`, `active`, and `role:` middleware.
  - `LoginRequest` validates the input. `AuthService` handles the credential check, a timing-equalised check for unknown emails, the account status and role gates, session regeneration, `last_login_at`, and attempt logging.
  - Rate limits: 5 failures per email + IP per 60 s (in `AuthService`), plus 20 requests per IP per minute (`throttle:login`).
  - `StaffOverviewService` returns real counts scoped by role.
- **Error format fix.** Specific 403 messages ("This account is not active.") are now preserved; framework-default messages still fall back to a generic one. CSRF failures (419) now return a readable message.
- **Frontend**
  - The Staff Login page uses React Hook Form and Zod. It maps server field errors onto the form, shows account-status and rate-limit messages, and only redirects to `/staff…` paths.
  - The auth store (Zustand) checks the session once. The Axios client fetches the CSRF cookie, retries once on 419, and reports 401s to the store.
  - `ProtectedRoute` handles loading, error, sign-in redirect, and role-denied states.
  - `StaffLayout` has a sidebar on desktop and a menu on mobile, and lists only the modules that exist.
  - The dashboard shows real counts with honest empty states, and a configuration-readiness table for administrators.
- **Verification**
  - `php artisan test`: 32 tests, 130 assertions, all pass.
  - Real HTTP flow, tested against a temporary instance on a scratch SQLite database (not `barangayassist_db`): CSRF → wrong password 422 → sign-in 200 → me / overview 200 → logout → me 401 → 5 failures → 429 with `Retry-After`.
  - Against the running servers: 401 / 419 / 422 / 204 responses checked, with no `login_attempts` rows written.
  - Login page rendered at 1440px and 600px; `/staff` redirects to sign-in when signed out.

## Phase 1 — foundation (2026-11-03)

- Environment: PHP 8.4.12, MySQL 8.4.3 (port 3306, `root`, empty password, verified), Node 24.15, npm 11.12, Composer 2.11.1, Git 2.54.
- Frontend: Vite + React 19 + TypeScript, with Tailwind CSS v4 via `@tailwindcss/vite`. All required libraries are installed.
- Design system: color, typography, and radius tokens. Components: Button, ButtonLink, Badge, Field, Input, Select, Textarea, DataTable, Alert, Modal, ConfirmDialog, Toaster, EmptyState, PageHeader, and Container.
- Public landing page: home, about, how it works, citizen concerns, event requests, coverage (live barangay list from the API), contact, and the quick-track panel.
- Verification: `php artisan test` passes 17 tests with 57 assertions. `npm run build` and `oxlint` are clean.

## Architectural decisions

1. **Same-origin API through the Vite proxy.** The browser calls `/api/*` and `/sanctum/*` on `localhost:5173`, and Vite forwards them to `php artisan serve` on `127.0.0.1:8000`. Sanctum's session and `XSRF-TOKEN` cookies therefore work without CORS. In production, the built frontend and the API should be served from the same host.
2. **Sanctum SPA (cookie) authentication** rather than bearer tokens. The session cookie is HttpOnly, so an XSS bug cannot read it. CSRF is enforced through `XSRF-TOKEN` / `X-XSRF-TOKEN`, which Axios sends automatically (`withXSRFToken`). `personal_access_tokens` exists because Sanctum ships it, but it is not used.
3. **Laragon's Apache is blocked from the Laravel project.** Laragon serves all of `C:\laragon\www`, which contains this project. `backend/.htaccess` (`Require all denied`) prevents `.env`, `storage/`, `vendor/`, and source files from being downloaded. The API is served only by `php artisan serve`. See the known issue about the brief exposure during the migration.
4. **The User model is mapped to the existing schema.** The primary key is `user_id`, `$authPasswordName = 'password_hash'` (with a `hashed` cast), and there is no remember token. Laravel's default users migration was removed.
5. **One JSON envelope everywhere.** Successes look like `{ success: true, data }`. Every API exception is rendered in `bootstrap/app.php` as `{ success: false, message, errors? }` with the correct status code (401, 403, 404, 405, 419, 422, 429, 500). Exception details appear only in local debug mode.
6. **Authorization is enforced on the server.** The `role:<keys>` middleware (`EnsureUserHasRole`) restricts routes by role, and `active` (`EnsureAccountIsActive`) rejects deactivated or locked accounts. Policies will add record-level checks from Phase 3.
7. **Idempotent seeders.** Roles use `updateOrCreate`, because the roles are defined by the system. Barangays and categories use `firstOrCreate` keyed on the name, so re-seeding adds missing rows but never overwrites changes an administrator has made, such as status or description.
8. **AI suggestion and human decision are stored separately.** `ai_classifications` stores the original AI output and is never overwritten. `concerns.category_id` and `concerns.office_id` hold the final human-confirmed values, together with `classified_by` and `classified_at`. A failed AI call is stored with `result_status = 'failed'`.
9. **Routing destinations are a supporting table** mapping category to office and optionally default personnel, per barangay or municipality-wide (Figure 3.11). The AI may only recommend active rows from this table.
10. **Assignment history.** Re-assigning a concern adds a new `assignments` row and clears `is_current` on the old one.
11. **Reference numbers** use the format `BA-C-YYYY-NNNNN` for concerns and `BA-E-YYYY-NNNNN` for event requests. They come from `reference_sequences` inside a transaction (`lockForUpdate`) and are backed by `UNIQUE` constraints.
12. **No seeded accounts.** Administrators are created with `php artisan barangayassist:create-admin`. The test `UserFactory` gives every user a random password.
13. **Guest submission by default.** Residents submit and track with a reference number and verification information. The `resident` role is reserved for optional accounts.

## Database modifications relative to the documented ERD

| Change | Reason |
|---|---|
| Added `routing_destinations` | Required for the routing destinations admin function (Figure 3.11) |
| Added `event_request_attachments` | "Supporting documents when required" for event requests |
| Added `login_attempts` | Login attempt protection |
| Added `reference_sequences` | Collision-free reference number generation |
| `concerns`: added `office_id`, `classified_by`, `classified_at`, `classification_remarks`, `submitter_name`, `contact_number`, `contact_email` | Records the final human routing decision and the reviewer's identity, and splits contact information |
| `ai_classifications`: added `result_status`, `provider`, `model`, `suggested_office_id`, `suggested_personnel_id`, `error_message`, `review_outcome`, `created_at` | Validated foreign keys for suggestions, an honest failure record, and the audit trail |
| `assignments`: added `remarks`, `is_current` | Preserves assignment history |
| `concern_status_history`: added `is_resolution`, `is_public` | Marks resolution notes and controls what residents see |
| `event_requests`: `event_date` split into `proposed_date`, `proposed_start_time`, `proposed_end_time`; `venue` renamed `proposed_venue` | Matches the "proposed date and time / venue" wording in Chapter 3 |
| `event_request_history`: added `previous_status`, `new_status` | Full status history alongside the decision |
| `roles.role_key` | Stable identifier for permission checks |
| Laravel framework tables (`migrations`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `personal_access_tokens`) | Required by Laravel and Sanctum |

## Items requiring LGU confirmation (kept configurable)

- The official barangay list. The 36 seeded names must be verified against the PSA/LGU list.
- The participating offices, personnel, and routing rules. None are seeded.
- The concern categories. The seed uses the five from Figure 3.11.
- The event types, the required event request fields, and when supporting documents are mandatory.
- The tracking verification factor. The current plan is reference number plus the contact number used at submission.
- Whether residents may optionally create accounts.
- The AI provider and model selection.
- Public contact details for the barangay halls and the Municipal Hall.

## Known issues / notes

- **Brief exposure during the migration (resolved).** For about 15 minutes after the Laravel project was copied into `backend/`, Laragon's Apache served its files, including `.env`, before `backend/.htaccess` was added. `APP_KEY` was regenerated afterwards. No user data, sessions, or secrets other than the key existed at the time, and the database password is empty locally.
- **Empty leftover folder.** `backend-laravel/` may still exist as an empty folder, because a Windows file handle (likely the editor's indexer) blocked its removal. It contains no files and is git-ignored. Delete it after closing VS Code.
- **Scratch database.** `barangayassist_db_verify` was created to prove the migrations match. It is not used by the application. Delete it in phpMyAdmin whenever convenient; the migration rules prohibit Claude from dropping databases.
- **Narrow-width screenshots.** Headless Edge enforces a minimum window width of about 500px, so screenshots below that appear cut off. A 600px render was verified; phone widths will be checked in device emulation during Phase 9.
- **Fonts.** The Inter font loads from Google Fonts, with a system sans-serif fallback when offline.
- **Placeholder routes.** `/concerns/submit`, `/concerns/track`, `/event-requests/submit`, and `/event-requests/track` show a clearly labelled "module not yet available" page.
- **Bundle size.** The production JS bundle is 532 kB (168 kB gzipped), just over Vite's 500 kB advisory. Route-level code splitting should be added once the staff modules grow.
- **The dashboard was not rendered visually** with a real signed-in session. Its API is covered by the tests and the HTTP checks above; the page itself needs checking in the browser after the first real sign-in.

## API changes

- Phase 1: `GET /api/health`, `GET /api/public/barangays`, `GET /api/public/categories`.
- Laravel migration: the same three endpoints with the same envelope, plus `GET /api/auth/me` (Sanctum) and `GET /sanctum/csrf-cookie`. See `docs/API_DOCUMENTATION.md`.
