# BarangayAssist

**BarangayAssist: A Web-Based Citizen Concern and Barangay Event Suggestion Management System with AI-Assisted Classification and Routing for the Municipality of Bongabong, Oriental Mindoro**

Application Development and Emerging Technologies / Web Systems and Technologies 2 project, Bachelor of Science in Information Technology, Mindoro State University – Bongabong Campus.

**Client:** Local Government Unit (LGU) of Bongabong, Oriental Mindoro
**Intended coverage:** all barangays of the Municipality of Bongabong (configurable)

## In plain language

BarangayAssist is a website where residents can report a community concern (such as a broken streetlight or uncollected garbage) or suggest a barangay event to be evaluated. No account is needed. Each submission gets a **reference number**, which the resident uses with their mobile number to follow its progress online.

LGU and barangay personnel sign in to a staff workspace to review these submissions. For concerns, the system can suggest a category with AI assistance, but **a person always makes the decision**. Event requests are **never** decided by AI: authorized personnel approve them, reject them with a reason, or ask the requester for more information.

Many details, such as the event types, date limits, and the wording shown to residents, are **interim placeholders** until the LGU confirms them.

## What is implemented

| Area | Status |
|---|---|
| Public concern submission (with photo) and tracking | Implemented (Phase 4) |
| Staff authentication, roles, dashboard | Implemented (Phase 3) |
| Administrative configuration: offices, staff accounts, personnel, routing destinations, categories, barangays | Implemented (Phase 5) |
| AI-assisted concern classification, human review, initial assignment | Implemented (Phase 6). Claude (Anthropic) is integrated but **external calls are off by default** (`AI_EXTERNAL_CALLS_ENABLED=false`); until it is switched on, staff classify concerns manually. See "AI classification (Claude)". |
| Barangay event suggestions: submission (with documents), tracking, submitter updates, staff review, decisions, internal notes. Shown to users as "Event Suggestions"; the code, API paths (`/event-requests`), and tables keep the original `event_request` names for compatibility | Implemented (Phase 7, commit `9c74b80`) |
| Concern status updates after assignment (In Progress, Resolved) by the current assignee, with a public resolution remark and private internal notes | Implemented (Phase 8, part 1, branch `feature/concern-status-lifecycle`) |
| Automatic municipal routing of the human-confirmed category (one municipal office per category; missing or ambiguous routing blocks assignment; office hidden from residents until assignment) | Implemented (Phase 8, branch `feature/automatic-routing`). Before deploying, run the read-only audit `backend/tests/Manual/mysql/routing-audit.sql` on the live database. |
| Automatic personnel assignment, workload dashboards, reports | **Not implemented** (Phase 8, specified in `docs/REQUIREMENTS_SPECIFICATION.md`) |
| Reassignment, reopening resolved concerns | **Out of scope** for this release (decisions D12, D7) |
| Email or SMS notifications | **Not implemented** |
| ISO/IEC 25010 evaluation, user-acceptance testing | **Not done** |

The AI component is advisory only. It never approves, rejects, assigns, or resolves anything, and it is not used for event suggestions.

## Technology stack

| Layer | Technology |
|---|---|
| Frontend | React 19, TypeScript, Vite, Tailwind CSS v4, React Router, Zustand, Axios, React Hook Form, Zod, date-fns, Lucide React. Recharts is installed but not used yet. |
| Backend | Laravel 13 REST API, Eloquent ORM, Laravel Sanctum (SPA cookie authentication) |
| Database | MySQL 8.4 (InnoDB, utf8mb4), managed with phpMyAdmin |
| Local environment | Laragon on Windows (PHP 8.4, MySQL 8.4, Composer) |

React handles the user interface only. All business rules and permissions are enforced by Laravel. See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Repository layout

```
Final_BarangayAssist/
├── backend/                     Laravel 13 API
│   ├── app/
│   │   ├── Console/Commands/    create-admin, create-staff, classify-pending
│   │   ├── Http/Controllers/Api/ Public, Staff, Admin controllers
│   │   ├── Http/Middleware/     role and active-account checks, deprecated /api alias headers
│   │   ├── Http/Requests/       form request validation
│   │   ├── Http/Resources/      API response shapes
│   │   ├── Jobs/                ClassifyConcern (queued AI analysis)
│   │   ├── Models/              Eloquent models for every table
│   │   ├── Policies/            record-level permissions
│   │   ├── Services/            business logic (Ai, Concerns, EventRequests, …)
│   │   └── Support/             ApiVersion (/api/v1 prefix), BaselineMigration, PhoneNumber
│   ├── config/barangayassist.php project settings (uploads, rate limits, AI, event requests)
│   ├── database/factories/      test-only model factories (users, offices, personnel, concerns, event requests)
│   ├── database/migrations/     the database schema (source of truth)
│   ├── database/seeders/        roles, barangays, categories (idempotent)
│   ├── routes/api.php           every API route, served under /api/v1 (and the deprecated /api alias)
│   └── tests/                   Feature (automated), Http (isolated scripts), Manual (verification scripts)
├── frontend/                    React + TypeScript + Vite application
├── docs/                        architecture, API, database, ERD, roles, workflows, security, testing
├── README.md
└── DEVELOPMENT_NOTES.md
```

