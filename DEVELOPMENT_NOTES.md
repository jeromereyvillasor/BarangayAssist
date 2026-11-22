# Development Notes

The source of truth for requirements is the revised research documentation (`BarangayAssist_Revised_Draft`, Chapters 1–3). These notes track implementation progress against it.

## Phase status

| Phase | Scope | Status |
|---|---|---|
| 1 | Requirements review and project foundation | **Complete** (moved to Laravel on 2026-11-03, see below) |
| 2 | UI/UX design system and public landing page | **Complete.** Tokens, core components, landing page, and the staff workspace layout. |
| 3 | Database and core backend (authentication, authorization) | **Complete** (2026-11-03). Sanctum cookie sign-in, logout, current user, rate limiting, attempt logging, role-protected routes, the Staff Login page, and the staff dashboard. Record-level policies arrive with the first record endpoints (Phase 4). |
| 4 | Concern management (submission, reference numbers, tracking) | **Complete** (2026-11-04). Public submission with an optional photo, random reference numbers, tracking with mobile-number verification, and read-only staff list/detail/photo access. |
| 5 | Administrative configuration: offices, staff accounts, personnel, routing destinations, concern categories, barangays | **Complete** (2026-11-04, commit `087a6ad`). Administrator-only API and pages; no schema changes. |
| 6 | AI-assisted classification, routing review, and human-confirmed initial assignment | **Complete** (2026-11-05, commit `d37ade3`). Provider abstraction with "not configured" and test-only fake classifiers, queued analysis, human review, and initial assignment; no schema changes. Claude (Anthropic) classifier added later on `feature/automatic-routing`, with external calls off by default (`AI_EXTERNAL_CALLS_ENABLED=false`). |
| 7 | Event request management | **Complete** (2026-11-05 to 2026-11-06, commit `9c74b80`; checkpoints CP0–CP4 plus the CP4 corrective fix; documentation in CP5). Public submission with documents, tracking, requester updates, staff review and decisions, internal notes, and duplicate protection. One additive migration, applied to `barangayassist_db` on 2026-11-05. AI is not used. |
| 8 | Status management and summary reports | **In progress.** Requirements in `docs/REQUIREMENTS_SPECIFICATION.md` (2026-11-17). Part 1, the concern status lifecycle, is merged (pull request #9). Part 2, assignment integrity, is merged (pull request #10; migration M2 not applied to `barangayassist_db`). Part 3, automatic municipal routing, is implemented on `feature/automatic-routing` (see below). Automatic personnel assignment, dashboards, and reports are not implemented yet. |
| 9 | Testing and ISO/IEC 25010 evaluation preparation | Pending |

After Phase 7, a series of **API improvement checkpoints** (CP-01 to CP-07, applying the Laravel API Master Class to this project) improved the API and the developer documentation without changing the research scope. See "API improvement checkpoints" below. They are separate from Phase 7's own checkpoints (CP0 to CP5).

**Next stage (2026-11-17):** the requirements for the concern status lifecycle, municipality-wide automatic routing, hybrid personnel assignment, dashboards, Event Suggestions (with the Deferred status), and the AI provider adapter are consolidated in `docs/REQUIREMENTS_SPECIFICATION.md`. Every item there is labelled CONFIRMED, PROPOSED, or PENDING APPROVAL. On 2026-11-17 the project owner confirmed decisions D5, D6, D7, D9, D11, D12, D16, and D17 (section 17.1). Migrations M1 (Deferred), M2 (one current assignment per concern), and M3 (configuration audit log) are approved in principle only: each still needs review, temporary-MySQL testing, and separate approval before it is applied to `barangayassist_db`. The remaining decisions are listed in section 17.2. Nothing in it is implemented yet.

## Phase 8, part 3 — automatic municipal routing (2026-11-21 to 2026-11-22)

Branch `feature/automatic-routing`, from `main` at `75482eb`. It implements section 5 of `docs/REQUIREMENTS_SPECIFICATION.md` with decisions Q1 to Q9 (confirmed 2026-11-21).
- **Responsibilities:** the AI suggests a category; a person confirms it; the routing resolver decides the municipal office; a reviewer chooses personnel of that office. Nothing is assigned automatically.
- **Resolver:** `RoutingConfigurationService::municipalDestination()` returns a `RoutingDecision`. Exactly one active municipality-wide rule with an active category and an active municipal office routes the category; otherwise `ROUTING_MISSING` or `ROUTING_AMBIGUOUS`. It is used by the review, the AI suggestion (information only), the reviewer's routing options, and the administrator preview and coverage.
- **Review:** routing runs inside the review transaction, stores `concerns.office_id`, keeps For Review, and records routing problems once as internal history entries.
  - Assignment is only to the routed office; the routing rule is locked and checked again.
  - Confirm and assign with missing or ambiguous routing keeps the confirmation and the problem and refuses only the assignment (`422`).
- **Administration:**
  - municipality-wide rules only, municipal offices only;
  - one active rule per category, checked again under a category row lock;
  - legacy barangay rules can only be deactivated or annotated;
  - the preview ignores `barangay_id`.
- **Residents** see the office only once the concern is assigned.
- **No migration, no seeder, no change to `barangayassist_db`.** A read-only audit for the live configuration is in `backend/tests/Manual/mysql/routing-audit.sql`.
- **Verification (2026-11-22):**
  - PHPUnit 672 tests and 6,155 assertions;
  - HTTP scripts 216 / 216;
  - browser check 39 / 39;
  - mutation check 15 of 15;
  - the scratch-MySQL routing script `run-routing-verification.sh` is prepared but **not run yet**, and `run-assignment-integrity.sh` (fixtures updated) is not re-run.
- **Tests rewritten** because their old expectations contradicted the approved rules: barangay-first routing and barangay-specific rule creation in `RoutingDestinationManagementTest`, `RoutingEligibilityTest`, `ConcernClassificationTest`, `ConcernReviewTest`, `ConcernTrackingTest`, and `ModelFactoryTest`. `ConcernFactory::assigned()` now routes the category to the assignee's office.
- **Known limitations:**
  - concerns confirmed before this feature show as not routed until confirmed again;
  - an administrator activating a second rule while an assignment runs is not seen by that assignment's lock (the category lock in the administrator form prevents the second rule; MySQL proof pending).

## Phase 8, part 2 — assignment integrity (2026-11-21)

Branch `feature/assignment-integrity`, from `main` at `8518389`. It implements decision D9 and requirements SEC-2, SEC-5, SEC-6, and SEC-10 of `docs/REQUIREMENTS_SPECIFICATION.md`.
- **Database guard (migration M2, `2026_11_21_100001_add_current_assignment_guard_to_assignments`):**
  - **MySQL:** a **virtual** generated column `current_concern_id` with the unique index `uq_assignments_current_concern`.
  - **SQLite:** a partial unique index.
  - **Why virtual:** a stored generated column was refused by MySQL 8.4.3 (error 1215), because `fk_assignments_concern` cascades. This was found with a probe on a scratch database.
  - **Safety:** the migration refuses, changing nothing, if duplicates exist. Its rollback removes only the guard.
  - **Not applied to `barangayassist_db`.** Run the read-only duplicate check in `docs/DATABASE_DOCUMENTATION.md` (table 10) first; applying needs separate approval.
- **Locking and re-checks:** `ConcernReviewService` now locks, after the concern row, the office, the personnel record, and the reviewer's and assignee's accounts (accounts by ascending `user_id`). It checks eligibility and the reviewer's permission again from those locked rows. A deactivated reviewer gets `403`. A duplicate refused by the database is answered with the standard `409`.
- **History:** the `Assignment` model allows only ending an assignment (`is_current` true → false); rewriting, reopening, and deleting are refused.
- **Verification:**
  - PHPUnit: 644 tests and 5,896 assertions; the new `tests/Feature/Integrity` has 23 tests; mutation check 12 of 12.
  - Scratch MySQL: `run-assignment-integrity.sh` 29 of 29. A second run with the new locks removed failed 7 checks: assignments were created for an account, membership, and office that had just been deactivated, and for a deactivated reviewer. This shows the locks are needed.
  - Regression: HTTP scripts 215 of 215; the Phase 7 MySQL scripts 31 of 31 and 19 of 19 (their migration counts are now computed); the browser check 32 of 32 on its second and third runs (the first run stopped once on "server could not be reached").
- **Not in this branch:**
  - SEC-3 (viewing through an inactive membership), still PROPOSED;
  - D2, D3, D4, D21, D22, which stay pending;
  - routing and automatic assignment.

## Phase 8, part 1 — concern status lifecycle (2026-11-17)

Branch `feature/concern-status-lifecycle`, from `main` at `4adc7df`. It implements section 7 of `docs/REQUIREMENTS_SPECIFICATION.md` with the decisions confirmed on 2026-11-17 (D5, D6, D7) and the approved plan.
- **Endpoint:** `POST /api/v1/staff/concerns/{concern}/status` moves a concern Assigned → In Progress → Resolved, one step at a time (`ConcernStatusService`).
- **Who:** only the current assignee, with an active account, an assignable role, and an active office membership (`ConcernPolicy::updateStatus`). Administrators and Authorized Personnel who are not the assignee, former assignees, and inactive memberships get `403`.
- **Visibility:** the resolution remark is public (`is_resolution = 1`); the optional internal note is a separate private entry. The in-progress public remark uses interim wording (D19 pending).
- **Integrity:** one transaction; the concern row is locked, then the assignee's account row, and the assignee check is repeated under the lock; a stale `expected_status`, a skipped or backward step, and any change after Resolved give `409`; deadlocks are retried.
- **Concern detail:** `permissions.can_start_work` and `permissions.can_resolve` (ST-10, using the existing `permissions` object).
- **Frontend:** a "Progress" section on the staff concern page, shown only to the assignee, with confirmation dialogs. Public tracking needed no change: it already shows these statuses and marks the resolution entry.
- **Factories:** `ConcernFactory::inProgress()` and `resolved()`.
- **No changes to:** the schema (no migration), the review and assignment rules, or the public tracking response.
- **Verification:** 621 tests and 5,793 assertions; mutation check 13 of 13; HTTP scripts 215 of 215; Phase 6 browser check 32 of 32 including the new actions. The route-parity count moved from 47 to 48 routes per prefix.
- **Not covered here:** `ConcernPolicy::view` still does not check that the membership is active (SEC-3, branch `feature/assignment-integrity`), and row locking is not yet exercised on real MySQL for this endpoint.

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

## API improvement checkpoints (2026-11-10 to 2026-11-11)

Each checkpoint was developed on its own branch and merged into `main` through a GitHub pull request after the project owner's review. None of them changed the database schema.

**CP-01 — API response contract** (commit `574a7ab`, pull request #1, 2026-11-10)
- `GET /api/health` returns the standard failure envelope (`{ "success": false, "message": "The database is unavailable." }`, HTTP 503) when the database is unreachable. Before, it answered 503 with `"success": true`.
- `Controller::ok()` refuses any non-2xx status, so `success` always matches the HTTP status.
- `tests/Feature/ApiResponseContractTest.php` covers the success shapes and every error mapping in `bootstrap/app.php`. The contract is documented in `docs/API_DOCUMENTATION.md`.
- The course's `{ data, message, status }` format was not adopted: every frontend call depends on `{ success, data }`.

**CP-02 — model factories** (commit `cb11d20`, pull request #2, 2026-11-10)
- Test-only factories for offices, personnel, concerns, and event requests, beside the existing `UserFactory`. The models only gained `HasFactory`.
- The states mirror the real workflows:
  - concerns: `forReview`, `assigned`;
  - event requests: `underReview`, `forRevision`, `approved`, `rejected`, `otherType`.
- Only valid workflow actors are accepted: reviewers must be active Administrators or Authorized Personnel, and assignees must pass `RoutingConfigurationService::assignmentProblem()`. `assigned()` also ensures a usable routing destination and never works around an inactive rule.
- Proposed dates come from `EventRequestRules`, and impossible date limits stop the factory. Creation runs in a transaction, so a refused state leaves no partial records.
- See "Model factories" in `docs/TESTING.md`.

**CP-03 — API versioning** (commit `3f32900`, pull request #3, 2026-11-11)
- `/api/v1` is the official prefix. The unversioned `/api/...` URLs remain as a temporary, deprecated alias of the same routes, middleware, and rate limits; there is no controller duplication.
- `App\Http\Middleware\DeprecatedApiAlias` adds two headers to every response under the alias, including errors and unknown paths:
  - `Deprecation: @1794240000`, the RFC 9745 form of 2026-11-10 00:00 Asia/Manila, the deprecation date the project owner approved;
  - `Link: </api/v1/...>; rel="successor-version"`.
- No removal date has been approved, so no `Sunset` header is sent. The prefix and the date are defined in `App\Support\ApiVersion`.
- The React client, the attachment URLs, the PHPUnit tests (307 URLs), and the HTTP scripts (139 URLs) use `/api/v1`.
- `tests/Feature/ApiVersioningTest.php` covers route parity (47 routes under each prefix at CP-03; 48 since the Phase 8 status endpoint), the headers, Sanctum through v1, shared rate limits, attachments, and unknown versions.

**CP-04 — API documentation and developer experience** (commit `bf166c8`, pull request #4, 2026-11-11)
- **`composer setup` is now non-destructive.** It no longer runs `php artisan migrate --force` or frontend npm commands, and it generates `APP_KEY` only when `.env` has none.
- **README:** the Node.js requirement (20.19+ or 22.12+, required by Vite 8), `composer dev`, `composer test`, `VITE_API_TARGET`, and a troubleshooting section. The fixed test count was replaced by a link to `docs/TESTING.md`.
- **API documentation:** how to call the API directly (CSRF cookie, cookie jar, frontend `Referer`), and clearer list filter and validation rules.
- **CSRF documentation corrected** (`docs/API_DOCUMENTATION.md`, `docs/SECURITY.md`): the CSRF check applies to requests from the web app. Other clients get no session (sign-in is refused), and public endpoints still validate and rate-limit them. Application behaviour was not changed.

**CP-05 — API query filtering** (commit `da68b51`, pull request #5, 2026-11-11)
- **Routing destinations:** `search` now matches the category or office name. Before, it was validated but ignored.
- **Concern dates:** `date_from` / `date_to` are the preferred names for the submission-date filter, matching the event request list. `from` / `to` stay accepted as aliases, and an alias with a different value from its new name is `422`. The staff concern page sends the new names and still reads old bookmarked URLs.
- **Event request dates:** the proposed-date range uses plain comparisons (`>=` start, `<` the day after the end) instead of `whereDate()`, so the column's index can be used. Results are unchanged, including the last day on SQLite.
- **Boolean flags:** `awaiting_review` and `awaiting_decision` also accept `true` and `false` in any letter case; other values are `422`.
- **Tests:** new `tests/Feature/Filtering` folder:
  - the Assigned Personnel scope with every concern filter;
  - query-count (N+1) tests on all eight list endpoints;
  - pagination, invalid, array, repeated, unknown, and conflicting parameters.
- **No changes to:** the schema, indexes, permissions, sorting, or the filters available on each list.

**CP-06 — API sorting** (commit `d76dccd`, pull request #6, 2026-11-11)
- **Stable order:** offices and staff accounts now end their default order with the primary key, because names can repeat and pages could otherwise overlap or skip rows. So do the admin office and user lookups and the event request detail's "same date" list.
- **A `sort` parameter on the six paginated lists:**
  - up to two allow-listed fields, with `-` for descending;
  - the primary key is always appended;
  - without `sort`, the default order is unchanged;
  - invalid values are `422`.
- **How it is built:** the trait `App\Http\Requests\AcceptsSortParameter` maps public names to fixed columns, so client text never reaches the query.
- **Statuses in workflow order:** the concern and event request statuses sort in workflow order through a `CASE` over the model's status constants. MySQL already sorts an `ENUM` by its declared order, but SQLite would sort it alphabetically.
- **Not sortable:** categories and barangays, which are not paginated, still ignore `sort`.
- **No changes to:** the frontend, the schema, indexes, or permissions.

**CP-07 — focused security hardening** (commit `c6af8af`, pull request #7, 2026-11-11). It follows a read-only audit that found no critical, high, or medium issues.
- **Per-account sign-in limit:** 10 failed attempts per normalized email from any IP within 15 minutes, in addition to the existing limits. It counts unregistered addresses too, so it reveals nothing, and a successful sign-in clears it. It uses the existing rate limiter and cache; no new table.
- **New tests:** a former assignee loses access after reassignment; the staff list responses expose only their allow-listed fields.
- **Deployment documentation:** `SESSION_SECURE_COOKIE` in `.env.example` (left empty for local development); trusted proxies, HTTPS, and security headers in `docs/SECURITY.md`.
- **Pending privacy decision:** Assigned Personnel see the resident's contact details for concerns currently assigned to them. This is recorded in `docs/ROLES_AND_PERMISSIONS.md` as pending LGU/DPO confirmation under RA 10173.
- **No changes to:** authorization rules, the schema, or the frontend.

## Phase 7 — barangay event request management (2026-11-05 to 2026-11-06)

**Scope** (research FRs 123–128: submit an event or activity request with its proposed date, time, and venue, and supporting documents when required; evaluation by authorized personnel; approve, reject, or request more information or revision; the requester tracks the status). Event requests are **independent of the concern workflow** and **never use AI**: every decision is made and recorded by a signed-in reviewer. The concern workflow was not changed.

**Status:** implemented and verified, committed as `9c74b80`. The CP5 documentation and manual verification scripts were committed separately.

### Project-owner decisions (E1–E15, approved 2026-11-05)

Values marked **[Interim]** are placeholders pending confirmation by the LGU or its Data Protection Officer (DPO). They are not official LGU policy.

| # | Decision |
|---|---|
| **E1** | Staff-only internal notes, made possible by one small additive migration: `event_request_history.is_public` (default true) and the `internal_note` decision value. |
| **E2** | While a request is For Revision, the requester can edit the details and/or add documents through tracking, with a required response note. The history records a summary of the changed fields; there is no snapshot table. |
| **E3** | Event types are a configurable list in `config/barangayassist.php`: six generic types plus "Other". **[Interim, pending LGU]** |
| **E4** | Supporting documents are optional: up to 3 files, 5 MB each, JPG, PNG, or WebP (re-encoded) or PDF (download-only). Which documents are mandatory is for the LGU to decide. |
| **E5** | Date rules: at least 3 days ahead, at most 365 days ahead; the end time must be after the start time; 1–100,000 attendees. **[Interim, pending LGU]** |
| **E6** | Administrators and Authorized Personnel review municipality-wide. Assigned Personnel and the resident role have no event request access. Barangay-scoped reviewers are deferred (they need an LGU rule and an account-to-barangay link). |
| **E7** | Approved and Rejected are final. |
| **E8** | "Start review" is an explicit staff action, so the requester sees For Review. Approving or rejecting straight from Submitted is also allowed. |
| **E9** | Duplicate rule: the same mobile number, proposed date, and title (ignoring case and surrounding spaces) while an existing request is still open. |
| **E10** | Rejection from For Revision is allowed, with a required reason (for requesters who never respond). |
| **E11** | No email or SMS notifications. Requesters use the tracking page. Notifications would need LGU approval and a mail or SMS service. |
| **E12** | The public timeline shows decisions and their remarks, but never reviewer identities or internal notes. |
| **E13** | An interim privacy notice on the public form. The final wording and the data-retention period come from the LGU or its DPO. **[Interim, pending LGU/DPO]** |
| **E14** | The "other requests on the same date" panel is information for staff only and never decides or blocks anything (the research document states that submission does not guarantee venue availability). |
| **E15** | Correct the stale architectural decision 11 (sequential reference numbers). Done in CP5; see "Architectural decisions". |

### Checkpoints

The final specification numbered testing as CP5 and documentation as CP6. During the work, the project owner merged integration testing into CP4, so documentation became CP5. The checkpoints below are as carried out.

**CP0 — baseline (2026-11-05 07:09).** Read-only snapshot of `barangayassist_db` (row counts and `CHECKSUM TABLE` for 23 tables, leaving out `sessions` and `cache`) and file hashes for the 16 files in `backend/storage`. All three event tables were empty.

**CP1 — migration and live migration (2026-11-05)**
- **Migration** `2026_11_05_100001_add_visibility_to_event_request_history`, an ordinary (not baseline) migration:
  - adds `internal_note` to the `decision` enum (8 values);
  - adds `is_public TINYINT(1) NOT NULL DEFAULT 1` after `remarks`, so existing rows stay public;
  - is safe to re-run after a partial failure, keeps a compatible `is_public` column that already exists, and refuses an incompatible one before changing anything;
  - its `down()` **refuses to run while internal notes exist** and never deletes rows.
- **Tests on SQLite:** `EventRequestHistoryVisibilityMigrationTest`, 8 tests.
- **Dry run:** `php artisan migrate --pretend` on the live connection showed exactly the two additive statements.
- **MySQL verification:** on the temporary database `barangayassist_p7_verify` (MySQL 8.4.3, strict mode), **30 of 30 checks** passed:
  - apply, enum order, and the column definition;
  - existing rows kept;
  - foreign keys and indexes identical;
  - rollback refused while a note exists, and an exact schema restore without notes;
  - re-runs after simulated partial failures.

  The first run had 6 false failures from comparing whole `SHOW CREATE TABLE` text, which includes the changing `AUTO_INCREMENT` counter. The comparison was changed to strip the counter and the full run repeated on a fresh temporary database. The temporary database was dropped after exact-name checks.
- **Live migration, first attempt: stopped.** The pre-migration snapshot differed from CP0: `login_attempts` had one more row and `users` one changed row. Read-only checks showed one ordinary successful sign-in to the reviewer account (`last_login_at` and `updated_at` updated), not part of this work. Nothing was run.
- **Live migration, after the project owner's authorization.** A new baseline was saved at 2026-11-05 22:57:29, and every precondition passed:
  - connection `mysql` / `barangayassist_db`, MySQL 8.4.3, no overrides, no cached config;
  - this migration the only pending one;
  - storage hashes unchanged.

  `php artisan migrate` then completed in 118 ms (exit code 0, batch 2).
- **Verification after the live migration:**
  - the enum has all 8 values in order; `is_public` is `tinyint(1) NOT NULL DEFAULT '1'`, directly after `remarks`;
  - `event_request_history` had 0 rows before and after;
  - foreign keys (`fk_erh_event_request` cascade, `fk_erh_reviewed_by` restrict) and indexes unchanged;
  - the only other change is `migrations`, which gained this migration's own row (21 → 22). Every other table matches the new baseline;
  - `backend/storage` unchanged.

**CP2 — backend (2026-11-05)**
- **Configuration:** the `event_requests` section and the event rate limits in `config/barangayassist.php`.
- **Shared services extended:** `ReferenceNumberService::eventRequest()` (`BA-E-YYYY-XXXXXXXX`); `AttachmentStorageService::storeEventDocument()`, which shares the image re-encoding with concern photos (concern behaviour unchanged).
- **Models:** open and final status lists and public-history relations on `EventRequest`; `is_public` and the decision lists on `EventRequestHistory`; `isPdf()` on `EventRequestAttachment`.
- **Services (`app/Services/EventRequests/`):** `EventRequestSubmissionService`, `EventRequestTrackingService`, `EventRequestResubmissionService`, `EventRequestDecisionService`, `EventRequestNoteService`, `EventRequestDuplicateGuard`.
- **Requests:**
  - public: `EventRequestRules` (shared field rules), `StoreEventRequestRequest`, `TrackEventRequestRequest`, `ResubmitEventRequestRequest`;
  - staff: `ListEventRequestsRequest`, `EventRequestDecisionRequest`, `StoreEventRequestNoteRequest`.
- **Resources:** `PublicEventRequestResource`, `StaffEventRequestListResource`, `StaffEventRequestDetailResource`.
- **Controllers:** `Public/EventRequestSubmissionController`, `Public/EventRequestTrackingController`, `Staff/EventRequestController`, `Staff/EventRequestAttachmentController`, and `PublicLookupController::eventTypes()`.
- **Authorization:** `EventRequestPolicy`, plus the `role:administrator,authorized_personnel` route middleware.
- **Rate limiters:** `event-submit`, `event-track`, `event-resubmit` in `AppServiceProvider`.
- **Status rules** (see `docs/WORKFLOWS.md` for the full table):
  - staff decisions: `start_review`, `request_information`, `request_revision`, `approve`, and `reject`, each allowed only from listed statuses;
  - each decision carries `expected_history_id`, and a decision based on an outdated view gets `409`;
  - decisions run in a transaction with the request row locked;
  - internal notes never change the status;
  - anything else is refused with `409`.
- **Tests:** 85 new, for 93 event request tests in total. The full suite reached 332 tests and 2,732 assertions.

**CP3 — frontend (2026-11-05)**
- **Public pages:** `/event-requests/submit` and `/event-requests/track`, which replace the "module not yet available" placeholders. The track page includes the requester update form while a request is For Revision.
- **Staff pages:** `/staff/event-requests` and `/staff/event-requests/:eventRequestId`, lazy-loaded and limited to administrators and authorized personnel.
- **Components (`components/eventRequests/`):** `EventDetailsFields`, `DocumentsInput`, `EventRequestTimeline`, `ResubmitForm`, `DecisionPanel`, `InternalNoteForm`, and `eventRequestRules.ts`.
- **API layer:** `services/eventRequests/eventRequestService.ts` and `types/eventRequest.ts`.
- **Other changes:**
  - an "Event Requests" menu entry (`StaffLayout`) and a dashboard link to requests awaiting a decision;
  - the landing-page track panel now shows the `BA-E-…` example;
  - labels for decisions and actions.
- **Defect found and fixed:** the update form's event type select showed blank, because its value was set before the type list arrived. Stored data was never affected. `ResubmitForm` now loads the types first.
- **Bundle:** the main bundle is now 451.47 kB (132.45 kB gzipped) plus a 164.27 kB shared chunk. Vite's 500 kB warning no longer fires.

**CP4 — integration testing and hardening (2026-11-06)**
- **New script:** `backend/tests/Http/isolated-event-request-flow.sh`, with 68 of 68 real HTTP checks across all 9 endpoints.
- **MySQL concurrency** on the temporary database `barangayassist_p7_concurrency`:
  - row locks, simultaneous decisions, notes against decisions, updates against rejections, and partial-failure rollbacks all passed;
  - **one defect confirmed:** 8 identical submissions sent at the same instant were **all created** (3 of 3 rounds). The duplicate check was a plain read before the insert transaction, so simultaneous requests could not see each other.
- **Browser checks:** Phase 7 39 of 39, Phase 6 regression 21 of 21.

**CP4 corrective fix — duplicate-submission race (approved and accepted 2026-11-06)**
- **Mechanism:** `EventRequestDuplicateGuard::exclusively()` wraps the duplicate check **and** the whole save (transaction and document storage) in `Cache::lock('event-request-submit:<sha1>', 10)->block(5, …)`.
- **Lock key:** SHA-1 of the normalized mobile number, the date, and the trimmed, lower-cased title. These are the same three values the duplicate rule compares, so unrelated submissions never wait for each other.
- **Release:** the lock is released only after the save commits. `block()` releases it in a `finally` clause on every path: success, duplicate refusal, validation or storage failure, and database error.
- **Busy lock:** still held after 5 seconds, the request gets `409` with `EventRequestDuplicateGuard::BUSY_MESSAGE` and nothing is created.
- **Resubmissions:** take the lock for the **new** values when the title or date changes. Otherwise no lock is taken, because the row lock and the For Revision check already serialize updates to one request.
- **Infrastructure:** on live, the lock uses the existing `cache_locks` table (`CACHE_STORE=database`). No migration was needed.
- **Settings:** `duplicate_lock_seconds` (10) and `duplicate_lock_wait_seconds` (5) in `config/barangayassist.php`.
- **Tests:** `EventRequestDuplicateLockTest`, 6 new tests and 43 assertions.
- **Verified on MySQL:**
  - 8 identical submissions at once: exactly 1 created and 7 refused (3 of 3 rounds);
  - simultaneous resubmissions to the same details: one applied, one refused;
  - lock timeout: `409` after about 5 s, nothing created;
  - an unrelated submission was not delayed;
  - no lock rows, orphaned records, or files left behind.
- **Test tooling:** the browser-stack scripts now stop only processes listening on their own ports, instead of calling `taskkill` with a Git Bash process ID.

**CP5 — documentation (2026-11-06 to 2026-11-09)**
- The five existing documents were updated and five new ones written: `docs/ARCHITECTURE.md`, `ROLES_AND_PERMISSIONS.md`, `WORKFLOWS.md`, `SECURITY.md`, `TESTING.md`.
- The manual MySQL and browser verification scripts were copied into `backend/tests/Manual/` with safeguards:
  - the MySQL scripts refuse `barangayassist_db`, `APP_ENV=production`, and a temporary database that already exists;
  - the browser scripts refuse the live servers' ports (8000 and 5173);
  - no fixed passwords (random per run).
- The 10 `EVENT_*` keys were added to `backend/.env.example` with the configured defaults.

### Verification (latest, 2026-11-06)
- `php artisan test`: **338 tests, 2,775 assertions**, all pass, including 99 event request tests (672 assertions). Pint passes.
- TypeScript, oxlint, and the production build pass.
- **Isolated HTTP scripts:** concern 26/26, configuration 47/47, AI review 57/57, event requests 68/68.
- **Browser checks:** Phase 7 39/39, Phase 6 regression 21/21.
- **MySQL:** migration verification 30/30; concurrency checks all pass (see `docs/TESTING.md`).
- **Integrity:** at every checkpoint, `barangayassist_db` (23 tables, row counts and `CHECKSUM TABLE`, leaving out `sessions` and `cache`) and `backend/storage` (16 file hashes) matched their baselines. The only exceptions are the documented staff sign-in before the live migration and the authorized migration itself. No seeders, cleanup commands, or queue workers were run, and `.env` was not changed.

## Phase 6 — AI-assisted classification, review, and initial assignment (2026-11-05)

**Scope** (research FRs "analyze the concern description", "produce a suggested concern category and a routing recommendation", "display the AI-generated category and routing recommendation", "confirm or modify ... before the concern is assigned"; Figure 3.9; methodology steps 3–4). **No schema change**: the existing `ai_classifications`, `concerns`, `assignments`, and `concern_status_history` columns cover the scope.

**Project-owner decisions (D1–D12, C1–C11)**
- **Provider deferred (D1, D8).** Only two classifiers exist: `UnconfiguredClassifier` (the default; every analysis is recorded as `failed` / `not_configured`) and `FakeClassifier` (bound only when `APP_ENV=testing` and `AI_PROVIDER=fake`, so fake suggestions can never reach the live database). *(Superseded on `feature/automatic-routing`: the owner chose Claude (D14); `ClaudeClassifier` is bound only with `AI_PROVIDER=anthropic`, a key, and `AI_EXTERNAL_CALLS_ENABLED=true`, which is off by default. D15 is still pending.)* External processing needs LGU/DPO approval, an approved privacy notice, and a review of the provider's retention and model-training terms.
- **Category from the AI, destination from the rules.** The AI may only pick one of the active category IDs it is given (`ClassifierResponseValidator` rejects anything else as `invalid`). The office and personnel come from `RoutingConfigurationService`, so invented office or personnel IDs are impossible. With no applicable rule, no destination is suggested (D6).
- **Data sent (D8):** the description, with phone numbers and email addresses removed and limited to 5,000 characters (`DescriptionSanitizer`), and the active categories. Never names, contact details, reference numbers, location, barangay, or photos. Names written inside a description cannot be removed reliably.
- **Queued analysis (D2).** `ConcernSubmissionService` queues `ClassifyConcern` after the transaction commits; a queueing error is logged and never fails the submission. Temporary service errors are retried (`AI_MAX_ATTEMPTS`, default 2, backoff 15 s / 60 s); the final outcome is stored once. A job finds nothing to do once personnel have classified or assigned the concern.
- **Status (D4).** After any final outcome, `submitted` → `for_review` with a neutral public remark. Reviewers can also work on `submitted` concerns when no worker runs (C1).
- **Certainty (D5).** No numbers are shown. "Uncertain" means no category was returned or the confidence is below `AI_LOW_CERTAINTY_THRESHOLD` (0.6). Confidence is kept for Phase 9.
- **Review (D3, D7, D9, C2–C4).** A category alone confirms the classification (revisable until assignment). A category with office and personnel also creates the initial assignment and moves the concern to `assigned`. Remarks are required when the decision differs from a usable suggestion and optional when there was none. Every decision adds an internal history entry.
- **Assignment eligibility (C9).** The personnel record, its office, and its account must be active, the record must belong to the selected office, and the account role must be `authorized_personnel` or `assigned_personnel` (`Role::ASSIGNABLE_ROLES`). Personnel linked to an administrator account are not assignable; the Phase 5 routing list therefore shows such a default personnel as not usable.
- **Visibility (D10, C8, C11).** Assigned Personnel see the suggestion read-only, without the provider or the reason it is missing. Nobody receives the confidence or the internal error code. Public tracking shows only the confirmed category and office and neutral history.
- **Live data (D12, C6).** `barangayassist:classify-pending` only lists by default; `--queue` against the live database needs explicit approval. No queue worker was run against `barangayassist_db`.

**Backend**
- `app/Services/Ai/`: `Contracts/ConcernClassifier`, `ClassificationInput`, `ClassificationResult`, `ClassifierResponseValidator`, `DescriptionSanitizer`, `UnconfiguredClassifier`, `FakeClassifier`, `TransientClassifierException`. The binding is in `AppServiceProvider`.
- `Services/Concerns/ConcernClassificationService` (analysis, destination lookup, storage, status change), `ConcernReviewService` (transaction, row lock, stale-suggestion check, comparison, assignment, history), `PublicHistoryWording`.
- `Jobs/ClassifyConcern`, `Console/Commands/ClassifyPendingConcerns`.
- `RoutingConfigurationService`: `isUsableDestination()`, `assignablePersonnel()`, `assignmentProblem()`; `usableDefaultPersonnel()` now applies the full eligibility check. It remains the only source of routing rules.
- `ConcernPolicy::review` / `requestAnalysis`; `ReviewConcernRequest`; `ConcernReviewController` (`routing-options`, `review`, `ai-analysis`, the last limited to 10 per minute per user).
- `AiRecommendationResource`; additions to `StaffConcernDetailResource`, `StaffConcernListResource`, the `awaiting_review` filter, and `ai_service_configured` in the overview.
- `AiClassification::ERROR_GROUPS` maps internal codes to the general reasons shown to reviewers.

**Frontend**
- `components/concerns/AiRecommendationPanel` ("AI suggestion — Advisory only", uncertainty warning, plain unavailable messages, "Run analysis again" when allowed).
- `components/concerns/ReviewDecisionForm` (category, optional initial assignment limited to configured destinations and assignable personnel, "Use AI suggestion", remarks required when the decision differs, confirmation dialog, 409 "Reload concern", the D6 notice with a Routing destinations link for administrators).
- Concern detail: the AI suggestion and the final decision as separate sections, the assignment, and the match/change badge. Concern list: "AI suggestion" and "Confirmed" columns and an "awaiting review" filter. Dashboard: an awaiting-review link and the AI service line for administrators.

**Queue worker: live development vs isolated testing**
- **Live development** (`barangayassist_db`, `QUEUE_CONNECTION=database`): each new public submission adds one row to `jobs`. Nothing processes it until a worker runs (`php artisan queue:work`). With no provider configured, the worker records `failed` / `not_configured` and moves the concern to For Review. Concerns submitted before Phase 6 have no job; list them with `php artisan barangayassist:classify-pending`.
- **Automated tests** use `QUEUE_CONNECTION=database` on in-memory SQLite and run the worker inside the test (`queue:work --stop-when-empty`). `TestCase` calls `Http::preventStrayRequests()`.
- **Isolated HTTP script** `tests/Http/isolated-ai-review-flow.sh` uses scratch SQLite, `APP_ENV=testing`, `AI_PROVIDER=fake`, and a worker started only after artisan is confirmed to be connected to the scratch SQLite file.
- **Deployment** needs a supervised `php artisan queue:work` process. Manual review keeps working without it.

**Verification**
- `php artisan test`: 239 tests, 2,043 assertions, all pass (73 new for Phase 6). Pint passes.
- TypeScript, oxlint, and the production build pass. The main bundle is 587.80 kB (183.14 kB gzipped).
- Isolated HTTP scripts: Phase 6 57/57, Phase 4 26/26, Phase 5 47/47. The Phase 4 and 5 scripts needed no change.
- Isolated browser check (Vite and Laravel on scratch SQLite with the fake classifier): 21/21, including no horizontal scroll at 390 px.
- `barangayassist_db` (`CHECKSUM TABLE` and row counts for every table) and `backend/storage` (file hashes) were identical before and after.

## Phase 5 — administrative configuration (2026-11-04)

**Scope** (research FR "manage barangay records, offices, users, concern categories, and routing destinations", Figure 3.11, methodology step 6): offices, staff accounts, personnel, routing destinations, concern categories, and barangays. **No schema change**: the existing `offices`, `personnel`, `routing_destinations`, `users`, `concern_categories`, and `barangays` tables cover the scope.

**Project-owner decisions**
1. **No departments table.** The research document never mentions departments. Municipal offices and operational groups are `offices` with no barangay; barangay offices have one. A department tier is added only if the LGU confirms it.
2. All six configuration areas are included.
3. Optional migrations were deferred: a configuration audit log, a forced password change, and database-level uniqueness for every-barangay routing rules. Duplicates are prevented by application validation and tests instead.
4. **Administrator accounts are command-line only** (`create-admin`). The web interface creates and edits only Authorized Personnel and Assigned Personnel. Administrator and resident accounts are read-only on the web, which also makes self-lockout impossible.

**Backend**
- All configuration routes are under `/api/admin/*` with `auth:sanctum`, `active`, and `role:administrator`. Each model also has an administrator-only policy (`AdministratorOnly` trait; `UserPolicy` adds the managed-role rule). For accounts, the policy check runs in the form request's `authorize()`, before validation, so a non-editable account is always a 403.
- There are **no delete routes**: records are deactivated, which keeps history and foreign keys intact.
- Business rules enforced in form requests:
  - **Offices:** name unique within its barangay or among municipal offices (case-insensitive, covering the NULL gap in MySQL's unique index); only active barangays for new links; an office with personnel or routing rules cannot move to another barangay.
  - **Personnel:** the account must have a staff role and be active, and the office must be active; one link per account and office; account and office are fixed after creation (assignment history will refer to these records); reactivation requires an active account and office.
  - **Routing destinations:**
    - active category, office, and barangay for new or changed links
    - a barangay office only receives its own barangay's concerns
    - default personnel must be active, have an active account, and belong to the rule's office
    - one rule per category, office, and barangay scope, including the every-barangay (NULL) case
  - **Categories and barangays:** case-insensitive unique names. An inactive barangay disappears from the public forms.
- `RoutingConfigurationService` lists the usable destinations for a concern: active rules with an active category and office, barangay-specific rules first. It also calculates coverage per category. Phase 6 will reuse it to limit AI suggestions and reviewer choices. The read-only `/coverage` and `/preview` endpoints expose this to administrators.
- Shared role constants: `Role::STAFF_ROLES` and `Role::MANAGED_STAFF_ROLES`, now also used by `AuthService` and `create-staff`.

**Frontend**
- An administrator-only "Configuration" menu group with six pages under `/staff/admin/*`, each also wrapped in `ProtectedRoute roles={['administrator']}`. The server enforces the same rules.
- Each page uses the existing design: page header, filter bar, `DataTable`, add/edit in a modal (React Hook Form with Zod, server field errors shown on the field), and a confirmation dialog explaining what deactivation does.
- The routing page adds a coverage table and a read-only "Check routing" preview. The dashboard's configuration-readiness rows link to the pages.
- **Shared pieces:** `adminService`, `apiPatch`, `StatusBadge`, `FormModal`, `Pagination`, `useConfigList`, and `applyServerErrors`.

**Test isolation improvement:** `phpunit.xml` now sets `LOG_CHANNEL=null`. Before this, a test that triggered an error wrote to the real `storage/logs/laravel.log`, as the two `testing.ERROR` lines dated 2026-11-04 20:46:47 show. The existing log was left untouched.

**Stabilization pass after the final review (2026-11-04)**
- **M1 — sessions end on password reset and deactivation.** `SessionTerminationService` deletes the user's rows from the sessions table. It only applies to the `database` session driver, the configured default; with other drivers it does nothing. It runs in the same transaction as the password reset, and when an active account is set to `inactive` or `locked`. Other edits keep sessions.
  - **Behaviour change:** a deactivated user's next request is now `401` (signed out) instead of `403`, and signing in again returns `403` "This account is not active."
- **m1** — the routing preview option now reads "No specific barangay (municipality-wide rules only)". The behaviour is unchanged.
- **m2** — rules scoped to an inactive barangay are excluded from `RoutingConfigurationService::usableRules()`, and therefore from the preview, coverage, and Phase 6 routing. The resource's `usable` flag applies the same rule. Municipality-wide rules are unaffected.
- **m3** — `GET /api/staff/barangays` returns every barangay, including inactive ones, so the staff concern list can filter concerns from a deactivated barangay. The public form still uses the active-only list.
- **m6** — status filters are validated per list: `locked` is accepted only for staff accounts.
- **m7** — stale "Phase 5" labels that referred to the AI work now say Phase 6.
- **m8** — row actions on the six configuration pages have record-specific accessible names.
- **m9** — the error alert on each configuration page has a "Try again" button, using the list's existing `reload`.
- **m10** — the access-restricted panel offers "Back to dashboard" to signed-in staff (still "Return to the public site" for anyone else), and no longer forces full screen height. Route protection is unchanged.
- **m11** — the six configuration pages are lazy-loaded (`React.lazy` inside the administrator `ProtectedRoute`, so their code is only requested for administrators). The main bundle went from 619.21 kB (186.05 kB gzipped) to 573.65 kB (179.59 kB gzipped). It is still above Vite's 500 kB advisory, because the rest is shared libraries.

**Phase 6 preparation — required checks for assignment (m5).** Deactivation does not cascade: deactivating an office or an account leaves its personnel records `active`. Before a concern is assigned to a personnel record, Phase 6 must check **all three**:
1. the personnel record is active
2. its office is active
3. its user account is active

Relying on the personnel status alone is not enough. `RoutingConfigurationService::usableDefaultPersonnel()` already checks the record and account, and only offers rules whose office is active.

**Verification**
- `php artisan test`: 166 tests, 1,513 assertions, all pass. Of these, 51 are configuration tests, 13 were added in the stabilization pass, and the route-discovery test automatically covers the 22 new admin routes for the JSON 401.
- `bash backend/tests/Http/isolated-admin-config-flow.sh`: 47 real HTTP checks pass, including a password reset and a deactivation signing out a real session, Authorized and Assigned Personnel refused, CSRF 419, no web-created administrators, deactivation taking effect on the next request, no deletion, and "real backend/storage unchanged".
- Browser check on an isolated stack (scratch SQLite, Vite on its own port), driven over the DevTools protocol: 12 checks pass. They include adding an office through the form, the duplicate error shown on the field, the routing preview, 390px with no horizontal scroll, and the Configuration menu hidden from and refused to Authorized Personnel.
- The live `barangayassist_db` checksums are unchanged. No offices, personnel, or routing rules were created in it.

## Phase 4 — citizen concern submission and tracking (2026-11-03)

**No schema change was needed.** The work reuses `concerns`, `attachments`, and `concern_status_history`. `reference_sequences` stays unused, because reference numbers are random.

**Decisions approved by the project owner**
1. Residents do not choose a category. The category comes from AI-assisted review plus human confirmation in Phase 6, as the research document describes.
2. Reference numbers are random: `BA-C-YYYY-XXXXXXXX`, with 8 characters from a 32-symbol alphabet (about 40 bits). The UNIQUE index enforces uniqueness and a new number is drawn on a collision.
3. Tracking requires the reference number plus the mobile number used at submission, both normalized. Mismatches return an identical 404.
4. Name and Philippine mobile number are required; email is optional.

**Backend**
- `StoreConcernRequest`: validation, control-character stripping, an active-barangay check, and a photo rule set using `bail`.
- `ConcernSubmissionService`: one transaction creates the concern, the first public history entry, and the attachment. It retries on a reference collision and deletes the stored file if the transaction fails.
- `AttachmentStorageService`:
  - re-encodes images with GD, which removes EXIF/GPS and rejects disguised files
  - applies JPEG orientation first
  - stores files as `concerns/{id}/{uuid}.{ext}` on the dedicated private `uploads` disk (`storage/app/private/uploads`, which `UPLOADS_ROOT` can override)
- `ConcernTrackingService`: the 404 that does not reveal which part failed, `hash_equals`, and a failure limit per reference number. The `concern-track` route limiter adds a limit per IP.
- `ConcernPolicy` and the `Concern::visibleTo()` scope:
  - administrators and authorized personnel see every concern
  - assigned personnel see only their current assignments
  - every other role sees nothing
- Staff endpoints: list (filters, pagination), detail (contact details, history), and photo download (scoped bindings and safe headers).
- `config/barangayassist.php`: upload and rate-limit settings, also listed in `.env.example`.
- `config/filesystems.php`:
  - a new private `uploads` disk for resident attachments, with `throw => true` so storage failures surface instead of silently losing a photo
  - `'serve' => false` on the `local` disk, which removes Laravel's signed `GET`/`PUT /storage/{path}` routes
- **Error format fix.** An intentional 404 message (the tracking "no match") is kept. Unknown routes and missing models still get generic messages that do not leak paths or class names.

**Frontend**
- **Public pages**
  - `/concerns/submit`: three sections, Zod validation that mirrors the server, a photo picker with preview, an emergency notice, a privacy note, and a confirmation screen with a copyable reference.
  - `/concerns/track`: pre-filled from `?ref=`, a five-stage progress strip (Fig. 3.7), the public detail list, and the timeline.
- **Staff pages**
  - `/staff/concerns`: filters in the URL, a paged table.
  - `/staff/concerns/:id`: contact details, the protected photo, a "not yet classified" notice, and history with visibility labels.
  - The staff menu has a "Citizen Concerns" entry, and the dashboard links to the list when concerns exist.
- **Shared pieces:** `FileInput`, `ConcernProgress`/`StatusTimeline`, `concernService`, the phone normalizer, and Manila-time date formatting.
- **Config:** `vite.config.ts` accepts an optional `VITE_API_TARGET`; the default is unchanged.

**Verification**
- `php artisan test`: 74 tests, all pass. New tests: 18 for submission, 10 for tracking, 12 for staff access, and 2 isolation guards.
- `bash backend/tests/Http/isolated-concern-flow.sh`: 26 real HTTP checks pass, including "real backend/storage unchanged". The live database checksums were unchanged.

**Test isolation (added during the Phase 4 review)**
- **`tests/TestCase.php` applies to every test:**
  - It aborts unless the connection is in-memory SQLite, so the suite cannot run against `barangayassist_db` even if the environment is misconfigured.
  - It replaces the `uploads` and `local` disks with a fresh directory under the system temp folder and deletes it after each test. `Storage::fake()` is no longer used, because it writes inside `backend/storage/framework/testing`; that is how one stray test photo ended up there.
- **`tests/Feature/TestIsolationTest.php`** asserts both guarantees.
- **`tests/Http/isolated-concern-flow.sh`** is the repeatable real HTTP check:
  - It starts PHP's built-in server directly (not `artisan serve`), so all environment variables reach the app.
  - Database, uploads (`UPLOADS_ROOT`), cache, sessions, and compiled views go into a temp directory; logs go to stderr.
  - It snapshots `backend/storage` before and after and fails on any change, and deletes the temp directory on exit.
- Isolated real HTTP and browser run: a temporary Laravel instance on a scratch SQLite database and a second Vite server, never `barangayassist_db`.
  - Checked: CSRF 419, submission 201, validation 422, a disguised file rejected, case- and format-insensitive tracking, identical 404s, staff 401 → sign-in → list → detail.
  - The photo is served with `nosniff`, CSP, and `no-store`, and the downloaded file contains no EXIF or GPS marker. The download returns 401 after logout.
- Headless Edge driven over the DevTools protocol filled and submitted the forms, signed in, and passed 8 UI checks. Screenshots were reviewed at 1440px and 390px.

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
6. **Authorization is enforced on the server.** The `role:<keys>` middleware (`EnsureUserHasRole`) restricts routes by role, and `active` (`EnsureAccountIsActive`) rejects deactivated or locked accounts. Policies add record-level checks (from Phase 4: `ConcernPolicy`; Phase 5: the configuration policies; Phase 7: `EventRequestPolicy`).
7. **Idempotent seeders.** Roles use `updateOrCreate`, because the roles are defined by the system. Barangays and categories use `firstOrCreate` keyed on the name, so re-seeding adds missing rows but never overwrites changes an administrator has made, such as status or description.
8. **AI suggestion and human decision are stored separately.** `ai_classifications` stores the original AI output and is never overwritten. `concerns.category_id` and `concerns.office_id` hold the final human-confirmed values, together with `classified_by` and `classified_at`. A failed AI call is stored with `result_status = 'failed'`.
9. **Routing destinations are a supporting table** mapping category to office and optionally default personnel, per barangay or municipality-wide (Figure 3.11). The AI may only recommend active rows from this table.
10. **Assignment history.** Re-assigning a concern adds a new `assignments` row and clears `is_current` on the old one.
11. **Reference numbers are random, not sequential** (corrected in Phase 7, decision E15). The format is `BA-C-YYYY-XXXXXXXX` for concerns and `BA-E-YYYY-XXXXXXXX` for event requests: 8 characters from a 32-symbol alphabet without look-alikes (no 0, 1, I, O), about 40 bits, so references cannot be guessed by counting (`ReferenceNumberService`). Uniqueness is enforced by the `UNIQUE` index on `reference_no`, and a new number is drawn on a collision. The original Phase 1 design used sequential `BA-C-YYYY-NNNNN` numbers from `reference_sequences`; it was replaced in Phase 4, and that table is unused and empty.
12. **No seeded accounts.** Administrators are created with `php artisan barangayassist:create-admin`. The test `UserFactory` gives every user a random password.
13. **Guest submission by default.** Residents submit and track with a reference number and verification information. The `resident` role is reserved for optional accounts.

## Database modifications relative to the documented ERD

| Change | Reason |
|---|---|
| Added `routing_destinations` | Required for the routing destinations admin function (Figure 3.11) |
| Added `event_request_attachments` | "Supporting documents when required" for event requests |
| Added `login_attempts` | Login attempt protection |
| Added `reference_sequences` | Created in Phase 1 for sequential reference numbers. **Unused since Phase 4:** reference numbers are random and kept unique by the `UNIQUE` index on `reference_no`. The table is kept, empty. |
| `concerns`: added `office_id`, `classified_by`, `classified_at`, `classification_remarks`, `submitter_name`, `contact_number`, `contact_email` | Records the final human routing decision and the reviewer's identity, and splits contact information |
| `ai_classifications`: added `result_status`, `provider`, `model`, `suggested_office_id`, `suggested_personnel_id`, `error_message`, `review_outcome`, `created_at` | Validated foreign keys for suggestions, an honest failure record, and the audit trail |
| `assignments`: added `remarks`, `is_current` | Preserves assignment history |
| `concern_status_history`: added `is_resolution`, `is_public` | Marks resolution notes and controls what residents see |
| `event_requests`: `event_date` split into `proposed_date`, `proposed_start_time`, `proposed_end_time`; `venue` renamed `proposed_venue` | Matches the "proposed date and time / venue" wording in Chapter 3 |
| `event_request_history`: added `previous_status`, `new_status` | Full status history alongside the decision |
| `event_request_history`: added `is_public` and the `internal_note` decision value (Phase 7 migration `2026_11_05_100001`, the only change after the baseline) | Staff-only internal notes that are never shown to the requester (E1) |
| `roles.role_key` | Stable identifier for permission checks |
| Laravel framework tables (`migrations`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `personal_access_tokens`) | Required by Laravel and Sanctum |

## Items requiring LGU confirmation (kept configurable)

- The official barangay list. The 36 seeded names must be verified against the PSA/LGU list.
- The participating offices, personnel, and routing rules. None are seeded.
- The concern categories. The seed uses the five from Figure 3.11.
- **Event requests (Phase 7, all interim):**
  - the event types (six generic types plus "Other", E3);
  - the minimum lead time (3 days), the furthest date allowed (365 days), and the attendee limit (100,000) (E5);
  - the required fields, and which supporting documents are mandatory for which events (E4: all documents are optional for now);
  - the approval procedure, and whether reviewers should be limited to their own barangay (E6: municipality-wide for now);
  - the privacy notice on the event request form and the data-retention period (E13, LGU/DPO);
  - whether requesters should be notified by email or SMS (E11: not implemented).
- The tracking verification factor. Implemented for concerns and event requests as the reference number plus the mobile number used at submission; the LGU should confirm it.
- Whether residents may optionally create accounts.
- The AI provider and model selection, and approval of external AI processing by the LGU and its Data Protection Officer (RA 10173), including the privacy notice wording on the public form and the provider's retention and model-training terms.
- The interim public history wording: "Your concern is now under review." and "Your concern has been assigned to the responsible office."
- Whether concerns that cannot be acted on (spam, outside the LGU's jurisdiction) need an end state. The current statuses have no "rejected" or "closed" (a Phase 8 question).
- Public contact details for the barangay halls and the Municipal Hall.

## Known issues / notes

- **Fixed: "Route [login] not defined" on protected routes.** Found during manual security testing by opening `/api/staff/concerns/2/attachments/1` in an Incognito window.
  - **Cause:** for any request that does not ask for JSON (a browser tab, an `<img>` tag, a client without an `Accept` header), Laravel's `Authenticate` middleware works out a redirect with `route('login')`. That route does not exist in this API, so a `RouteNotFoundException` turned every signed-out request on every `auth:sanctum` route into a 500 instead of a 401. Earlier tests used `getJson()` only and missed it.
  - **Fix:** `redirectGuestsTo(fn () => null)` in `bootstrap/app.php` (the API never redirects guests), plus a JSON 401 for every `AuthenticationException`, whatever the path or `Accept` header. No login route was added, and attachment authorization is unchanged.
  - **Tests:** `tests/Feature/ProtectedRouteResponseTest.php` finds every `auth:sanctum` route and checks four `Accept` styles for a JSON 401 with no redirect. `StaffConcernAccessTest` covers browser-style 401, 403, 200, and 404 for photos. Both fail on the old code.

- **Brief exposure during the migration (resolved).** For about 15 minutes after the Laravel project was copied into `backend/`, Laragon's Apache served its files, including `.env`, before `backend/.htaccess` was added. `APP_KEY` was regenerated afterwards. No user data, sessions, or secrets other than the key existed at the time, and the database password is empty locally.
- **Empty leftover folder.** `backend-laravel/` may still exist as an empty folder, because a Windows file handle (likely the editor's indexer) blocked its removal. It contains no files and is git-ignored. Delete it after closing VS Code.
- **Scratch database (resolved).** `barangayassist_db_verify`, created to prove the migrations match, has since been removed by the project owner.
- **Narrow-width screenshots.** Headless Edge enforces a minimum window width of about 500px when run with `--window-size`. Phase 4 screens were therefore checked at a true 390px using DevTools device emulation. Full responsive testing remains part of Phase 9.
- **Fonts.** The Inter font loads from Google Fonts, with a system sans-serif fallback when offline.
- **Placeholder routes (resolved in Phase 7).** `/event-requests/submit` and `/event-requests/track` are now the real pages. `pages/public/ModulePendingPage.tsx` is no longer used by any route; it was left in place.
- **The landing page "Track a submission" panel (resolved).** It shows `BA-C-2026-7K4MQ9XD` as the example for Citizen Concern and, since Phase 7, `BA-E-2026-7K4MQ9XD` for Event Request.
- **Test artifacts in `backend/storage` (resolved).** Earlier test runs left the following in the real storage folder:
  - 1 photo and 10 cache files from the first isolated run (`artisan serve` ignores `LARAVEL_STORAGE_PATH`)
  - 1 photo from `Storage::fake()`
  - 1 file session from the Phase 3 isolated login test

  All were verified as test data and deleted; the database was never affected. The tracked `storage/framework/testing/.gitignore` was restored. The isolation changes above prevent this from recurring.
- **`storage/logs/laravel.log`** has one entry: the deliberate rollback-guard test on the scratch database (2026-11-03 21:59). It was left in place because it is the application log.
- **Concern status after submission (Phase 6).** A concern stays "Submitted" until its queued analysis finishes (a queue worker must run) or a reviewer classifies it, then moves to "For Review".
- **Live queue (Phase 6).** No queue worker has been run against `barangayassist_db`. The two concerns submitted before Phase 6 have no analysis job and remain "Submitted"; they can be classified manually, or queued with `barangayassist:classify-pending --queue` after explicit approval.
- **Unexpected job errors are reported by Laravel** with the exception message. The fake and unconfigured classifiers never put resident text in exceptions; a future provider adapter must not either (only `TransientClassifierException` codes).
- **Bundle size (resolved in Phase 7).** After Phase 6 the main JS bundle was 587.80 kB (183.14 kB gzipped), over Vite's 500 kB advisory. Since Phase 7 the build splits it into a 451.47 kB main bundle (132.45 kB gzipped) and a 164.27 kB shared chunk, and the warning no longer appears.
- **Phase 7 limitations** (see also `docs/SECURITY.md`):
  - **PDF checks are text-based.** Content inside compressed object streams is not inspected, and there is no malware scanner. PDFs are download-only and available to reviewers only.
  - **Tracking and requester updates rely on the reference number plus the mobile number,** with lockouts per reference and limits per IP.
  - **The duplicate lock lasts 10 seconds** and needs a shared cache store (the database store, as configured). A save taking longer than 10 seconds could let an identical request through. With the `array` store, or several servers using the `file` store, the protection would be weaker.
  - **Titles that differ only by inner spacing** are not treated as duplicates.
  - **The interim limits are repeated in the frontend** (`eventRequestRules.ts`) for its own checks. The server stays the authority, but both must change together if the LGU changes them.
  - **Final decisions cannot be reversed** (E7), and staff cannot edit the requester's details.
  - **The same-date panel** lists requests in every status and is for information only (E14).
  - **Row locking is tested on MySQL by the manual scripts only.** The automated suite runs on SQLite, which does not exercise row locks.
- **Live development servers.** The computer restarted on 2026-11-05 at 22:38, which stopped `php artisan serve` and `npm run dev`. They do not restart by themselves; see "Start the servers" in `README.md`.

## API changes

The paths below are recorded as they were introduced. Since CP-03 every endpoint is served under `/api/v1` (for example `GET /api/v1/health`), and the unversioned paths still work as a deprecated alias.

- Phase 1: `GET /api/health`, `GET /api/public/barangays`, `GET /api/public/categories`.
- Laravel migration: the same three endpoints with the same envelope, plus `GET /api/auth/me` (Sanctum) and `GET /sanctum/csrf-cookie`. See `docs/API_DOCUMENTATION.md`.
- Phase 3: `POST /api/auth/login`, `POST /api/auth/logout`, `GET /api/staff/overview`.
- Phase 4: `POST /api/public/concerns`, `POST /api/public/concerns/track`, `GET /api/staff/concerns`, `GET /api/staff/concerns/{concern}`, `GET /api/staff/concerns/{concern}/attachments/{attachment}`.
- Phase 5: 22 administrator routes under `/api/admin/*` (lookups, offices, users and password reset, personnel, routing destinations with coverage and preview, categories, barangays; no delete routes), plus `GET /api/staff/barangays`.
- Phase 6: `GET /api/staff/concerns/{concern}/routing-options`, `POST /api/staff/concerns/{concern}/review`, `POST /api/staff/concerns/{concern}/ai-analysis`; new fields on the staff concern list and detail; `awaiting_review` list filter; `ai_service_configured` in the overview.
- Phase 7 (9 endpoints):
  - public: `GET /api/public/event-types`, `POST /api/public/event-requests`, `POST /api/public/event-requests/track`, `POST /api/public/event-requests/resubmit`;
  - staff, administrators and authorized personnel only: `GET /api/staff/event-requests`, `GET /api/staff/event-requests/{eventRequest}`, `POST /api/staff/event-requests/{eventRequest}/decision`, `POST /api/staff/event-requests/{eventRequest}/notes`, `GET /api/staff/event-requests/{eventRequest}/attachments/{attachment}`;
  - new `409` responses: a decision based on an outdated view, a disallowed status transition, an update outside For Revision, and a busy duplicate lock.
- Phase 8: `POST /api/staff/concerns/{concern}/status` (current assignee only); `permissions.can_start_work` and `permissions.can_resolve` in the staff concern detail.
- Phase 8, automatic routing: no new endpoints. New `routing` blocks in the staff concern detail and in `routing-options`; coverage adds `routing_status`, `offices`, `assignable_personnel`, and `legacy_barangay_rules` (replacing `barangay_specific_rules`); rules add `legacy`; the rule list accepts `barangay=legacy`; the preview ignores `barangay_id`; public tracking hides `assigned_office` until assignment; the review refuses another office (`422`) and a changed routing rule (`409`).
- Phase 8, assignment integrity: no new endpoints. `POST /api/v1/staff/concerns/{concern}/review` can now answer `403` "Your account can no longer assign concerns." when the reviewer is deactivated or changes role during the request; a database-refused duplicate is answered with the existing `409`.
- In total, `routes/api.php` defines 48 endpoints, plus Sanctum's `GET /sanctum/csrf-cookie`. See `docs/API_DOCUMENTATION.md`.
- CP-07: sign-in answers `429` after 10 failed attempts for one account from any IP within 15 minutes.
- CP-06: `sort` on the concern, event request, office, user, personnel, and routing destination lists; stable primary-key tie-breakers on every paginated list.
- CP-05: `GET /api/v1/staff/concerns` accepts `date_from` / `date_to` (the older `from` / `to` remain); `GET /api/v1/admin/routing-destinations` applies `search`; the awaiting flags accept `true` / `false`.
- CP-03: the same 47 endpoints under `/api/v1`, and under the deprecated `/api` alias with `Deprecation` and `Link` headers. CP-01: `GET /api/v1/health` answers `503` with the standard failure envelope when the database is unreachable.
