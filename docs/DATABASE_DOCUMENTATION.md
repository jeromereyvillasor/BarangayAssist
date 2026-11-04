# Database Documentation

- **Database:** `barangayassist_db`
- **Engine:** MySQL 8, InnoDB, `utf8mb4_unicode_ci`
- **Schema source of truth:** the Laravel migrations in `backend/database/migrations/`. The 17 application tables are defined in the `2026_11_03_1000xx` baseline migrations.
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
Citizen concern submissions. `category_id` and `office_id` hold the **final human-confirmed** classification and routing. Both are NULL until a reviewer confirms them.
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
- **Use (Phase 6):** the initial assignment is created only by a reviewer's confirmation, with `confirmed_by` set to that reviewer and the reviewer's remarks in `remarks`. One current assignment per concern is enforced in code under a row lock. Reassignment is Phase 8.

### 11. `concern_status_history`
Every concern status change, progress note, and resolution note.
- **PK:** `history_id`
- **FK:** `concern_id` → `concerns`, `updated_by` → `users` (NULL for system entries)
- **Columns:** `previous_status`, `new_status`, `remarks`, `is_resolution`, `is_public`, `updated_at`
- **Use (Phase 6):** the system adds a public `submitted → for_review` entry after the first analysis outcome (or a reviewer does, when classifying first). Each review decision adds an internal entry (`is_public = 0`, `for_review → for_review`) that records the decision, whether it matched the AI suggestion, and the remarks. The initial assignment adds a public `for_review → assigned` entry. Public remarks use neutral interim wording.

### 12. `event_requests`
Barangay event and activity requests. This table is independent of concerns and is never processed by AI.
- **PK:** `event_request_id`
- **Unique:** `reference_no`
- **FK:** `user_id` → `users` (nullable), `barangay_id` → `barangays`
- **Columns:** `organizer_name`, `contact_number`, `contact_email`, `event_title`, `event_type`, `purpose`, `proposed_date`, `proposed_start_time`, `proposed_end_time`, `proposed_venue`, `expected_attendees`, `status` (`submitted` / `for_review` / `for_revision` / `approved` / `rejected`), `submitted_at`, `updated_at`

### 13. `event_request_history`
Review decisions and status changes for event requests.
- **PK:** `history_id`
- **FK:** `event_request_id` → `event_requests`, `reviewed_by` → `users` (NULL for requester-created entries)
- **Columns:** `decision` (`submitted` / `under_review` / `approved` / `rejected` / `request_information` / `request_revision` / `resubmitted`), `previous_status`, `new_status`, `remarks`, `updated_at`

### Supporting: `routing_destinations`
Maps a category to the office, and optionally the default personnel, that should receive it. A NULL `barangay_id` means the rule applies to every barangay.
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
- **FK:** `event_request_id` → `event_requests`

### Supporting: `login_attempts`
Staff login attempts, used for rate limiting.
- **PK:** `attempt_id`
- **Indexes:** (`email`, `attempted_at`), (`ip_address`, `attempted_at`)

### Supporting: `reference_sequences`
Per-prefix, per-year counters for reference numbers.
- **PK:** `sequence_key` (for example `C-2026`)
- **Columns:** `current_value`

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

## Laravel framework tables

These tables are created by Laravel and Sanctum migrations. They hold no application records.

| Table | Purpose |
|---|---|
| `migrations` | Records which migrations have run (`php artisan migrate:status`) |
| `sessions` | Sanctum SPA session storage (`SESSION_DRIVER=database`). `user_id` refers to `users.user_id`, with no foreign key constraint (Laravel default). |
| `cache`, `cache_locks` | Cache store, also used by Laravel's rate limiter |
| `jobs`, `job_batches`, `failed_jobs` | Queue tables (database queue driver) |
| `personal_access_tokens` | Sanctum API tokens. Installed by Sanctum but unused, because the SPA uses cookie authentication. |
