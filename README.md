# BarangayAssist

**BarangayAssist: A Web-Based Citizen Concern and Barangay Event Request Management System with AI-Assisted Classification and Routing for the Municipality of Bongabong, Oriental Mindoro**

Application Development and Emerging Technologies / Web Systems and Technologies 2 project, Bachelor of Science in Information Technology, Mindoro State University – Bongabong Campus.

**Client:** Local Government Unit (LGU) of Bongabong, Oriental Mindoro
**Intended coverage:** all barangays of the Municipality of Bongabong (configurable)

## What the system does

BarangayAssist has two separate workflows:

1. **Citizen concern management with AI-assisted classification and routing.** Residents submit concerns and receive a reference number. An AI service suggests a category and a routing destination. Authorized personnel confirm or change that suggestion before the concern is assigned. Assigned personnel then record progress and resolution, and residents track the status with their reference number.
2. **Barangay event request management.** Residents or organizers submit event requests and receive a reference number. Authorized personnel review each request and record an approval, a rejection, or a request for more information or revision, with remarks. Requesters track the decision.

The AI component is advisory only. It never approves, rejects, assigns, or resolves anything, and it is not used for event requests.

## Technology stack

| Layer | Technology |
|---|---|
| Frontend | React 19, TypeScript, Vite, Tailwind CSS v4, React Router, Zustand, Axios, React Hook Form, Zod, date-fns, Lucide React, Recharts |
| Backend | Laravel 13 REST API, Eloquent ORM, Laravel Sanctum (SPA cookie authentication) |
| Database | MySQL 8 (InnoDB, utf8mb4), managed with phpMyAdmin |
| Local environment | Laragon (PHP 8.4, MySQL 8.4, Composer) |

React handles the user interface only. All business rules and authorization are enforced by Laravel.

## Repository layout

```
Final_BarangayAssist/
├── backend/                     Laravel 13 API
│   ├── app/
│   │   ├── Console/Commands/    barangayassist:create-admin
│   │   ├── Http/Controllers/Api/
│   │   ├── Http/Middleware/     role and active-account checks
│   │   ├── Http/Requests/       form request validation (Auth, Concerns, Staff)
│   │   ├── Http/Resources/      API response shapes
│   │   ├── Models/              Eloquent models for every table
│   │   ├── Policies/            ConcernPolicy, administrator-only configuration policies
│   │   ├── Services/            auth, overview, concern submission/tracking, storage, routing configuration
│   │   └── Support/             BaselineMigration, PhoneNumber
│   ├── database/migrations/     the database schema (source of truth)
│   ├── database/seeders/        roles, barangays, categories (idempotent)
│   ├── routes/api.php
│   └── tests/Feature/
├── frontend/                    React + TypeScript + Vite application
├── docs/                        API, database, and ERD documentation
├── README.md
└── DEVELOPMENT_NOTES.md
```

## Requirements

- Laragon with MySQL 8 and PHP 8.3 or later (the `pdo_mysql`, `mbstring`, `openssl`, `intl`, `fileinfo`, and `zip` extensions enabled)
- Composer 2
- Node.js 20 or later with npm

## Setup

### 1. Start MySQL

Open Laragon and click **Start All**. The default Laragon MySQL account is `root` with an empty password on port 3306.

### 2. Create the database (new computers only)

If `barangayassist_db` does not exist yet, create it in phpMyAdmin (`http://localhost/phpmyadmin` → **New** → name `barangayassist_db`, collation `utf8mb4_unicode_ci`), or run:

```bash
mysql -u root -e "CREATE DATABASE barangayassist_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```

### 3. Configure and install the backend

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```

Check the `DB_*` values in `backend/.env` against your MySQL settings.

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

Staff accounts (Authorized Personnel or Assigned Personnel) are created the same way:

```bash
php artisan barangayassist:create-staff --role=authorized_personnel
```

Without `--role` you are asked to choose; the default is `authorized_personnel`. The command accepts only these two roles; administrators use `create-admin`. It never changes an existing account: an email address that is already registered is rejected. Passwords are entered hidden and stored as bcrypt hashes. To retire an account later, set its status to `inactive` rather than deleting it, so its history stays intact.

### 6. Start the servers

Open two terminals:

```bash
# Terminal 1: Laravel API on http://127.0.0.1:8000
cd backend
php artisan serve

