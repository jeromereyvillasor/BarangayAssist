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
- **Network:** Laravel HTTP requests are blocked (`Http::preventStrayRequests()`). The Anthropic SDK uses its own HTTP client, so `ClaudeClassifier::httpClient()` throws in the testing environment unless a test binds a fake Guzzle handler; Claude tests use fake transports only. `phpunit.xml` forces `AI_PROVIDER` empty, and the isolated scripts force `AI_PROVIDER=`, `AI_API_KEY=` and `AI_EXTERNAL_CALLS_ENABLED=false` (`isolated-concern-flow.sh` also refuses to run if any AI classifier is active).
- **Queue:** jobs use the database queue on the same in-memory database; queue tests run a real worker against it.

**Latest result (2026-11-23): 729 tests, 6,504 assertions, all passing. Pint passes.**

Tests call the official `/api/v1` URLs. `tests/Feature/ApiVersioningTest.php` covers the deprecated `/api` alias:
- route parity (48 routes under each prefix, with the same methods, actions, and middleware);
- the `Deprecation` and `Link` headers on legacy success and error responses, and their absence under `/api/v1`;
- Sanctum sign-in through v1, shared rate limits, attachment URLs and downloads, and the JSON `404` for unknown versions.

`ProtectedRouteResponseTest` checks the JSON `401` on every protected route under both prefixes.

| Area | Folder | Tests | Assertions |
|---|---|---|---|
| Authentication, authorization, public API, API response contract, API versioning, overview, isolation, commands | `tests/Feature/*.php` | 79 | 1,407 |
| Administrative configuration (Phase 5, routing rules revised in Phase 8) | `tests/Feature/Admin` | 63 | 633 |
| AI components: sanitizer, response checks, provider binding, Claude adapter (fake transports: request contents, timeouts, failures, empty and malformed answers, network guard, credentials, switches, human confirmation before routing) | `tests/Feature/Ai` | 56 | 187 |
| Citizen concerns: submission, tracking, staff access (Phase 4) | `tests/Feature/Concerns` | 57 | 376 |
| AI-assisted classification, review, initial assignment (Phase 6, routing revised in Phase 8) | `tests/Feature/Review` | 45 | 439 |
| Event requests (Phase 7) | `tests/Feature/EventRequests` | 99 | 672 |
| Model factories | `tests/Feature/Factories` | 47 | 1,173 |
| List filtering and query counts | `tests/Feature/Filtering` | 41 | 328 |
| List sorting | `tests/Feature/Sorting` | 111 | 398 |
| Security hardening (CP-07) | `tests/Feature/Security` | 11 | 165 |
| Concern status lifecycle (Phase 8) | `tests/Feature/Lifecycle` | 44 | 195 |
| Assignment integrity (Phase 8) | `tests/Feature/Integrity` | 23 | 103 |
| Automatic routing (Phase 8) | `tests/Feature/Routing` | 21 | 182 |
| Demo seeder | `tests/Feature/Seeders` | 10 | 103 |
| Single-origin deployment: React routes and refresh, API/Sanctum/health/asset paths never answered by the React page, JSON 404 for unknown API paths (every method), security headers, CSP, HSTS, trusted proxies, `public/.htaccess`, queue cron entry, production `.env` template | `tests/Feature/Deployment` | 22 | 143 |

**List filtering (`tests/Feature/Filtering`):**
- `ListFilteringTest`:
  - Assigned Personnel scope combined with every concern filter (status, barangay, search, the awaiting flag, both date names), including `meta.total`;
  - the concern date names and their aliases, conflicting aliases, inclusive end dates for concerns and event requests;
  - boolean query values;
  - routing destination search and filters, and the admin category and barangay lists;
  - pagination metadata, a page past the end, and refused out-of-range or array values;
  - repeated, unknown, and conflicting parameters.
- `ListQueryCountTest`: each of the eight list endpoints is requested with 3 and then 15 records whose relations are filled in. The number of database queries must be the same both times, so a relation loaded once per row (an N+1 query) fails the test. The test compares the two counts rather than fixing an exact number.
- **Mutation check (2026-11-11):** each guarded behaviour was broken on purpose, one at a time, and the matching tests failed every time:
  - the routing search;
  - the assignee scope;
  - the new date names and the alias conflict rule;
  - the end-date comparison (a plain `<=` misses the last day on SQLite, where dates carry `00:00:00`);
  - the `true`/`false` handling;
  - two eager loads.

