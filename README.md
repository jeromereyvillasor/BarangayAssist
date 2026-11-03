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
| Backend | Native PHP 8.2+ REST API with PDO (no framework) |
| Database | MySQL 8 (InnoDB, utf8mb4), managed with phpMyAdmin |
| Local environment | Laragon (Apache, MySQL, PHP) |

Node.js and Vite are used for frontend tooling only. All business logic and authorization run in PHP.

## Repository layout

```
Final_BarangayAssist/
├── backend/                PHP REST API (web access blocked except public/)
│   ├── app/
│   │   ├── Config/         Env loader, PDO connection
│   │   ├── Core/           Router, Request, Response, exception handling
│   │   ├── Controllers/    HTTP endpoints
│   │   ├── Middleware/     Authentication / authorization (Phase 3)
│   │   ├── Models/  Repositories/  Services/  Validators/  Helpers/
│   │   └── bootstrap.php   Autoloader, environment, error handling
│   ├── bin/create-admin.php  CLI to create the first administrator
│   ├── database/           schema.sql, seed.sql
│   ├── public/index.php    Front controller (the only web-accessible entry)
│   ├── routes/api.php      Route table
│   ├── storage/            uploads/ and logs/ (not web-accessible)
│   └── .env.example
├── frontend/               React + TypeScript + Vite application
│   └── src/  components/ layouts/ pages/ routes/ services/ store/ hooks/ types/ utils/ styles/
├── docs/                   API, database, and ERD documentation
├── README.md
└── DEVELOPMENT_NOTES.md
```

## Requirements

- Laragon with Apache, MySQL 8, and PHP 8.2 or later (`pdo_mysql` enabled)
- Node.js 20 or later with npm
- The project folder at `C:\laragon\www\Final_BarangayAssist`

## Setup

### 1. Start Laragon

Open Laragon and click **Start All**, so that Apache and MySQL are running.

### 2. Create the database

**phpMyAdmin**
1. Open `http://localhost/phpmyadmin`.
2. Go to the **Import** tab, choose `backend/database/schema.sql`, and click **Import**. This creates `barangayassist_db`. If the database already exists, the script drops it and recreates it.
3. Select `barangayassist_db`, open **Import** again, and import `backend/database/seed.sql`.

**Command line (Laragon Terminal)**
```bash
mysql -u root < backend/database/schema.sql
mysql -u root < backend/database/seed.sql
```

### 3. Configure the backend

```bash
cp backend/.env.example backend/.env
```

Edit `backend/.env` if your MySQL credentials differ from Laragon's defaults (`root`, empty password). `APP_BASE_PATH` must match the URL path of `backend/public` (default `/Final_BarangayAssist/backend/public`).

### 4. Create the first administrator

No default accounts or passwords are shipped. Create one with:

```bash
php backend/bin/create-admin.php "Full Name" your.email@example.com
```

The script asks for a password of at least 12 characters and stores it with `password_hash()`.

### 5. Verify the API

Open `http://localhost/Final_BarangayAssist/backend/public/api/health`. The expected response is:

```json
{"success":true,"data":{"api":"ok","database":"connected","time":"..."}}
```

### 6. Run the frontend

```bash
cd frontend
npm install
npm run dev
```

Open `http://localhost:5173`. The Vite dev server proxies `/api/*` to Laragon's Apache, so the browser talks to a single origin. To change the target, edit `API_TARGET` in `frontend/vite.config.ts`.

Other commands:

| Command | Purpose |
|---|---|
| `npm run build` | Type-check and produce a production build in `frontend/dist` |
| `npm run lint` | Lint with oxlint |
| `npm run preview` | Serve the production build locally |

While `npm run dev` is running, `http://localhost:5173/design-system` shows the shared design tokens and components.

## Environment variables (`backend/.env`)

| Key | Purpose |
|---|---|
| `APP_ENV`, `APP_DEBUG` | `APP_DEBUG=true` adds exception details to 500 responses, and only when `APP_ENV=local`. Keep it `false` everywhere else. |
| `APP_TIMEZONE` | Defaults to `Asia/Manila` |
| `APP_BASE_PATH` | URL path where `backend/public` is served |
| `DB_*` | MySQL connection |
| `AI_PROVIDER`, `AI_API_KEY`, `AI_MODEL`, `AI_TIMEOUT_SECONDS` | AI classification service (Phase 5). The key is read only by PHP and is never sent to the browser. |
| `UPLOAD_MAX_BYTES` | Maximum size of an uploaded attachment |

`backend/.env` is listed in `.gitignore` and must never be committed.

## Documentation

- [DEVELOPMENT_NOTES.md](DEVELOPMENT_NOTES.md): phase progress, decisions, known issues
- [docs/API_DOCUMENTATION.md](docs/API_DOCUMENTATION.md)
- [docs/DATABASE_DOCUMENTATION.md](docs/DATABASE_DOCUMENTATION.md)
- [docs/ERD.md](docs/ERD.md)
