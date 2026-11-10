# Testing

This document describes how BarangayAssist is tested and the latest verified results.

**These are developer verification tests.** The ISO/IEC 25010 software-quality evaluation, user-acceptance testing, and respondent surveys described in the research methodology **have not been done**. No quality scores or respondent results exist yet.

## 1. Automated test suite (`php artisan test`)

```bash
cd backend
php artisan test
vendor/bin/pint --test        # code style
```

**Isolation, enforced in `tests/TestCase.php`:**
- **Database:** every test runs on an in-memory SQLite database. A test aborts if the connection is anything else, so `barangayassist_db` can never be touched.
- **Storage:** private disks point to a temporary folder that is deleted after each test.
- **Logging:** goes to the `null` channel.
- **Network:** outgoing HTTP requests are blocked (`Http::preventStrayRequests()`).
- **Queue:** jobs use the database queue on the same in-memory database; queue tests run a real worker against it.

**Latest result (2026-11-10): 354 tests, 2,869 assertions, all passing. Pint passes.**

| Area | Folder | Tests | Assertions |
|---|---|---|---|
| Authentication, authorization, public API, API response contract, overview, isolation, commands | `tests/Feature/*.php` | 65 | 740 |
| Administrative configuration (Phase 5) | `tests/Feature/Admin` | 60 | 594 |
| AI components: sanitizer, response checks, provider binding | `tests/Feature/Ai` | 31 | 84 |
| Citizen concerns: submission, tracking, staff access (Phase 4) | `tests/Feature/Concerns` | 57 | 369 |
| AI-assisted classification, review, initial assignment (Phase 6) | `tests/Feature/Review` | 42 | 410 |
| Event requests (Phase 7) | `tests/Feature/EventRequests` | 99 | 672 |

**Event request coverage includes:**
- the migration (on SQLite);
- submission validation and the interim limits;
- duplicate rules, plus the duplicate lock (waiting, release on every path, scope);
- documents: image re-encoding, unsafe PDFs, count and size limits;
- tracking privacy and lockout;
- requester updates and the change summary;
- staff access by role, list filters, detail, download headers;
- every allowed and refused status transition;
- stale views, internal-note privacy, and a full workflow run.

## 2. Frontend checks

```bash
cd frontend
npx tsc -p tsconfig.app.json --noEmit   # TypeScript
npx oxlint                              # lint
npm run build                           # production build
```

Latest result (2026-11-06): TypeScript passes, oxlint exits 0, and the build succeeds.

## 3. Isolated HTTP scripts (`backend/tests/Http`)

Each script starts a throwaway Laravel server on a scratch SQLite database with temporary uploads, cache, and sessions. It exercises the API over real HTTP with cookies and CSRF, and fails if `backend/storage` changes.

```bash
bash backend/tests/Http/isolated-concern-flow.sh        # port 8010
bash backend/tests/Http/isolated-admin-config-flow.sh   # port 8011
bash backend/tests/Http/isolated-ai-review-flow.sh      # port 8013
bash backend/tests/Http/isolated-event-request-flow.sh  # port 8017
```

| Script | What it covers | Latest result |
|---|---|---|
| Concern flow | Submission, photo handling, tracking, staff access | 26 / 26 |
| Configuration flow | Offices, accounts, personnel, routing, categories, barangays, sessions | 47 / 47 |
| AI review flow | Queued analysis with the test-only fake classifier, review, initial assignment, privacy, logs | 57 / 57 |
| Event request flow | All 9 endpoints: CSRF, validation, uploads, duplicates, tracking privacy, every role, downloads, decisions, notes, requester update, sessions, lockout, rate limits, mass-assignment / SQL-like / file-name probes | 68 / 68 |

## 4. Manual verification scripts (`backend/tests/Manual`)

These are **run by hand** and are not part of the automated suite. They cover what in-memory SQLite cannot: real MySQL behaviour and real browsers. Each one is guarded so it can never use `barangayassist_db` or the live servers; see `backend/tests/Manual/README.md`.

| Script | Latest result |
|---|---|
| `mysql/run-migration-verify.sh`: the Phase 7 migration on MySQL 8.4.3 (temporary database `barangayassist_p7_verify`) | All checks pass: apply, 8-value enum, `is_public` definition, rows kept, rollback refused while internal notes exist, rollback restores the exact schema, re-runs after simulated partial failures, keys and indexes intact |
| `mysql/run-concurrency.sh`: concurrency on MySQL 8.4.3 (temporary database `barangayassist_p7_concurrency`, REPEATABLE-READ, database cache store) | All checks pass (see below) |
| `browser/phase6-review-stack.sh`: Phase 6 screens in headless Edge on an isolated stack | 21 / 21 |
| `browser/phase7-event-request-stack.sh`: Phase 7 screens in headless Edge on an isolated stack | 39 / 39 |

**Concurrency results:**
- **Row lock:** a decision waited for a held row lock (about 1.8 s of a 2 s hold), then completed.
- **Two simultaneous decisions:** exactly one recorded, the other `409` (10 of 10 rounds).
- **Simultaneous note and decision:** never a decision on a stale view (10 of 10 rounds).
- **Simultaneous requester update and rejection:** exactly one applied (10 of 10 rounds).
- **Partial failures:** submission, decision, and update all roll back completely, with no files left behind.
- **8 identical submissions at once:** exactly 1 created and 7 refused as duplicates (3 of 3 rounds). Before the CP4 fix, all 8 were created.
- **Two requests updated at once to the same title and date:** one applied, one refused (3 of 3 rounds).
- **A submission and an update racing for the same details:** exactly one wins (3 of 3 rounds).
- **Lock timeout:** a blocked submission waited about 5 s, then got `409` and created nothing.
- **Unrelated submission during a held lock:** not delayed (under 0.1 s).
- **Clean-up:** no orphaned history, attachment rows, or files; no lock rows left behind.

**Browser checks (Phase 7):**
- the full public and staff workflow, including real uploads;
- tracking privacy;
- revision, requester update, approval, and rejection;
- internal notes and downloads;
- Assigned Personnel restrictions;
- no horizontal scrolling at 390 px.

The Phase 6 check covers the AI suggestion panel, review, initial assignment, and the Assigned Personnel view.

## 5. Live database protection during testing
- **No test touches `barangayassist_db`.**
- **Before and after each checkpoint:** the live database was compared table by table (row counts and `CHECKSUM TABLE`, leaving out `sessions` and `cache`), and `backend/storage` by file hash.
- **Every comparison matched,** apart from documented user activity (guest sessions and one staff sign-in) and the authorized Phase 7 migration.

## 6. Not yet tested
- **Phase 8 features** (not implemented).
- **Production-like environments:** HTTPS, a production web server, load, or backups.
- **Browsers:** only Microsoft Edge. Real mobile devices were not used; mobile was checked at 390 px by device emulation.
- **Accessibility:** no formal audit. Pages use labelled controls and accessible names, but no WCAG conformance testing has been done.
- **Research evaluation:** the ISO/IEC 25010 evaluation, user-acceptance testing, and evaluation of AI classification accuracy (which needs a provider and LGU-validated sample concerns) have not been done.
