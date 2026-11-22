# Database Documentation

- **Database:** `barangayassist_db`
- **Engine:** MySQL 8, InnoDB, `utf8mb4_unicode_ci`
- **Schema source of truth:** the Laravel migrations in `backend/database/migrations/` (23 in total). The 17 application tables are defined in the baseline migrations `2026_11_03_100001` to `100017`. Two ordinary migrations change them afterwards:
  - `2026_11_05_100001_add_visibility_to_event_request_history` (Phase 7, see table 13), applied to `barangayassist_db`;
  - `2026_11_21_100001_add_current_assignment_guard_to_assignments` (Phase 8, migration M2, see table 10), **not applied** to `barangayassist_db`.
- **Size:** 25 tables (17 application tables plus 8 framework tables) and 29 foreign keys.
- **Initial data:** the idempotent seeders in `backend/database/seeders/` (`RoleSeeder`, `BarangaySeeder`, `ConcernCategorySeeder`).
- **Models:** `backend/app/Models/`. There is one Eloquent model per application table, with the relationships described below.

The first 13 tables follow the documented ERD (Figure 3.1). Tables marked *supporting* were added for configuration, security, or integrity; DEVELOPMENT_NOTES.md explains why each was added. Laravel's framework tables are listed at the end.

## Tables

### 1. `roles`
Account roles used for permission checks.
- **PK:** `role_id`
- **Unique:** `role_key`
- **Columns:** `role_key`, `role_name`, `description`
- **Seeded values:** `administrator`, `authorized_personnel`, `assigned_personnel`, `resident`

### 2. `users`
Authenticated accounts.
- **PK:** `user_id`
- **FK:** `role_id` → `roles.role_id`
- **Unique:** `email`
- **Columns:** `full_name`, `email`, `password_hash` (PHP `password_hash()`), `account_status` (`active` / `inactive` / `locked`), `last_login_at`, `created_at`, `updated_at`

### 3. `barangays`
Municipality-wide barangay records.
- **PK:** `barangay_id`
- **Unique:** `barangay_name`
- **Columns:** `status` (`active` / `inactive`), timestamps

### 4. `offices`
Barangay offices or operational groups. `barangay_id` is NULL for municipal-level offices.
- **PK:** `office_id`
- **FK:** `barangay_id` → `barangays.barangay_id` (nullable)
- **Unique:** (`barangay_id`, `office_name`)
- **Columns:** `office_name`, `description`, `status`

### 5. `personnel`
Links a user account to an office.
- **PK:** `personnel_id`
- **FK:** `user_id` → `users.user_id`, `office_id` → `offices.office_id`
- **Unique:** (`user_id`, `office_id`)
- **Columns:** `position`, `status`

### 6. `concern_categories`
Configurable concern categories.
- **PK:** `category_id`
- **Unique:** `category_name`
- **Columns:** `description`, `status`

### 7. `concerns`
Citizen concern submissions. `category_id` holds the **final human-confirmed** category. Since automatic routing, `office_id` is the **routed municipal office**: set when a reviewer confirms the category, cleared when the confirmed category has no single route, and kept once the concern is assigned. Both are NULL until a reviewer confirms the category. Residents see the office only from Assigned onwards.
- **PK:** `concern_id`
- **Unique:** `reference_no`
- **FK:**
  - `user_id` → `users` (nullable; NULL for guest submissions)
  - `barangay_id` → `barangays`
  - `category_id` → `concern_categories`
  - `office_id` → `offices`
  - `classified_by` → `users`
- **Columns:** `submitter_name`, `contact_number`, `contact_email`, `location`, `description`, `status` (`submitted` / `for_review` / `assigned` / `in_progress` / `resolved`), `classified_at`, `classification_remarks`, `submitted_at`, `updated_at`
- **Indexes:** `status`, `barangay_id`, `category_id`, `office_id`, `submitted_at`

### 8. `attachments`
Supporting images for concerns. Files are stored in `backend/storage/uploads`, which is not web-accessible.
- **PK:** `attachment_id`
- **FK:** `concern_id` → `concerns` (cascade on delete)
- **Columns:** `file_path`, `original_name`, `mime_type`, `file_size`, `uploaded_at`

### 9. `ai_classifications`
The original, advisory AI output. Human review never overwrites it.
- **PK:** `ai_id`
- **FK:**
  - `concern_id` → `concerns`
  - `suggested_category_id` → `concern_categories`
  - `suggested_office_id` → `offices`
  - `suggested_personnel_id` → `personnel`
  - `reviewed_by` → `users`
