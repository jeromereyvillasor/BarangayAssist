# Manual verification scripts

These scripts are **run by hand**. They are **not** part of the automated suite: `php artisan test` only runs `tests/Unit` and `tests/Feature` (see `phpunit.xml`), and the isolated HTTP scripts in `tests/Http` are separate again.

They were used to verify Phases 6 and 7 against a real MySQL server and a real browser, which the automated suite (in-memory SQLite) cannot do. Run them when the matching code changes.

## Safety rules built into every script

- **Never the live database.**
  - The MySQL scripts use their own temporary database (`barangayassist_p7_verify` or `barangayassist_p7_concurrency`).
  - They refuse to run unless all of these hold:
    - `DB_DATABASE` is exported as that exact name;
    - Laravel's configured database and the open connection both report it;
    - `APP_ENV` is not `production`.
  - Each script creates its database only if it doesn't already exist.
  - Each drops only that exact name, after checking it.
  - The browser scripts use a scratch SQLite file in a new temp folder and refuse to continue unless artisan is connected to it.
- **Never the live servers.** The browser scripts refuse ports 8000 and 5173. When they clean up, they stop only a process that is listening on their own ports and whose command line names that port.
- **No credentials in the files.**
  - MySQL connection details come from Laravel's configuration.
  - Browser test accounts exist only in the scratch database, with passwords generated randomly on every run.
- **`backend/.env` is never edited.** Overrides are environment variables for the script's own processes. The runners refuse to start if a cached Laravel config (`bootstrap/cache/config.php`) would ignore them.

## Requirements

- Git Bash on Windows (the scripts use `cygpath`, `netstat`, `taskkill`, and PowerShell for process checks).
- PHP 8.4 and the MySQL server from Laragon, running.
- Node.js with the frontend dependencies installed (`frontend/node_modules`).
- Microsoft Edge (for the browser checks). Set `EDGE_PATH` if it is not in the default location.

## Scripts

| Script | What it verifies | Typical duration |
|---|---|---|
| `mysql/run-migration-verify.sh` | The Phase 7 migration (`2026_11_05_100001_add_visibility_to_event_request_history`) on MySQL. It covers: apply; the 8-value enum; `is_public` definition; existing rows kept; rollback with and without internal notes; re-runs after simulated partial failures; compatible and incompatible existing columns; foreign keys and indexes. | about 1 minute |
| `mysql/run-routing-verification.sh` | Phase 8 automatic routing concurrency on MySQL (temporary database `barangayassist_p8_routing`), with separate processes and administrator changes through the real HTTP kernel: two administrators activating or creating competing rules (10 rounds each, plus a held lock); a rule deactivated or moved during an assignment, and the reverse; two reviewers confirming an unrouted category; confirm and assign without a route; rule changes and assignments together without deadlocks; one active rule per category at the end. **Prepared, not yet run.** | 2–3 minutes |
| `mysql/run-fresh-install-check.sh` | Fresh deployment rehearsal on MySQL (temporary database `barangayassist_fresh_check`, `APP_ENV=staging`): all migrations on an empty database; base seeders twice (no duplicates); migration M2's virtual generated column, unique index, and refusal of a second current assignment (in a rolled-back transaction); `DemoRoutingSeeder` twice (no duplicates, random password never printed) and its refusal of `production`; M2 rollback and re-apply; baseline migrations refusing a full rollback. Always drops the temporary database. | Under 1 minute |
| `mysql/routing-audit.sql` | **Read-only** audit of the live routing configuration, run by the project owner in phpMyAdmin (`SELECT` only, inside a read-only transaction). Not a script to run here. | seconds |
| `mysql/run-assignment-integrity.sh` | Phase 8 assignment integrity on MySQL (temporary database `barangayassist_p8_assignment`). It covers migration M2 and concurrency:
<br>**Migration M2:** refusal with duplicates (nothing changed); the virtual generated column and unique index; the cascading foreign key intact; history rows; a duplicate refused with `1062`; harmless re-runs; rollback to the exact earlier schema.
<br>**Concurrency (separate processes):** the concern row lock; two reviewers assigning one concern (10 rounds); two raw inserts (10 rounds); account, membership, office, and reviewer deactivation racing an assignment, in both orders; two simultaneous Start work requests (5 rounds); assignments and status updates on the same person without deadlocks (10 rounds). | 3–4 minutes |
| `mysql/run-concurrency.sh` | Event request concurrency on MySQL, with simultaneous actors as separate processes. It covers: row locking; two simultaneous decisions; a stale view; note against decision; requester update against rejection; partial-failure rollback; the duplicate-submission lock (8 identical submissions, 3 rounds); simultaneous updates to the same details; submission against update; lock timeout; unrelated submissions not delayed; orphan checks. | 2–3 minutes |
| `browser/phase6-review-stack.sh` | Phase 6 screens (AI suggestion panel, review, initial assignment, Assigned Personnel view, 390 px) the routed-office-only review form and the administrator routing page (routing summary, preview without a barangay, legacy rules), and the Phase 8 status actions (Start work, Mark as resolved, reviewer without actions, resident tracking) on an isolated stack: Laravel `:8014` and Vite `:5182`. Uses `APP_ENV=testing` and the test-only fake classifier. | 2–4 minutes |
| `browser/phase7-event-request-stack.sh` | Phase 7 screens: submission with uploads, tracking, review, revision, requester update, approval and rejection, internal notes, downloads, Assigned Personnel restrictions, 390 px. Runs on Laravel `:8016` and Vite `:5183`. | 3–5 minutes |

Run from the repository root, for example:

```bash
bash backend/tests/Manual/mysql/run-migration-verify.sh
bash backend/tests/Manual/mysql/run-concurrency.sh
bash backend/tests/Manual/mysql/run-assignment-integrity.sh
bash backend/tests/Manual/mysql/run-routing-verification.sh
bash backend/tests/Manual/mysql/run-fresh-install-check.sh
bash backend/tests/Manual/browser/phase6-review-stack.sh
bash backend/tests/Manual/browser/phase7-event-request-stack.sh
```

Each script prints `PASS` / `FAIL` lines and exits non-zero on any failure. The browser scripts print the folder that holds their screenshots.

`browser/stack-common.sh` is shared setup sourced by both browser scripts. The `.mjs` files are started by the stack scripts and should not be run on their own.
