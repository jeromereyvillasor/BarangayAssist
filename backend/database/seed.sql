-- =====================================================================
-- BarangayAssist — seed.sql
-- Import AFTER schema.sql.
--
-- Contains reference data only. No user accounts or passwords are
-- seeded. Create the first administrator with:
--   php backend/bin/create-admin.php
--
-- Items marked "SUBJECT TO LGU CONFIRMATION" are starting values that
-- administrators can edit from the configuration screens.
-- =====================================================================

USE barangayassist_db;
SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- Roles (Chapter 3, UML Use-Case actors)
-- ---------------------------------------------------------------------
INSERT INTO roles (role_key, role_name, description) VALUES
  ('administrator',        'LGU Administrator',
   'Manages users, barangays, offices, categories, and routing destinations; may also review submissions.'),
  ('authorized_personnel', 'Authorized LGU / Barangay Personnel',
   'Reviews AI recommendations, confirms classification and assignment, and reviews event requests.'),
  ('assigned_personnel',   'Assigned Personnel',
   'Views concerns assigned to them, updates status, and records progress and resolution notes.'),
  ('resident',             'Resident / Event Organizer',
   'Reserved for optional resident accounts. Guest submission and reference-number tracking do not require an account.');

-- ---------------------------------------------------------------------
-- Barangays of the Municipality of Bongabong, Oriental Mindoro (36)
-- SUBJECT TO LGU CONFIRMATION against the official PSA/LGU list.
-- ---------------------------------------------------------------------
INSERT INTO barangays (barangay_name) VALUES
  ('Anilao'), ('Aplaya'), ('Bagumbayan I'), ('Bagumbayan II'), ('Batangan'),
  ('Bukal'), ('Camantigue'), ('Carmundo'), ('Cawayan'), ('Dayhagan'),
  ('Formon'), ('Hagan'), ('Hagupit'), ('Ipil'), ('Kaligtasan'),
  ('Labasan'), ('Labonan'), ('Libertad'), ('Lisap'), ('Luna'),
  ('Malitbog'), ('Mapang'), ('Masaguisi'), ('Mina de Oro'), ('Morente'),
  ('Ogbot'), ('Orconuma'), ('Poblacion'), ('Polusahi'), ('Sagana'),
  ('San Isidro'), ('San Jose'), ('San Juan'), ('Santa Cruz'), ('Sigange'),
  ('Tawas');

-- ---------------------------------------------------------------------
-- Concern categories (Figure 3.11, Administrative Configuration)
-- SUBJECT TO LGU CONFIRMATION.
-- ---------------------------------------------------------------------
INSERT INTO concern_categories (category_name, description) VALUES
  ('Infrastructure',    'Roads, lights, facilities'),
  ('Sanitation',        'Garbage, drainage, cleanliness'),
  ('Public Safety',     'Peace and order, security'),
  ('Environment',       'Trees, pollution, flooding'),
  ('Health and Welfare','Medical, social assistance');

-- Offices, personnel, and routing destinations are intentionally not
-- seeded: the participating offices and routing rules must be supplied
-- by the LGU and entered through the administrative configuration module.