- **Columns:** `result_status` (`completed` / `failed` / `invalid`), `provider`, `model`, `suggested_route`, `confidence` (0–1), `explanation`, `error_message`, `reviewed_at`, `review_outcome` (`confirmed` / `modified`), `created_at`
- **Use (Phase 6, no schema change):**
  - One row per final analysis outcome; a concern may have up to 3 (re-analysis). The latest row is the current suggestion.
  - The AI fills only `suggested_category_id`. `suggested_office_id`, `suggested_personnel_id`, and `suggested_route` (a readable copy of the destination at analysis time) come from the configured routing rules.
  - `confidence` is kept for Phase 9 evaluation and is never sent to the browser. `explanation` holds the provider's short reason (at most 300 characters).
  - `error_message` holds a short internal code only (for example `not_configured`, `timeout`, `category_not_allowed`), never provider output.
  - Review sets only `reviewed_by`, `reviewed_at`, and `review_outcome`; `review_outcome` stays NULL when there was no usable suggestion.

### 10. `assignments`
Human-confirmed assignments. A re-assignment adds a new row and sets `is_current = 0` on the previous one.
- **PK:** `assignment_id`
- **FK:** `concern_id` → `concerns`, `assigned_personnel_id` → `personnel`, `confirmed_by` → `users`
- **Columns:** `remarks`, `is_current`, `assigned_at`
- **Use (Phase 6):** the initial assignment is created only by a reviewer's confirmation, with `confirmed_by` set to that reviewer and the reviewer's remarks in `remarks`. Reassignment is out of scope for this release (decision D12).
- **One current assignment per concern (Phase 8, D9):**
  - **In code:** the review locks the concern row and refuses a concern that already has a current assignment. It then locks the office, personnel, and account rows and checks them again.
  - **In the database (migration M2, `2026_11_21_100001_add_current_assignment_guard_to_assignments`):**
    - **MySQL:** a **virtual** generated column `current_concern_id` = `IF(is_current = 1, concern_id, NULL)` with the unique index `uq_assignments_current_concern`. Historical rows have NULL there, so they are unlimited. The column must be virtual: MySQL refuses a stored generated column on `concern_id` because `fk_assignments_concern` cascades (error 1215).
    - **SQLite (tests):** the partial unique index `uq_assignments_current_concern` on `concern_id` `WHERE is_current = 1`.
  - **Migration safety:** the migration refuses, changing nothing, when duplicates exist, and lists the concern IDs. Running it again is harmless. Its rollback removes only the index and column; rows are never changed. Verified on a temporary MySQL 8.4.3 database (`backend/tests/Manual/mysql/run-assignment-integrity.sh`).
  - **Before applying it to `barangayassist_db`** (separate approval needed), run this read-only check; it must return no rows:

    ```sql
    -- Read only. Lists every concern with more than one current assignment.
    -- An empty result means migration M2 can be applied.
    SELECT concern_id,
           COUNT(*) AS current_assignments,
           GROUP_CONCAT(assignment_id ORDER BY assignment_id) AS assignment_ids
    FROM assignments
    WHERE is_current = 1
    GROUP BY concern_id
    HAVING COUNT(*) > 1
    ORDER BY concern_id;
    ```
- **History:** through the `Assignment` model, a saved assignment can only be ended (`is_current` from 1 to 0). Changing its concern, personnel, reviewer, remarks, or time, making it current again, or deleting it is refused. The cascading delete from `concerns` still applies at the database level, but no endpoint deletes concerns.

### 11. `concern_status_history`
Every concern status change, progress note, and resolution note.
- **PK:** `history_id`
- **FK:** `concern_id` → `concerns`, `updated_by` → `users` (NULL for system entries)
- **Columns:** `previous_status`, `new_status`, `remarks`, `is_resolution`, `is_public`, `updated_at`
- **Routing problems (Phase 8):** an internal entry (`is_public = 0`, `for_review → for_review`) whose remarks begin with `ROUTING_MISSING: ` or `ROUTING_AMBIGUOUS: `, followed by a staff explanation with category and office names only. Not repeated while the concern stays unrouted with the same problem. No new column.
- **Use (Phase 6):** the system adds a public `submitted → for_review` entry after the first analysis outcome (or a reviewer does, when classifying first). Each review decision adds an internal entry (`is_public = 0`, `for_review → for_review`) that records the decision, whether it matched the AI suggestion, and the remarks. The initial assignment adds a public `for_review → assigned` entry. Public remarks use neutral interim wording.
- **Use (Phase 8):** the current assignee adds a public `assigned → in_progress` entry (interim wording) and a public `in_progress → resolved` entry carrying the resolution remark, with `is_resolution = 1`. An optional internal note is a separate entry with `is_public = 0` and the same `previous_status` and `new_status` (no status change). No schema change was needed.