# Terminal 2: React app on http://localhost:5173
cd frontend
npm install
npm run dev
```

**AI analysis queue (Phase 6).** Each public submission queues an AI analysis job in the `jobs` table. To process them, run a worker in a third terminal:

```bash
# Terminal 3 (optional): processes queued AI analyses
cd backend
php artisan queue:work
```

No external AI provider is connected yet, so the worker records each analysis as "not configured" and moves the concern to For Review; personnel then classify it manually. Without a worker, concerns stay Submitted and can still be reviewed manually. A production deployment needs a supervised `queue:work` process. `php artisan barangayassist:classify-pending` lists submitted concerns that have no analysis; it changes nothing unless `--queue` is given.

Open `http://localhost:5173`. The Vite dev server forwards `/api/*` and `/sanctum/*` to `http://127.0.0.1:8000`, so the browser talks to one address and Sanctum's session cookies work.

To check the API directly, open `http://127.0.0.1:8000/api/health`. The expected response is `{"success":true,"data":{"api":"ok","database":"connected",...}}`.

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

The 17 `2026_11_03_1000xx` migrations are baseline migrations. They recreate the schema on a new database and are skipped where the tables already exist. They are deliberately not reversible, so `migrate:rollback` can never drop tables that hold records.

## Tests

```bash
cd backend
php artisan test
```

Tests run against an in-memory SQLite database (see `phpunit.xml`) and never touch `barangayassist_db`. `tests/TestCase.php` enforces this: a test aborts if the connection is anything else. Every test also gets private disks in a temporary folder that is deleted afterwards, and test logging goes to the `null` channel, so nothing is written to `backend/storage`. Outgoing HTTP requests are blocked (`Http::preventStrayRequests()`), and queued jobs use the database queue on the same in-memory database.

Isolated real HTTP check for the citizen concern workflow (Git Bash). It starts a throwaway server on port 8010 with its own SQLite database, uploads folder, cache, and sessions in a temp directory, and fails if `backend/storage` changes:

```bash
bash backend/tests/Http/isolated-concern-flow.sh
bash backend/tests/Http/isolated-admin-config-flow.sh
bash backend/tests/Http/isolated-ai-review-flow.sh
```

The second script checks the administrative configuration workflow (offices, staff accounts, personnel, routing, categories, barangays) and its access rules in the same isolated way. The third checks AI-assisted classification and human review (Phase 6): it uses `APP_ENV=testing` with the test-only fake classifier, and runs a queue worker only after confirming it is connected to its scratch SQLite database.

Frontend checks:

```bash
cd frontend
npm run build
npm run lint
```

## Environment variables (`backend/.env`)

| Key | Purpose |
|---|---|
| `APP_URL`, `FRONTEND_URL` | `http://127.0.0.1:8000` and `http://localhost:5173` |
| `APP_TIMEZONE` | `Asia/Manila` |
| `APP_DEBUG` | `true` only on a local development machine |
| `DB_*` | MySQL connection (`barangayassist_db`) |
| `SANCTUM_STATEFUL_DOMAINS` | Frontend origins allowed to use cookie authentication |
| `SESSION_DRIVER` | `database` (the `sessions` table) |
| `AI_PROVIDER`, `AI_API_KEY`, `AI_MODEL`, `AI_BASE_URL`, `AI_TIMEOUT_SECONDS` | AI classification service (Phase 6). Leave `AI_PROVIDER` empty: no external provider is connected yet, and external processing needs LGU/DPO approval. `fake` works only for automated tests. The key is read only by Laravel and is never sent to the browser. |
| `AI_MAX_ATTEMPTS`, `AI_MAX_INPUT_CHARS`, `AI_LOW_CERTAINTY_THRESHOLD` | Attempts per analysis (2), description length sent (5,000), and the confidence below which a suggestion is marked uncertain (0.6) |
| `UPLOAD_DISK`, `UPLOADS_ROOT` | Private disk for resident photos (`uploads`); `UPLOADS_ROOT` overrides its folder, for example for isolated test servers |
| `UPLOAD_MAX_KB`, `UPLOAD_MAX_DIMENSION` | Maximum photo size (5,120 KB) and dimensions (6,000 px) |
| `CONCERN_SUBMIT_*`, `CONCERN_TRACK_*` | Rate limits for public concern submission and tracking |

`backend/.env` is git-ignored and must never be committed. `backend/.htaccess` blocks Laragon's Apache from serving any file in the Laravel project.

## Documentation

- [DEVELOPMENT_NOTES.md](DEVELOPMENT_NOTES.md): phase progress, decisions, known issues
- [docs/API_DOCUMENTATION.md](docs/API_DOCUMENTATION.md)
- [docs/DATABASE_DOCUMENTATION.md](docs/DATABASE_DOCUMENTATION.md)
- [docs/ERD.md](docs/ERD.md)