## Requirements

- Laragon with MySQL 8 and PHP 8.4 (the `pdo_mysql`, `mbstring`, `openssl`, `intl`, `fileinfo`, `gd`, and `zip` extensions enabled)
- Composer 2
- Node.js **20.19 or later, or 22.12 or later**, with npm. Vite 8, its React plugin, and oxlint require it; older Node 20 releases cannot run or build the frontend. Check with `node -v`.

## Setup

### 1. Start MySQL

Open Laragon and click **Start All**. The default Laragon MySQL account is `root` with an empty password on port 3306.

### 2. Create the database (new computers only)

If `barangayassist_db` does not exist yet, create it in phpMyAdmin (`http://localhost/phpmyadmin` → **New** → name `barangayassist_db`, collation `utf8mb4_unicode_ci`), or run:

```bash
mysql -u root -e "CREATE DATABASE barangayassist_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```

### 3. Install the backend and frontend

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```

Or run `composer setup` in `backend/`, which does the same safely:
- it installs the Composer dependencies;
- it creates `.env` only if it does not exist;
- it generates `APP_KEY` only if `.env` has none, so an existing key (and every signed-in session) is never replaced.

It never touches the database and does not install the frontend.

Check the `DB_*` values in `backend/.env` against your MySQL settings.

Install the frontend dependencies once (and again after `package.json` changes):

```bash
cd frontend
npm install
```

### 4. Run migrations and seeders

```bash
php artisan migrate
php artisan db:seed
php artisan migrate:status
```

Both commands are safe to run again. Seeders never duplicate barangays or categories and never overwrite changes an administrator has made.

### 5. Create the first administrator

No default accounts or passwords exist. Create one with:

```bash
php artisan barangayassist:create-admin
```

You will be asked for a name, an email address, and a password of at least 12 characters, entered twice.

Staff accounts (Authorized Personnel or Assigned Personnel) are created the same way, or later by an administrator on the Staff Accounts page:

```bash
php artisan barangayassist:create-staff --role=authorized_personnel
```

Without `--role` you are asked to choose; the default is `authorized_personnel`. The command accepts only these two roles; administrators use `create-admin`. It never changes an existing account: an email address that is already registered is rejected. Passwords are entered hidden and stored as bcrypt hashes. To retire an account later, set its status to `inactive` rather than deleting it, so its history stays intact.

### 6. Start the servers

The servers do not start automatically and must be started again after a restart. Open two terminals:

```bash
# Terminal 1: Laravel API on http://127.0.0.1:8000
cd backend
php artisan serve