### 12. `event_requests`
Barangay event and activity requests. This table is independent of concerns and is never processed by AI.
- **PK:** `event_request_id`
- **Unique:** `reference_no`
- **FK:** `user_id` → `users` (nullable), `barangay_id` → `barangays`
- **Columns:** `organizer_name`, `contact_number`, `contact_email`, `event_title`, `event_type`, `purpose`, `proposed_date`, `proposed_start_time`, `proposed_end_time`, `proposed_venue`, `expected_attendees`, `status` (`submitted` / `for_review` / `for_revision` / `approved` / `rejected`), `submitted_at`, `updated_at`
- **Indexes:** `status`, `barangay_id`, `proposed_date`
- **Use (Phase 7):**
  - `reference_no` is `BA-E-YYYY-XXXXXXXX` (8 random characters).
  - `contact_number` is stored normalized (`09XXXXXXXXX`).
  - `event_type` is one of the interim configured types, or `Other: <description>`.
  - Times are stored as `HH:MM:00`.
  - `user_id` stays NULL, because submissions are guest-only.
  - `approved` and `rejected` are final.
  - **Duplicate rule:** an open request with the same `contact_number`, `proposed_date`, and title (ignoring case and surrounding spaces) blocks a new one. This is enforced by the application, with a `cache_locks` lock for simultaneous submissions, **not** by a database constraint.

### 13. `event_request_history`
Review decisions, status changes, requester updates, and internal notes for event requests.
- **PK:** `history_id`
- **FK:** `event_request_id` → `event_requests` (cascade), `reviewed_by` → `users` (NULL for requester entries)
- **Columns:** `decision` (`submitted` / `under_review` / `approved` / `rejected` / `request_information` / `request_revision` / `resubmitted` / `internal_note`), `previous_status`, `new_status`, `remarks`, `is_public` (boolean, default 1), `updated_at`
- **Index:** (`event_request_id`, `updated_at`)
- **Phase 7 migration** (`2026_11_05_100001_add_visibility_to_event_request_history`):
  - added `is_public` (NOT NULL, default 1, so existing rows stayed public) and the `internal_note` decision value;
  - applied to `barangayassist_db` on 2026-11-05 (batch 2) after verification on SQLite and on a temporary MySQL database;
  - its rollback refuses to run while internal notes exist, and never deletes rows.
- **Use:**
  - `submitted` and `resubmitted` entries are written by the requester (`reviewed_by` NULL).
  - Decisions record the reviewer.
  - `internal_note` entries have `is_public = 0` and an unchanged status; they are never shown to requesters.
  - Public tracking shows only `is_public = 1` entries, without the reviewer.

### Supporting: `routing_destinations`
Maps a category to the office, and optionally the default personnel, that should receive it. A NULL `barangay_id` means the rule applies to every barangay.
- **Automatic routing (Phase 8):** only active rules with a NULL `barangay_id`, an active category, and an active **municipal** office (`offices.barangay_id` NULL) are used, and only when exactly one such rule exists for the category. At most one active municipality-wide rule per category is enforced by the application (under a lock on the category row); there is **no new database constraint and no migration**.
- **Legacy rules:** rows with a `barangay_id` are kept but never used; they can only be deactivated or have their notes changed.
- **Default personnel** (`personnel_id`) is only a suggestion for the reviewer.
- **PK:** `routing_id`
- **FK:**
  - `category_id` → `concern_categories`
  - `office_id` → `offices`
  - `barangay_id` → `barangays` (nullable)
  - `personnel_id` → `personnel` (nullable)
- **Unique:** (`category_id`, `office_id`, `barangay_id`)

### Supporting: `event_request_attachments`
Supporting documents for event requests.
- **PK:** `attachment_id`
- **FK:** `event_request_id` → `event_requests` (cascade)
- **Columns:** `file_path`, `original_name`, `mime_type`, `file_size`, `uploaded_at`
- **Use (Phase 7):**
  - At most 3 per request: JPG, PNG, WebP (re-encoded) or PDF (checked, stored as uploaded), 5 MB each.
  - `file_path` is `event-requests/<id>/<uuid>.<ext>` on the private `uploads` disk. It is hidden from every API response.
  - `original_name` is cleaned and used only for display.