**Automatic routing (`tests/Feature/Routing/AutomaticRoutingTest.php`, plus rewritten routing tests in `Admin`, `Review`, `Concerns`, and `Factories`):**
- **Resolver:** exactly one usable municipal rule routes; none or an unusable one (inactive rule, office, or category, a legacy barangay rule, a barangay office, another category) is `ROUTING_MISSING`; two are `ROUTING_AMBIGUOUS` and nothing is chosen.
- **Review:** the confirmed category routes without creating an assignment and keeps For Review; an AI suggestion alone never routes; a corrected category routes by the correction; reclassification re-routes and clears a stale office; missing and ambiguous routing are recorded once, internally, with identifiers-only logs.
- **Confirm and assign with missing or ambiguous routing:** the category and one problem entry are committed, no assignment, `422`; an invalid confirmation is still rolled back completely.
- **Assignment:** only to the routed office and its personnel; a route that became invalid (office or rule deactivated, office made a barangay office) is refused; a rule changed during the assignment gives `409`; an assigned concern is never re-routed.
- **Administration:** municipality-wide rules only, municipal offices only, one active rule per category (also under the category lock), legacy rules only deactivated or annotated, coverage (routed, missing, ambiguous), and a preview that ignores the barangay and agrees with the resolver.
- **Visibility:** residents see the office only once assigned and never routing codes; routing entries contain no resident details.

**Assignment integrity (`tests/Feature/Integrity/AssignmentIntegrityTest.php`):**
- **Database guard (M2):** the guard is installed by the migrations; a second current assignment is refused; historical rows are unlimited; each concern keeps its own current assignment.
- **Migration:** it refuses existing duplicates, names the concern, and changes nothing; it applies after a correction and can be re-run; rollback removes only the guard and keeps every row.
- **Review workflow:**
  - one current assignment per review;
  - the standard `409` for an already-assigned concern, and for a duplicate refused by the database, with the whole review rolled back;
  - a concern whose status lags behind its current assignment cannot be reclassified.
- **Deactivated during the request:** an account, membership, office, or reviewer deactivated while the request runs (simulated right after the concern is locked) is refused; a reviewer moved to another role is refused.
- **Who may assign:** only reviewers (`403` for Assigned Personnel and residents, `401` for guests); the assignee cannot assign themselves; a code scan confirms that only `ConcernReviewService` writes assignments.
- **History:** a saved assignment cannot be rewritten, made current again, or deleted, only ended; the current assignment, the detail, and the dashboards stay consistent across history.
- **Lifecycle regression:** start work and resolve on an assignment made through the review.
- **Mutation check (2026-11-21):** 12 of 12 caught: no guard; no duplicate check in the migration; rollback that leaves the guard; duplicate not mapped to `409`; reviewer not re-checked; reviewer role not re-checked; eligibility not checked; assignee read from before the lock; rows rewritable; ended rows reopenable; rows deletable; the already-assigned check removed.

**Concern status lifecycle (`tests/Feature/Lifecycle/ConcernStatusLifecycleTest.php`):**
- **Allowed steps:** Start work and Resolve by the assignee; the public in-progress entry; the public resolution entry with `is_resolution`; the private internal note; the full lifecycle through the API; an Authorized Personnel account that is the current assignee.
- **Refused steps (`409`):** skipping to Resolved, starting work twice, any change after Resolved, and a stale `expected_status`. Nothing is written when refused.
- **Validation (`422`):** status and expected status values, remarks refused when starting work, resolution remarks required (missing, only spaces, too short, too long, not text), note length, and the 10 and 1,000 character limits accepted.
- **Authorization (`403`, D5):** Administrators, Authorized Personnel, and other Assigned Personnel who are not the assignee; residents; guests (`401`); a former assignee; an inactive office membership; an inactive account (also checked in the policy); a role that is no longer assignable; authorization before validation; the assignee check repeated inside the service.
- **Detail permissions:** `can_start_work` and `can_resolve` only for the assignee at the matching status, never for reviewers or through an inactive membership.
- **Visibility (D6):** public tracking shows the in-progress wording and the resolution remark, never the internal note; staff see the note marked internal.
- **Versioning:** the legacy `/api` alias with its `Deprecation` and `Link` headers, and no `Deprecation` header under `/api/v1`.
- **Mutation check (2026-11-17):** 13 of 13 caught: skipped step allowed, assignee not checked, inactive membership allowed, role not checked, inactive account allowed by the policy, resolution remark made internal, internal note made public, resolution flag not set, `expected_status` ignored, no re-check under the lock, remarks accepted when starting work, resolution remarks optional, and permission flags that ignore the policy.

