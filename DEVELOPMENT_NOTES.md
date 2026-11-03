# Development Notes

The source of truth for requirements is the revised research documentation (`BarangayAssist_Revised_Draft`, Chapters 1–3). These notes track implementation progress against it.

## Phase status

| Phase | Scope | Status |
|---|---|---|
| 1 | Requirements review and project foundation | **Complete** |
| 2 | UI/UX design system and public landing page | **Partially complete.** Tokens, core components, and the landing page are done. The authenticated dashboard layout is pending. |
| 3 | Database and core backend (authentication, authorization) | Schema imported. Authentication and middleware are pending. |
| 4 | Concern management (submission, reference numbers, tracking) | Pending |
| 5 | AI integration and the human review screen | Pending |
| 6 | Routing, assignment, and configuration modules | Pending |
| 7 | Event request management | Pending |
| 8 | Status management and summary reports | Pending |
| 9 | Testing and ISO/IEC 25010 evaluation preparation | Pending |

## Phase 1 — completed (2026-11-03)

- Environment verified: PHP 8.4.12 (CLI and Apache via FastCGI), MySQL 8.4.3, Node 24.15, npm 11.12, Git 2.54, Laragon Apache on port 80 with `AllowOverride All` for `C:\laragon\www`.
- The Git repository is initialized on branch `main`.
- Frontend: Vite + React 19 + TypeScript, with Tailwind CSS v4 via `@tailwindcss/vite`. All required libraries are installed.
- Backend: modular native PHP API with a front controller, router, JSON envelope, centralized exception handling, `.env` loader, and a PDO connection (real prepared statements, utf8mb4, +08:00).
- Database: `barangayassist_db` with 17 InnoDB tables and 29 foreign keys. Seeded with roles, 36 barangays, and 5 categories.
- Endpoints `GET /api/health`, `GET /api/public/barangays`, and `GET /api/public/categories` were tested through Apache and through the Vite proxy.
- Direct web access to `backend/.env`, `app/`, `database/`, and `storage/` was tested and returns 403.
- `bin/create-admin.php` was tested: it rejects passwords shorter than 12 characters, stores a bcrypt hash, and `password_verify()` succeeds. The test account was deleted.
- Design system: color, typography, and radius tokens. Components: Button, ButtonLink, Badge, Field, Input, Select, Textarea, DataTable, Alert, Modal, ConfirmDialog, Toaster, EmptyState, PageHeader, and Container.
- Public landing page: home, about, how it works, citizen concerns, event requests, coverage (live barangay list from MySQL), contact, and the quick-track panel.
- `npm run build`, `tsc`, and `oxlint` all pass with no warnings.

## Architectural decisions

