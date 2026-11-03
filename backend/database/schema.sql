-- =====================================================================
-- BarangayAssist: A Web-Based Citizen Concern and Barangay Event Request
-- Management System with AI-Assisted Classification and Routing for the
-- Municipality of Bongabong, Oriental Mindoro
--
-- schema.sql — MySQL 8.x, InnoDB, utf8mb4
-- Import through phpMyAdmin (Import tab) or:
--   mysql -u root < backend/database/schema.sql
--
-- WARNING: this script drops and recreates barangayassist_db.
-- =====================================================================

DROP DATABASE IF EXISTS barangayassist_db;
CREATE DATABASE barangayassist_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE barangayassist_db;

SET NAMES utf8mb4;
SET time_zone = '+08:00';

-- ---------------------------------------------------------------------
-- 1. ROLES — account roles used for permission checks
-- ---------------------------------------------------------------------
CREATE TABLE roles (
  role_id     TINYINT UNSIGNED NOT NULL AUTO_INCREMENT,
  role_key    VARCHAR(40)  NOT NULL,          -- stable identifier used in code
  role_name   VARCHAR(100) NOT NULL,          -- display name
  description VARCHAR(255) NULL,
  PRIMARY KEY (role_id),
  UNIQUE KEY uq_roles_key (role_key)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 2. USERS — authenticated accounts (administrators and personnel)
-- ---------------------------------------------------------------------
CREATE TABLE users (
  user_id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  role_id        TINYINT UNSIGNED NOT NULL,
  full_name      VARCHAR(150) NOT NULL,
  email          VARCHAR(190) NOT NULL,
  password_hash  VARCHAR(255) NOT NULL,       -- PHP password_hash()
  account_status ENUM('active','inactive','locked') NOT NULL DEFAULT 'active',
  last_login_at  DATETIME NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id),
  UNIQUE KEY uq_users_email (email),
  KEY idx_users_role (role_id),
  CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles (role_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 3. BARANGAYS — municipality-wide barangay records (configurable)
-- ---------------------------------------------------------------------
CREATE TABLE barangays (
  barangay_id   SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  barangay_name VARCHAR(120) NOT NULL,
  status        ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (barangay_id),
  UNIQUE KEY uq_barangays_name (barangay_name)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 4. OFFICES — barangay offices or operational groups.
--    barangay_id is NULL for municipal-level offices.
-- ---------------------------------------------------------------------
CREATE TABLE offices (
  office_id   SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  barangay_id SMALLINT UNSIGNED NULL,
  office_name VARCHAR(150) NOT NULL,
  description VARCHAR(255) NULL,
  status      ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (office_id),
  UNIQUE KEY uq_offices_barangay_name (barangay_id, office_name),
  CONSTRAINT fk_offices_barangay FOREIGN KEY (barangay_id) REFERENCES barangays (barangay_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 5. PERSONNEL — links a user account to an office assignment
-- ---------------------------------------------------------------------
CREATE TABLE personnel (
  personnel_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id      INT UNSIGNED NOT NULL,
  office_id    SMALLINT UNSIGNED NOT NULL,
  position     VARCHAR(120) NOT NULL,
  status       ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (personnel_id),
  UNIQUE KEY uq_personnel_user_office (user_id, office_id),
  KEY idx_personnel_office (office_id),
  CONSTRAINT fk_personnel_user FOREIGN KEY (user_id) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_personnel_office FOREIGN KEY (office_id) REFERENCES offices (office_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 6. CONCERN_CATEGORIES — configurable concern classification categories
-- ---------------------------------------------------------------------
CREATE TABLE concern_categories (
  category_id   SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
  category_name VARCHAR(120) NOT NULL,
  description   VARCHAR(255) NULL,
  status        ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (category_id),
  UNIQUE KEY uq_categories_name (category_name)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Supporting: ROUTING_DESTINATIONS — maps a category to the office
-- (and optionally default personnel) that should receive it. A NULL
-- barangay_id means the rule applies to every barangay. The AI routing
-- recommendation may only choose from active rows in this table.
-- ---------------------------------------------------------------------
CREATE TABLE routing_destinations (
  routing_id   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  category_id  SMALLINT UNSIGNED NOT NULL,
  office_id    SMALLINT UNSIGNED NOT NULL,
  barangay_id  SMALLINT UNSIGNED NULL,
  personnel_id INT UNSIGNED NULL,
  notes        VARCHAR(255) NULL,
  status       ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (routing_id),
  UNIQUE KEY uq_routing_rule (category_id, office_id, barangay_id),
  KEY idx_routing_office (office_id),
  KEY idx_routing_barangay (barangay_id),
  CONSTRAINT fk_routing_category FOREIGN KEY (category_id) REFERENCES concern_categories (category_id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_routing_office FOREIGN KEY (office_id) REFERENCES offices (office_id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_routing_barangay FOREIGN KEY (barangay_id) REFERENCES barangays (barangay_id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_routing_personnel FOREIGN KEY (personnel_id) REFERENCES personnel (personnel_id)
    ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 7. CONCERNS — citizen concern submissions.
--    category_id / office_id hold the FINAL HUMAN-CONFIRMED decision and
--    stay NULL until authorized personnel confirm. The original AI
--    suggestion lives only in ai_classifications.
-- ---------------------------------------------------------------------
CREATE TABLE concerns (
  concern_id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  reference_no           VARCHAR(20)  NOT NULL,
  user_id                INT UNSIGNED NULL,            -- NULL for guest submissions
  barangay_id            SMALLINT UNSIGNED NOT NULL,
  category_id            SMALLINT UNSIGNED NULL,       -- final, human-confirmed
  office_id              SMALLINT UNSIGNED NULL,       -- final routing destination
  submitter_name         VARCHAR(150) NOT NULL,
  contact_number         VARCHAR(20)  NOT NULL,        -- normalized digits; used for tracking verification
  contact_email          VARCHAR(190) NULL,
  location               VARCHAR(255) NOT NULL,
  description            TEXT NOT NULL,
  status                 ENUM('submitted','for_review','assigned','in_progress','resolved') NOT NULL DEFAULT 'submitted',
  classified_by          INT UNSIGNED NULL,            -- reviewer who confirmed category and routing
  classified_at          DATETIME NULL,
  classification_remarks VARCHAR(500) NULL,
  submitted_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (concern_id),
  UNIQUE KEY uq_concerns_reference (reference_no),
  KEY idx_concerns_status (status),
  KEY idx_concerns_barangay (barangay_id),
  KEY idx_concerns_category (category_id),
  KEY idx_concerns_office (office_id),
  KEY idx_concerns_submitted (submitted_at),
  CONSTRAINT fk_concerns_user FOREIGN KEY (user_id) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT fk_concerns_barangay FOREIGN KEY (barangay_id) REFERENCES barangays (barangay_id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_concerns_category FOREIGN KEY (category_id) REFERENCES concern_categories (category_id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_concerns_office FOREIGN KEY (office_id) REFERENCES offices (office_id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_concerns_classified_by FOREIGN KEY (classified_by) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 8. ATTACHMENTS — supporting images for concerns.
--    file_path is relative to backend/storage/uploads (not web-accessible).
-- ---------------------------------------------------------------------
CREATE TABLE attachments (
  attachment_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  concern_id    INT UNSIGNED NOT NULL,
  file_path     VARCHAR(255) NOT NULL,
  original_name VARCHAR(255) NOT NULL,
  mime_type     VARCHAR(100) NOT NULL,
  file_size     INT UNSIGNED NOT NULL,
  uploaded_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (attachment_id),
  KEY idx_attachments_concern (concern_id),
  CONSTRAINT fk_attachments_concern FOREIGN KEY (concern_id) REFERENCES concerns (concern_id)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 9. AI_CLASSIFICATIONS — the ORIGINAL advisory AI output, never
--    overwritten by human review. A failed call is stored with
--    result_status = 'failed' so it is never mistaken for a completed one.
-- ---------------------------------------------------------------------
CREATE TABLE ai_classifications (
  ai_id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  concern_id              INT UNSIGNED NOT NULL,
  result_status           ENUM('completed','failed','invalid') NOT NULL,
  provider                VARCHAR(60)  NULL,
  model                   VARCHAR(100) NULL,
  suggested_category_id   SMALLINT UNSIGNED NULL,
  suggested_office_id     SMALLINT UNSIGNED NULL,
  suggested_personnel_id  INT UNSIGNED NULL,
  suggested_route         VARCHAR(255) NULL,           -- human-readable routing suggestion
  confidence              DECIMAL(4,3) NULL,           -- 0.000 – 1.000 when available
  explanation             TEXT NULL,
  error_message           VARCHAR(500) NULL,           -- sanitized; never contains secrets
  reviewed_by             INT UNSIGNED NULL,
  reviewed_at             DATETIME NULL,
  review_outcome          ENUM('confirmed','modified') NULL,
  created_at              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ai_id),
  KEY idx_ai_concern (concern_id),
  CONSTRAINT fk_ai_concern FOREIGN KEY (concern_id) REFERENCES concerns (concern_id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_ai_category FOREIGN KEY (suggested_category_id) REFERENCES concern_categories (category_id)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT fk_ai_office FOREIGN KEY (suggested_office_id) REFERENCES offices (office_id)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT fk_ai_personnel FOREIGN KEY (suggested_personnel_id) REFERENCES personnel (personnel_id)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT fk_ai_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 10. ASSIGNMENTS — human-confirmed assignments. Re-assignment adds a
--     new row and clears is_current on the old one, preserving history.
-- ---------------------------------------------------------------------
CREATE TABLE assignments (
  assignment_id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  concern_id            INT UNSIGNED NOT NULL,
  assigned_personnel_id INT UNSIGNED NOT NULL,
  confirmed_by          INT UNSIGNED NOT NULL,
  remarks               VARCHAR(500) NULL,
  is_current            TINYINT(1) NOT NULL DEFAULT 1,
  assigned_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (assignment_id),
  KEY idx_assignments_concern (concern_id, is_current),
  KEY idx_assignments_personnel (assigned_personnel_id, is_current),
  CONSTRAINT fk_assignments_concern FOREIGN KEY (concern_id) REFERENCES concerns (concern_id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_assignments_personnel FOREIGN KEY (assigned_personnel_id) REFERENCES personnel (personnel_id)
    ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT fk_assignments_confirmed_by FOREIGN KEY (confirmed_by) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 11. CONCERN_STATUS_HISTORY — every status change and progress note.
--     updated_by is NULL for entries created by the system on submission.
--     is_public controls whether the remark is shown on resident tracking.
-- ---------------------------------------------------------------------
CREATE TABLE concern_status_history (
  history_id      INT UNSIGNED NOT NULL AUTO_INCREMENT,
  concern_id      INT UNSIGNED NOT NULL,
  updated_by      INT UNSIGNED NULL,
  previous_status ENUM('submitted','for_review','assigned','in_progress','resolved') NULL,
  new_status      ENUM('submitted','for_review','assigned','in_progress','resolved') NOT NULL,
  remarks         TEXT NULL,
  is_resolution   TINYINT(1) NOT NULL DEFAULT 0,
  is_public       TINYINT(1) NOT NULL DEFAULT 1,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_csh_concern (concern_id, updated_at),
  CONSTRAINT fk_csh_concern FOREIGN KEY (concern_id) REFERENCES concerns (concern_id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_csh_updated_by FOREIGN KEY (updated_by) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 12. EVENT_REQUESTS — barangay event / activity requests.
--     Separate from concerns; never processed by the AI component.
-- ---------------------------------------------------------------------
CREATE TABLE event_requests (
  event_request_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  reference_no        VARCHAR(20)  NOT NULL,
  user_id             INT UNSIGNED NULL,               -- NULL for guest submissions
  barangay_id         SMALLINT UNSIGNED NOT NULL,
  organizer_name      VARCHAR(150) NOT NULL,
  contact_number      VARCHAR(20)  NOT NULL,           -- normalized digits; used for tracking verification
  contact_email       VARCHAR(190) NULL,
  event_title         VARCHAR(200) NOT NULL,
  event_type          VARCHAR(100) NOT NULL,
  purpose             TEXT NOT NULL,
  proposed_date       DATE NOT NULL,
  proposed_start_time TIME NOT NULL,
  proposed_end_time   TIME NULL,
  proposed_venue      VARCHAR(255) NOT NULL,
  expected_attendees  INT UNSIGNED NOT NULL,
  status              ENUM('submitted','for_review','for_revision','approved','rejected') NOT NULL DEFAULT 'submitted',
  submitted_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (event_request_id),
  UNIQUE KEY uq_event_requests_reference (reference_no),
  KEY idx_event_requests_status (status),
  KEY idx_event_requests_barangay (barangay_id),
  KEY idx_event_requests_date (proposed_date),
  CONSTRAINT fk_event_requests_user FOREIGN KEY (user_id) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE SET NULL,
  CONSTRAINT fk_event_requests_barangay FOREIGN KEY (barangay_id) REFERENCES barangays (barangay_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Supporting: EVENT_REQUEST_ATTACHMENTS — supporting documents
-- ---------------------------------------------------------------------
CREATE TABLE event_request_attachments (
  attachment_id    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_request_id INT UNSIGNED NOT NULL,
  file_path        VARCHAR(255) NOT NULL,
  original_name    VARCHAR(255) NOT NULL,
  mime_type        VARCHAR(100) NOT NULL,
  file_size        INT UNSIGNED NOT NULL,
  uploaded_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (attachment_id),
  KEY idx_era_event_request (event_request_id),
  CONSTRAINT fk_era_event_request FOREIGN KEY (event_request_id) REFERENCES event_requests (event_request_id)
    ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- 13. EVENT_REQUEST_HISTORY — review decisions and status changes.
--     reviewed_by is NULL for entries created by the requester
--     (initial submission, resubmission after revision).
-- ---------------------------------------------------------------------
CREATE TABLE event_request_history (
  history_id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_request_id INT UNSIGNED NOT NULL,
  reviewed_by      INT UNSIGNED NULL,
  decision         ENUM('submitted','under_review','approved','rejected','request_information','request_revision','resubmitted') NOT NULL,
  previous_status  ENUM('submitted','for_review','for_revision','approved','rejected') NULL,
  new_status       ENUM('submitted','for_review','for_revision','approved','rejected') NOT NULL,
  remarks          TEXT NULL,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (history_id),
  KEY idx_erh_event_request (event_request_id, updated_at),
  CONSTRAINT fk_erh_event_request FOREIGN KEY (event_request_id) REFERENCES event_requests (event_request_id)
    ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT fk_erh_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES users (user_id)
    ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Supporting: LOGIN_ATTEMPTS — brute-force protection for staff login
-- ---------------------------------------------------------------------
CREATE TABLE login_attempts (
  attempt_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  email        VARCHAR(190) NOT NULL,
  ip_address   VARCHAR(45)  NOT NULL,
  succeeded    TINYINT(1)   NOT NULL DEFAULT 0,
  attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (attempt_id),
  KEY idx_login_attempts_email (email, attempted_at),
  KEY idx_login_attempts_ip (ip_address, attempted_at)
) ENGINE=InnoDB;

-- ---------------------------------------------------------------------
-- Supporting: REFERENCE_SEQUENCES — per-prefix, per-year counters used
-- to issue unique reference numbers (e.g. BA-C-2026-00042) inside a
-- transaction with SELECT ... FOR UPDATE.
-- ---------------------------------------------------------------------
CREATE TABLE reference_sequences (
  sequence_key VARCHAR(20)  NOT NULL,          -- e.g. 'C-2026', 'E-2026'
  current_value INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (sequence_key)
) ENGINE=InnoDB;