**Security hardening (`tests/Feature/Security`):**
- `RecordAccessAndExposureTest`:
  - **Former assignee:** after a concern is reassigned, the former assignee gets `403` on its detail and photo download, no longer sees it in the list (including by reference search), and their dashboard count drops to 0, while the new assignee has access.
  - **List fields:** the staff concern and event request list items have exactly their allow-listed fields, with no contact details, submitter or organizer contacts, remarks, or reviewer, while the detail responses still include contacts.
- `AccountSignInLimitTest`: the per-account sign-in limit. The test checks:
  - 10 failures from 10 different IPs lock the account, even for the correct password, with `429` and `Retry-After` up to 900 s;
  - 9 failures do not lock it, and a successful sign-in clears the count;
  - the limit ends after 15 minutes;
  - letter case and spaces share one count, and other accounts are unaffected;
  - registered and unregistered addresses get the same answer;
  - the existing per email + IP limit still applies first.
- **Mutation check (2026-11-11):** 3 of 3 caught: not counting account failures, not clearing the count on success, and a policy that ignores whether the assignment is current.

**List sorting (`tests/Feature/Sorting/ListSortingTest.php`):**
- **What is covered:**
  - every allowed `sort` field on the six paginated lists, ascending and descending, plus a two-field sort for each list;
  - the unchanged default order of all eight lists;
  - stable pages when office names or staff names repeat;
  - history and tracking timelines staying oldest-first (the frontend reverses them);
  - 24 invalid `sort` values (unknown, related, empty, repeated, more than two, array, capitals, spaces, injection-style, too long, and the legacy alias), plus an empty `sort=`;
  - sorting combined with filters and pagination links, the Assigned Personnel scope, legacy-alias parity, and flat query counts;
  - authorization before validation: a malformed `sort` sent to each of the six lists by five caller types (signed out, resident, Assigned Personnel, Authorized Personnel, Administrator). Signed-out callers get `401` and roles without access get `403`, with no field errors; only roles that may use the list get the `422` (30 cases);
  - a field ending in a newline fails the character check (the pattern uses `\z`, not `$`).
- **How expected orders are computed:** in PHP from the stored values, not by repeating the controller's query.
- **Tie-breakers need a SQL-level test:** in the SQLite test database the primary key is the row ID, and tied rows come back in row-ID order even without a tie-breaker. The results alone therefore cannot prove the tie-breaker exists; MySQL makes no such promise. `test_paginated_queries_always_end_with_the_primary_key` checks the generated `ORDER BY` instead.
- **Mutation check (2026-11-11):** 10 of 10 deliberate breaks were caught:
  - the tie-breaker, the workflow status order, and the direction;
  - the allow-list, the two-field limit, the repeated-field check, and the array guard (without it, an array value caused a 500);
  - the concern default order;
  - the office and user default tie-breakers. These two were caught only after the SQL-level test was added.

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

**Model factories (`backend/database/factories`).** Test-only factories create records directly, without going through the public forms:

| Factory | Default record | States |
|---|---|---|
| `UserFactory` | Active Authorized Personnel account with a random password | `role($roleKey)` |
| `OfficeFactory` | Active municipal office named "Test Office …" | `inBarangay($barangay)`, `inactive()` |
| `PersonnelFactory` | Assigned Personnel account in a new test office | `inOffice($office)`, `inactive()` |
| `ConcernFactory` | Submitted concern with the initial public history entry | `forReview($reviewer, $category)`, `assigned($personnel, $reviewer)`, `inProgress($personnel, $reviewer)`, `resolved($personnel, $reviewer, $remarks)` |
| `EventRequestFactory` | Submitted event request with the initial public history entry | `underReview()`, `forRevision()`, `approved()`, `rejected()` (each takes an optional reviewer and remarks), `otherType($description)` |