1. **Same-origin API through the Vite proxy.** In development the browser calls `/api/*` on `localhost:5173`, and Vite forwards those requests to Apache. Session cookies therefore work without CORS, and CSRF protection can rely on same-origin checks plus a token (Phase 3). In production, the built frontend and the API should be served from the same host.
2. **The backend lives inside the web root and is locked down.** Laragon serves all of `C:\laragon\www`, so `backend/.htaccess` denies all access and only `backend/public/.htaccess` re-allows it. Uploads in `backend/storage/uploads` will be streamed through authorized PHP endpoints and never linked directly.
3. **No Composer dependency.** `bootstrap.php` contains a small PSR-4 autoloader for the `App\` namespace. A Composer autoloader can replace it later without code changes.
4. **`app/Core`** holds framework plumbing (Router, Request, Response, HttpException, ExceptionHandler). The other folders follow the structure requested in the master prompt.
5. **AI suggestion and human decision are stored separately.** `ai_classifications` stores the original AI output and is never overwritten. `concerns.category_id` and `concerns.office_id` hold the final human-confirmed values, together with `classified_by` and `classified_at`. A failed AI call is stored with `result_status = 'failed'` so it can never be shown as a completed classification.
6. **Routing destinations are a supporting table** (`routing_destinations`, mapping category to office and optionally default personnel, per barangay or municipality-wide). This follows Figure 3.11: "Each Concern Category can be mapped to one or more operational groups / personnel." The AI may only recommend destinations that exist in this table.
7. **Assignment history.** Re-assigning a concern inserts a new `assignments` row and clears `is_current` on the previous one, so history is never deleted.
8. **Reference numbers** use the format `BA-C-YYYY-NNNNN` for concerns and `BA-E-YYYY-NNNNN` for event requests. They are issued from `reference_sequences` inside a transaction (`SELECT … FOR UPDATE`) and backed by `UNIQUE` constraints. The figures in the document use `BA-2026-00042`; the `C`/`E` letter is added so the two workflows can be told apart.
9. **No seeded accounts.** Administrator accounts are created with the CLI script, so no default password exists anywhere in the repository.
10. **`contact_information` is split into three columns:** `submitter_name`/`organizer_name`, `contact_number`, and optional `contact_email`. The normalized contact number is the planned tracking verification factor (see open items).

## Database modifications relative to the documented ERD

| Change | Reason |
|---|---|
| Added `routing_destinations` | Required for the routing destinations admin function (Figure 3.11, FR "manage … routing destinations") |
| Added `event_request_attachments` | "Supporting documents when required" for event requests |
| Added `login_attempts` | Login attempt protection (security requirement) |
| Added `reference_sequences` | Collision-free reference number generation |
| `concerns`: added `office_id`, `classified_by`, `classified_at`, `classification_remarks`, `submitter_name`, `contact_number`, `contact_email` | Records the final human routing decision and the reviewer's identity, and splits contact information |
| `ai_classifications`: added `result_status`, `provider`, `model`, `suggested_office_id`, `suggested_personnel_id`, `error_message`, `review_outcome`, `created_at` | Validated foreign keys for suggestions, an honest failure record, and the audit trail |
| `assignments`: added `remarks`, `is_current` | Preserves assignment history |
| `concern_status_history`: added `is_resolution`, `is_public` | Marks resolution notes and controls what residents see |
| `event_requests`: `event_date` is split into `proposed_date`, `proposed_start_time`, `proposed_end_time`. `venue` is renamed `proposed_venue`. | Matches the "proposed date and time / venue" wording in Chapter 3 |
| `event_request_history`: added `previous_status`, `new_status` | Full status history alongside the decision |
| `roles.role_key` | Stable identifier for permission checks |
| `reference_sequences.current_value` | `last_value` is a reserved word in MySQL 8 |

## Items requiring LGU confirmation (kept configurable)

- The official barangay list. The seed contains 36 barangay names, which must be verified against the PSA/LGU list.
- The participating offices, personnel, and routing rules. None are seeded; administrators will enter them in Phase 6.
- The concern categories. The seed uses the five from Figure 3.11.
- The event types, the required event request fields, and when supporting documents are mandatory.
- The tracking verification factor. The current plan is reference number plus the contact number used at submission.
- Whether residents may optionally create accounts. The role is reserved; guest submission is the default.
- The AI provider and model selection.
- Public contact details for the barangay halls and the Municipal Hall. The landing page currently gives general guidance without phone numbers.

## Known issues / notes

- At narrow widths, headless Edge enforces a minimum window width of about 500px, so screenshots below that width appear cut off. A 600px render was verified. Real phone widths still need checking in browser device emulation during Phase 9.
- The Inter font loads from Google Fonts, with a system sans-serif fallback when offline.
- The routes `/concerns/submit`, `/concerns/track`, `/event-requests/submit`, `/event-requests/track`, and `/login` currently show a clearly labelled "module not yet available" page. They perform no fake actions.
- `/design-system` is registered only in development builds.

## API changes

- Phase 1 added `GET /api/health`, `GET /api/public/barangays`, and `GET /api/public/categories`. See `docs/API_DOCUMENTATION.md`.