### Supporting: `login_attempts`
Staff login attempts, used for rate limiting.
- **PK:** `attempt_id`
- **Indexes:** (`email`, `attempted_at`), (`ip_address`, `attempted_at`)

### Supporting: `reference_sequences`
Created in Phase 1 for sequential reference numbers.
- **PK:** `sequence_key` (for example `C-2026`)
- **Columns:** `current_value`
- **Currently unused.** Since Phase 4, reference numbers are random 8-character codes (`BA-C-…` and `BA-E-…`), made unique by the `UNIQUE` index on `reference_no`. The table is kept empty.

## Foreign key summary (29)

| Table | Column | References |
|---|---|---|
| users | role_id | roles.role_id |
| offices | barangay_id | barangays.barangay_id |
| personnel | user_id | users.user_id |
| personnel | office_id | offices.office_id |
| routing_destinations | category_id | concern_categories.category_id |
| routing_destinations | office_id | offices.office_id |
| routing_destinations | barangay_id | barangays.barangay_id |
| routing_destinations | personnel_id | personnel.personnel_id |
| concerns | user_id | users.user_id |
| concerns | barangay_id | barangays.barangay_id |
| concerns | category_id | concern_categories.category_id |
| concerns | office_id | offices.office_id |
| concerns | classified_by | users.user_id |
| attachments | concern_id | concerns.concern_id |
| ai_classifications | concern_id | concerns.concern_id |
| ai_classifications | suggested_category_id | concern_categories.category_id |
| ai_classifications | suggested_office_id | offices.office_id |
| ai_classifications | suggested_personnel_id | personnel.personnel_id |
| ai_classifications | reviewed_by | users.user_id |
| assignments | concern_id | concerns.concern_id |
| assignments | assigned_personnel_id | personnel.personnel_id |
| assignments | confirmed_by | users.user_id |
| concern_status_history | concern_id | concerns.concern_id |
| concern_status_history | updated_by | users.user_id |
| event_requests | user_id | users.user_id |
| event_requests | barangay_id | barangays.barangay_id |
| event_request_attachments | event_request_id | event_requests.event_request_id |
| event_request_history | event_request_id | event_requests.event_request_id |
| event_request_history | reviewed_by | users.user_id |

## Integrity rules

- Configuration records (barangays, offices, categories, personnel) use `ON DELETE RESTRICT` and are deactivated through `status` rather than deleted, so historical submissions stay valid.
- Child records of a concern or event request (attachments, AI results, assignments, history) cascade on delete. The application does not expose deletion of submissions.
- Users referenced as reviewers or confirmers cannot be deleted (`RESTRICT`); accounts are deactivated instead.

### Routing configuration audit (read only)
Before deploying automatic routing, the project owner runs `backend/tests/Manual/mysql/routing-audit.sql` by hand in phpMyAdmin against `barangayassist_db`. It is `SELECT`-only inside `START TRANSACTION READ ONLY` and returns configuration names and counts, never resident details. It lists:
1. legacy barangay-specific rules;
2. barangay offices used by rules;
3. active categories with no route;
4. categories with more than one active municipality-wide rule;
5. municipality-wide rules that are not usable, and why;
6. confirmed but unassigned concerns per category;
7. assigned concerns whose office is no longer the route.

**If query 3 or 4 returns rows, a configuration decision is needed before deployment;** nothing is changed automatically.

## Laravel framework tables

These tables are created by Laravel and Sanctum migrations. They hold no application records.

| Table | Purpose |
|---|---|
| `migrations` | Records which migrations have run (`php artisan migrate:status`) |
| `sessions` | Sanctum SPA session storage (`SESSION_DRIVER=database`). `user_id` refers to `users.user_id`, with no foreign key constraint (Laravel default). |
| `cache`, `cache_locks` | Cache store (`CACHE_STORE=database`). Used by the rate limiters and, since Phase 7, by the event request duplicate lock (`event-request-submit:<sha1>` keys, released after each save). |
| `jobs`, `job_batches`, `failed_jobs` | Queue tables (database queue driver) |
| `personal_access_tokens` | Sanctum API tokens. Installed by Sanctum but unused, because the SPA uses cookie authentication. |