- **Same records as the real workflow:**
  - reference numbers come from `ReferenceNumberService`, and mobile numbers are stored normalized;
  - event types and times follow the configuration, and proposed dates always fall within `EventRequestRules::earliestDate()` and `latestDate()`, the limits the public form validates. If `min_lead_days` is greater than `max_advance_days`, no valid date exists and the factory stops with an error instead of creating one;
  - each state writes the same fields and public history entries as `ConcernReviewService` and `EventRequestDecisionService`.
  - `tests/Feature/Factories` checks that factory data passes the real submission rules and works with tracking and the staff API.
- **Only valid workflow actors:**
  - Reviewers default to a new active Authorized Personnel account.
  - A supplied reviewer must be an active Administrator or Authorized Personnel account, the roles the policies allow; anyone else is refused with an error, and their role is never changed.
  - `assigned()` refuses personnel that `RoutingConfigurationService::assignmentProblem()` rejects.
  - `assigned()` makes sure the assignee's office is a usable routing destination for the concern's category and barangay.
    - When no rule applies, it creates one scoped to the barangay.
    - A rule that applies but is not usable, either municipality-wide (`barangay_id` empty) or for that barangay, is never changed or worked around; the factory stops instead.
    - A barangay office from another barangay is refused, as the administrator form does.
- **Atomic creation:**
  - `ConcernFactory` and `EventRequestFactory` run `create()` in a database transaction, which becomes a savepoint inside a test's own transaction. If a state refuses after the record was inserted (for example `assigned()` meeting an unusable routing rule), the record, its history, reviewer, personnel, routing rule, and assignment are all rolled back.
  - `count(n)->create()` is all-or-nothing.
  - **Limitations:** `createMany([...])` creates each record in its own transaction, so earlier records in the list are kept. `make()` is not covered: like any Laravel factory, it still creates related accounts such as the default reviewer. Use `create()` for workflow states.
- **Reference data:** the factories need the barangays, categories, and roles from `DatabaseSeeder`. Without them they stop with an explanatory error.
- **Not covered:** there are no In Progress or Resolved concern states, because Phase 8 has not defined how a concern reaches them.
- **When to use them:** tests of submission, validation and the duplicate rules still go through the public endpoints. Factories are for tests that need records already in a given state, or many records.

## 2. Frontend checks

```bash
cd frontend
npx tsc -p tsconfig.app.json --noEmit   # TypeScript
npx oxlint                              # lint
npm run build                           # production build
```

Latest result (2026-11-23): TypeScript passes, oxlint exits 0, and the build succeeds.

## 3. Isolated HTTP scripts (`backend/tests/Http`)

Each script starts a throwaway Laravel server on a scratch SQLite database with temporary uploads, cache, and sessions. It exercises the API over real HTTP at `/api/v1`, with cookies and CSRF, and fails if `backend/storage` changes. These scripts are where the CSRF check (`419` without the token) is proven on a real server, because Laravel skips CSRF verification while PHPUnit runs.

```bash
bash backend/tests/Http/isolated-concern-flow.sh        # port 8010
bash backend/tests/Http/isolated-admin-config-flow.sh   # port 8011
bash backend/tests/Http/isolated-ai-review-flow.sh      # port 8013
bash backend/tests/Http/isolated-event-request-flow.sh  # port 8017
```

| Script | What it covers | Latest result (2026-11-23) |
|---|---|---|
| Concern flow | Submission, photo handling, tracking, staff access | 26 / 26 |
| Configuration flow | Offices, accounts, personnel, municipality-wide routing (one rule per category, municipal offices only, preview ignoring the barangay), categories, barangays, sessions | 48 / 48 |
| AI review flow | Queued analysis with the test-only fake classifier, review, initial assignment, the status lifecycle (current assignee only, refused steps, public resolution, private notes, the legacy alias), privacy, logs | 74 / 74 |
| Event request flow | All 9 endpoints: CSRF, validation, uploads, duplicates, tracking privacy, every role, downloads, decisions, notes, requester update, sessions, lockout, rate limits, mass-assignment / SQL-like / file-name probes | 68 / 68 |