# Terminal 2: React app on http://localhost:5173
cd frontend
npm run dev
```

`composer dev` (in `backend/`) is a shortcut for Terminal 1 that also starts the queue worker described below (`php artisan serve` plus `php artisan queue:listen`). It does not start the frontend.

**AI analysis queue (optional).** Each public concern submission queues an AI analysis job in the `jobs` table. To process them, run a worker in a third terminal:

```bash
# Terminal 3 (optional): processes queued AI analyses
cd backend
php artisan queue:work
```

With external AI calls off (the default), the worker records each analysis as "not configured" and moves the concern to For Review; personnel then classify it manually. Without a worker, concerns stay Submitted and can still be reviewed manually. Event requests use no queue. `php artisan barangayassist:classify-pending` lists submitted concerns that have no analysis; it changes nothing unless `--queue` is given.

**After any `.env` change, restart the worker** (`php artisan queue:restart`, then start `queue:work` again if it is not supervised). A running worker keeps the settings it started with.

### AI classification (Claude)

The AI suggests one category for each concern; a person always confirms it before the concern is routed or assigned. The provider is Anthropic's Claude, through the official PHP SDK (`App\Services\Ai\ClaudeClassifier`).

- **Off by default.** Claude is used only when all three are set in `backend/.env`: `AI_PROVIDER=anthropic`, `AI_API_KEY`, and `AI_EXTERNAL_CALLS_ENABLED=true`. Anything else keeps the "not configured" classifier, and no data leaves the server.
- **Approval first.** Sending real resident descriptions to Anthropic needs the LGU Data Protection Officer's approval (decision D15). Until then, enable it only for **synthetic defense testing**: invented descriptions typed by the team, never real resident submissions, ideally on a scratch database.
- **To enable (after approval):** set the three values above, then `cd backend && php artisan config:clear && php artisan queue:restart` and run `php artisan queue:work`. To disable, set `AI_EXTERNAL_CALLS_ENABLED=false` and restart the worker again.
- **Model:** `claude-opus-5-5` unless `AI_MODEL` names another Claude model. Requests use low effort and a strict JSON schema that allows only active category IDs (or none).
- **Limits:** each request is cut off by Guzzle after `AI_TIMEOUT_SECONDS` (default 20; connecting after `AI_CONNECT_TIMEOUT_SECONDS`, default 5). The job itself stops after the timeout plus 15 seconds.
- **When Claude fails (fallback):** timeouts, connection errors, HTTP 429 and 5xx are retried once by the queue (after 15 seconds; `AI_MAX_ATTEMPTS=2` attempts in total). A bad key, bad request, refusal, or an unusable answer is recorded as failed or invalid at once. In every case the concern still moves to For Review and staff classify it manually; a submission is never blocked.
- **Privacy limits:** only the description (with email addresses and phone numbers removed) and the category list are sent. Names, street or purok names, landmarks, and health details written *inside* the description are **not** removed. See `docs/SECURITY.md`.
- **Tests never call Anthropic:** `phpunit.xml` forces `AI_PROVIDER` empty, tests use fake HTTP transports, and building the real network client in the testing environment throws. The isolated scripts force `AI_PROVIDER=`, `AI_API_KEY=` and `AI_EXTERNAL_CALLS_ENABLED=false`.

Open `http://localhost:5173`. The Vite dev server forwards `/api/*` and `/sanctum/*` to `http://127.0.0.1:8000`, so the browser talks to one address and Sanctum's session cookies work.

To check the API directly, open `http://127.0.0.1:8000/api/v1/health`. All API endpoints are under `/api/v1`; the older `/api/...` URLs still work as a deprecated alias (see `docs/API_DOCUMENTATION.md`). The expected response is `{"success":true,"data":{"api":"ok","database":"connected",...}}`.

| URL | Purpose |
|---|---|
| http://localhost:5173 | React application |
| http://127.0.0.1:8000 | Laravel API (`php artisan serve`) |
| http://localhost/phpmyadmin | Database administration |

## Database workflow

Every database change goes through Laravel migrations:

1. `php artisan make:migration add_example_to_concerns_table`
2. Define the change in `up()` and how to undo it in `down()`.
3. `php artisan migrate`
4. Create or update the Eloquent model in `app/Models`.
5. For initial data, use `php artisan make:seeder`, write it idempotently (`firstOrCreate` / `updateOrCreate`), and run `php artisan db:seed`.
6. Verify the change in phpMyAdmin.
7. If needed, undo the most recent batch with `php artisan migrate:rollback`.

**Never run `migrate:fresh`, `migrate:refresh`, or `db:wipe` on `barangayassist_db`.** These commands delete every table and record.

There are 23 migrations:
- **17 baseline migrations** (`2026_11_03_100001` to `100017`, one per application table). They recreate the schema on a new database, are skipped where the tables already exist, and are deliberately not reversible, so `migrate:rollback` can never drop tables that hold records.
- **4 framework migrations:** cache, jobs, sessions (`2026_11_03_100018`), and Sanctum's `personal_access_tokens`.
- **1 ordinary migration (Phase 7),** `2026_11_05_100001_add_visibility_to_event_request_history`. It adds `is_public` and the `internal_note` decision to `event_request_history`. Its rollback refuses to run while internal notes exist.
- **1 ordinary migration (Phase 8, M2),** `2026_11_21_100001_add_current_assignment_guard_to_assignments`. It allows at most one current assignment per concern. It refuses, changing nothing, if duplicates exist; its rollback removes only the guard.
  - **It has not been applied to `barangayassist_db`.** Applying it needs separate approval.
  - **Before applying it,** run the read-only duplicate check in `docs/DATABASE_DOCUMENTATION.md` (table 10). A plain `php artisan migrate` would apply it, so do not migrate the live database until that is approved.

See [docs/DATABASE_DOCUMENTATION.md](docs/DATABASE_DOCUMENTATION.md).

## Tests

```bash
cd backend
php artisan test          # or: composer test (clears the cached configuration first)
vendor/bin/pint --test    # code style
```

Tests run on an in-memory SQLite database (see `phpunit.xml`) and never touch `barangayassist_db`; `tests/TestCase.php` enforces this.

Isolated real-HTTP checks (Git Bash), each on a throwaway server with its own temporary database and files:

```bash
bash backend/tests/Http/isolated-concern-flow.sh         # citizen concerns
bash backend/tests/Http/isolated-admin-config-flow.sh    # administrative configuration
bash backend/tests/Http/isolated-ai-review-flow.sh       # AI-assisted review (test-only fake classifier)
bash backend/tests/Http/isolated-event-request-flow.sh   # event suggestions
```

Manual verification scripts for real MySQL (temporary databases only) and real browsers (isolated stacks only) are in `backend/tests/Manual`; see its README. They are not part of the automated suite.

Frontend checks:

```bash
cd frontend
npx tsc -p tsconfig.app.json --noEmit
npm run lint      # oxlint
npm run build
```

How the tests are isolated, what they cover, and the latest verified results: [docs/TESTING.md](docs/TESTING.md).

## Deployment (defense demo)

The application deploys as **one origin**: Laravel serves the API and the built React app from `backend/public` (`routes/web.php`, `SpaController`), so browser refreshes on `/login` or `/staff/...` work and Sanctum cookies need no CORS.

```bash
bash deploy/build-package.sh        # frontend build + production package in $HOME/barangayassist-deploy (outside the repository)
bash deploy/sync-frontend.sh        # optional: copy the build into backend/public for a local production-like check
```

Then follow [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md): PHP 8.4, a **new** hosted database (`DB_CONNECTION=mysql`), `.env` from `deploy/env.production.example`, migrations and base seeders on the new database only, the queue cron ([docs/QUEUE_CONFIGURATION.md](docs/QUEUE_CONFIGURATION.md)), demo accounts ([docs/DEMO_SETUP.md](docs/DEMO_SETUP.md)), and the smoke test. AI stays off ([docs/AI_SETUP.md](docs/AI_SETUP.md)).

## Environment variables (`backend/.env`)

| Key | Purpose |
|---|---|
| `APP_URL`, `FRONTEND_URL` | `http://127.0.0.1:8000` and `http://localhost:5173` |
| `APP_TIMEZONE` | `Asia/Manila` |
| `APP_DEBUG` | `true` only on a local development machine |
| `DB_*` | MySQL connection (`barangayassist_db`) |
| `SANCTUM_STATEFUL_DOMAINS` | Frontend origins allowed to use cookie authentication |
| `SESSION_DRIVER` | `database` (the `sessions` table). Ending sessions on deactivation relies on it. |
| `CACHE_STORE` | `database` (the `cache` and `cache_locks` tables). Rate limits and the event suggestion duplicate lock rely on it. |
| `QUEUE_CONNECTION` | `database` (the `jobs` table), used by the AI analysis job |
| `AI_PROVIDER`, `AI_API_KEY`, `AI_MODEL`, `AI_BASE_URL` | AI classification service. `anthropic` selects Claude; empty (the default) means "not configured"; `fake` works only for automated tests. `AI_MODEL` defaults to `claude-opus-5-5`; `AI_BASE_URL` defaults to `https://api.anthropic.com`. The key is read only by Laravel and is never sent to the browser or logged. |
| `AI_EXTERNAL_CALLS_ENABLED` | `false` (default). The explicit second switch: nothing is sent to Anthropic unless it is `true`, even with a provider and key set. Needs DPO approval (D15) for real resident data. |
| `AI_TIMEOUT_SECONDS`, `AI_CONNECT_TIMEOUT_SECONDS` | Whole-request (20) and connection (5) limits in seconds, enforced by the Guzzle client given to the SDK; values below 1 are raised to 1 |
| `AI_MAX_ATTEMPTS`, `AI_MAX_INPUT_CHARS`, `AI_LOW_CERTAINTY_THRESHOLD` | Attempts per analysis (2), description length sent (5,000), and the confidence below which a suggestion is marked uncertain (0.6) |
| `UPLOAD_DISK`, `UPLOADS_ROOT` | Private disk for resident files (`uploads`); `UPLOADS_ROOT` overrides its folder, for example for isolated test servers |
| `UPLOAD_MAX_KB`, `UPLOAD_MAX_DIMENSION` | Maximum concern photo size (5,120 KB) and dimensions (6,000 px) |
| `CONCERN_SUBMIT_*`, `CONCERN_TRACK_*` | Rate limits for public concern submission and tracking |
| `EVENT_SUBMIT_*`, `EVENT_TRACK_*`, `EVENT_RESUBMIT_*` | Rate limits for public event suggestion submission, tracking, and updates |
| `EVENT_MIN_LEAD_DAYS`, `EVENT_MAX_ADVANCE_DAYS`, `EVENT_MAX_ATTENDEES` | Event suggestion date and attendee limits (3, 365, 100,000). **Interim values pending LGU confirmation.** |