## 4. Manual verification scripts (`backend/tests/Manual`)

These are **run by hand** and are not part of the automated suite. They cover what in-memory SQLite cannot: real MySQL behaviour and real browsers. Each one is guarded so it can never use `barangayassist_db` or the live servers; see `backend/tests/Manual/README.md`.

| Script | Latest result |
|---|---|
| `mysql/run-migration-verify.sh`: the Phase 7 migration on MySQL 8.4.3 (temporary database `barangayassist_p7_verify`; 31 / 31 on 2026-11-21) | All checks pass: apply, 8-value enum, `is_public` definition, rows kept, rollback refused while internal notes exist, rollback restores the exact schema, re-runs after simulated partial failures, keys and indexes intact |
| `mysql/run-concurrency.sh`: concurrency on MySQL 8.4.3 (temporary database `barangayassist_p7_concurrency`, REPEATABLE-READ, database cache store) | All checks pass (see below); 19 / 19 on 2026-11-21 with 23 migrations |
| `mysql/run-routing-verification.sh`: automatic routing concurrency on MySQL (temporary database `barangayassist_p8_routing`): competing administrator rules, rule changes racing an assignment, simultaneous confirmations without a route | **Prepared, not yet run** (awaiting approval of the database account and isolation plan) |
| `mysql/run-assignment-integrity.sh`: migration M2 and assignment concurrency on MySQL 8.4.3 (temporary database `barangayassist_p8_assignment`, REPEATABLE-READ). Fixtures updated on 2026-11-22 to give each office its own category (one active rule per category); **not re-run since** | 29 / 29 (2026-11-21), see below |
| `browser/phase6-review-stack.sh`: Phase 6 screens, the routed-office-only review form, the administrator routing page, and the Phase 8 status actions in headless Edge on an isolated stack | 39 / 39 (2026-11-22). Earlier: | 32 / 32 (2026-11-21, twice; one earlier run that day stopped at step 29 with "The server could not be reached" from the scratch PHP server and did not recur) |
| `browser/phase7-event-request-stack.sh`: Phase 7 (event suggestion) screens in headless Edge on an isolated stack | 39 / 39 (2026-11-23, after the Event Suggestions wording change) |
| `mysql/run-fresh-install-check.sh`: fresh deployment rehearsal on MySQL 8.4.3 (temporary database `barangayassist_fresh_check`): all 23 migrations on an empty database, base seeders twice, migration M2's virtual column, unique index and duplicate refusal, `DemoRoutingSeeder` with `APP_ENV=staging` twice (no duplicates) and its production refusal, M2 rollback and re-apply, baseline migrations refusing a full rollback | 21 / 21 (2026-11-23) |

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

## Deployment package checks

- `bash deploy/build-package.sh` (2026-11-23): package built outside the repository, built-in checks pass (no `.env`, tests, dev packages, logs, uploads, SQL, or `backend/.htaccess`; required runtime files present). 11,154 files, 69 MB.
- Production-mode smoke test of the package (`APP_ENV=production`, `APP_DEBUG=false`, throwaway SQLite database, `php artisan serve`): 19 / 19. `/`, `/login`, and nested routes serve the React app; built assets load with the JavaScript type; a missing asset is a 404, not HTML; `/api/v1/health`; JSON 404 for unknown API paths with GET and POST; `401` for staff routes without sign-in; `/sanctum/csrf-cookie`; `/up`; `/.env` is not served; CSP and `nosniff` headers; no trace in error responses; sign-in with the session cookie and CSRF token, then a signed-in staff request.
- Headless Edge against the packaged app: `/`, `/login`, and `/concerns/submit` render, with **0** Content-Security-Policy violations in the browser console.
- Not verifiable locally: MariaDB (the host's engine), Apache/LiteSpeed `.htaccess` behaviour, HTTPS, and cron. They are in the online smoke test of `DEPLOYMENT.md`.