`backend/.env` is git-ignored and must never be committed. `backend/.env.example` lists every key with non-secret defaults. `backend/.htaccess` blocks Laragon's Apache from serving any file in the Laravel project.

**Frontend: `VITE_API_TARGET`.** The Vite dev server forwards `/api` and `/sanctum` to `http://127.0.0.1:8000` by default (`frontend/vite.config.ts`). To point it at another backend, such as the isolated test stacks or a backend on another port, set `VITE_API_TARGET` in the shell that starts Vite:

```bash
VITE_API_TARGET=http://127.0.0.1:8001 npm run dev
```

It must be a shell variable: `vite.config.ts` reads `process.env`, so a value in a `frontend/.env` file has no effect.

## Troubleshooting

| Symptom | Cause and fix |
|---|---|
| `npm install` warns `EBADENGINE`, or `npm run dev` / `npm run build` fails | Node.js is too old. Install Node 20.19+ or 22.12+ (`node -v`). |
| The app shows "Something went wrong. Please try again." on every action, and the Vite terminal logs `http proxy error` | Vite cannot reach Laravel, so its proxy answers `502`. Either Laravel is not running (start `php artisan serve`; the servers do not restart after a reboot), or port 8000 was busy and `php artisan serve` moved to the next free port (8001, 8002, …) while Vite still forwards to 8000. In that case free port 8000 and restart Laravel, or start Vite with `VITE_API_TARGET` set to the port Laravel shows. |
| `http://127.0.0.1:8000/api/v1/health` answers `503` "The database is unavailable." | MySQL is not running or `DB_*` in `backend/.env` is wrong. Start MySQL in Laragon and check the settings. |
| Staff sign-in fails with "Sign-in is only available from the BarangayAssist web application." | The page was not opened from an address in `SANCTUM_STATEFUL_DOMAINS` (default `localhost:5173,127.0.0.1:5173`). Open `http://localhost:5173`. If Vite started on another port because 5173 was busy (for example 5174), stop the other program and restart Vite, or add that address to `SANCTUM_STATEFUL_DOMAINS`. |
| "Your session has expired. Refresh the page and try again." | The CSRF token expired (`419`). The app retries once automatically; refresh the page if the message stays. |
| A change in `backend/.env` has no effect | The configuration was cached (`php artisan config:cache`). Run `php artisan config:clear` in `backend/`, then restart `php artisan serve`. |

## Documentation

| Document | Contents |
|---|---|
| [DEVELOPMENT_NOTES.md](DEVELOPMENT_NOTES.md) | Phase history, decisions, items awaiting LGU confirmation, known issues |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Layers, request flow, code structure, AI abstraction, files, queue |
| [docs/ROLES_AND_PERMISSIONS.md](docs/ROLES_AND_PERMISSIONS.md) | Roles, capabilities, where rules are enforced, accounts |
| [docs/WORKFLOWS.md](docs/WORKFLOWS.md) | Concern and event suggestion lifecycles, status transitions, configuration |
| [docs/API_DOCUMENTATION.md](docs/API_DOCUMENTATION.md) | Every API endpoint, its rules and responses |
| [docs/DATABASE_DOCUMENTATION.md](docs/DATABASE_DOCUMENTATION.md) | Tables, columns, keys, how each table is used |
| [docs/ERD.md](docs/ERD.md) | Entity-relationship diagram |
| [docs/SECURITY.md](docs/SECURITY.md) | Security and privacy controls, known limitations |
| [docs/TESTING.md](docs/TESTING.md) | Test strategy, how to run, latest results |
| [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) | Hostinger deployment: requirements, package, host setup, smoke test, updates, backup, rollback |
| [docs/ENVIRONMENT_CONFIGURATION.md](docs/ENVIRONMENT_CONFIGURATION.md) | Every `.env` setting, development and production values |
| [docs/QUEUE_CONFIGURATION.md](docs/QUEUE_CONFIGURATION.md) | Queue jobs, the shared-hosting cron, failed jobs |
| [docs/AI_SETUP.md](docs/AI_SETUP.md) | Claude integration, safeguards, privacy limits, activation checklist (needs approval) |
| [docs/DEMO_SETUP.md](docs/DEMO_SETUP.md) | Demo accounts and routing data for the defense |
| [backend/tests/Manual/README.md](backend/tests/Manual/README.md) | Manual MySQL and browser verification scripts |
