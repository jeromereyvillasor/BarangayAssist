-- =====================================================================================
-- READ-ONLY routing configuration audit for barangayassist_db (automatic routing, Phase 8)
--
-- Run by the project owner, by hand, in phpMyAdmin (SQL tab) against barangayassist_db.
-- Every statement is a SELECT inside a READ ONLY transaction: nothing is changed.
-- The results contain configuration names and counts only, no resident details.
--
-- What to look for (see docs/DATABASE_DOCUMENTATION.md, "Routing configuration audit"):
--   Q1 rows      legacy barangay-specific rules: kept, never used; review or deactivate.
--   Q2 rows      barangay offices used by rules: they can no longer receive routed concerns.
--   Q3 rows      active categories with NO route: their concerns cannot be assigned.
--   Q4 rows      categories with MORE THAN ONE active municipality-wide rule: ambiguous;
--                assignment is blocked until only one is active. A business decision.
--   Q5 rows      municipality-wide rules that are inactive or point to an inactive or
--                barangay office or an inactive category (not usable).
--   Q6 counts    concerns already confirmed but not assigned: shown as "not routed" until
--                a reviewer confirms the category again.
--   Q7 counts    assigned concerns whose office is no longer the route (never rerouted).
-- If Q3 or Q4 return rows, stop and decide the configuration before deployment.
-- =====================================================================================

START TRANSACTION READ ONLY;

-- Q1. Legacy barangay-specific routing rules (any status).
SELECT r.routing_id, c.category_name, o.office_name, b.barangay_name AS only_for_barangay,
       r.status, r.notes
FROM routing_destinations r
JOIN concern_categories c ON c.category_id = r.category_id
JOIN offices o ON o.office_id = r.office_id
JOIN barangays b ON b.barangay_id = r.barangay_id
WHERE r.barangay_id IS NOT NULL
ORDER BY r.status, c.category_name, r.routing_id;

-- Q2. Barangay offices referenced by routing rules.
SELECT o.office_id, o.office_name, b.barangay_name AS office_barangay, o.status AS office_status,
       COUNT(r.routing_id) AS rules, SUM(r.status = 'active') AS active_rules,
       SUM(r.barangay_id IS NULL) AS municipality_wide_rules
FROM offices o
JOIN barangays b ON b.barangay_id = o.barangay_id
JOIN routing_destinations r ON r.office_id = o.office_id
GROUP BY o.office_id, o.office_name, b.barangay_name, o.status
ORDER BY o.office_name;

-- Q3. Active categories without a usable municipality-wide rule (ROUTING_MISSING).
SELECT c.category_id, c.category_name
FROM concern_categories c
WHERE c.status = 'active'
  AND NOT EXISTS (
      SELECT 1 FROM routing_destinations r
      JOIN offices o ON o.office_id = r.office_id
      WHERE r.category_id = c.category_id AND r.barangay_id IS NULL AND r.status = 'active'
        AND o.status = 'active' AND o.barangay_id IS NULL)
ORDER BY c.category_name;

-- Q4. Categories with more than one ACTIVE municipality-wide rule.
--     usable_rules > 1 is ROUTING_AMBIGUOUS today. With active_rules > 1, no further rule
--     can be created or activated for the category (RT-6); deactivating the extra rules
--     on the Routing destinations page is always allowed and fixes it.
SELECT c.category_id, c.category_name,
       COUNT(*) AS active_rules,
       SUM(o.status = 'active' AND o.barangay_id IS NULL) AS usable_rules,
       GROUP_CONCAT(CONCAT(o.office_name, ' (rule #', r.routing_id, ', office ', o.status,
                           IF(o.barangay_id IS NULL, '', ', barangay office'), ')')
                    ORDER BY r.routing_id SEPARATOR '; ') AS rules
FROM routing_destinations r
JOIN concern_categories c ON c.category_id = r.category_id
JOIN offices o ON o.office_id = r.office_id
WHERE r.barangay_id IS NULL AND r.status = 'active'
GROUP BY c.category_id, c.category_name
HAVING COUNT(*) > 1
ORDER BY c.category_name;

-- Q5. Municipality-wide rules that are not usable, and why.
SELECT r.routing_id, c.category_name, c.status AS category_status, o.office_name,
       o.status AS office_status, (o.barangay_id IS NOT NULL) AS is_barangay_office,
       r.status AS rule_status, r.personnel_id AS default_personnel_id
FROM routing_destinations r
JOIN concern_categories c ON c.category_id = r.category_id
JOIN offices o ON o.office_id = r.office_id
WHERE r.barangay_id IS NULL
  AND (r.status <> 'active' OR o.status <> 'active' OR o.barangay_id IS NOT NULL OR c.status <> 'active')
ORDER BY c.category_name, r.routing_id;

-- Q6. Concerns confirmed by a reviewer but not yet assigned, per category (counts only).
SELECT c.category_name, COUNT(*) AS confirmed_unassigned,
       SUM(k.office_id IS NULL) AS without_office
FROM concerns k
JOIN concern_categories c ON c.category_id = k.category_id
WHERE k.status = 'for_review' AND k.classified_at IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM assignments a WHERE a.concern_id = k.concern_id AND a.is_current = 1)
GROUP BY c.category_name
ORDER BY c.category_name;

-- Q7. Assigned, in-progress, or resolved concerns whose office is a barangay office or is
--     not the category's single current route (counts only; they are never rerouted).
SELECT c.category_name, k.status, COUNT(*) AS concerns
FROM concerns k
JOIN concern_categories c ON c.category_id = k.category_id
JOIN offices o ON o.office_id = k.office_id
WHERE k.status IN ('assigned', 'in_progress', 'resolved')
  AND (o.barangay_id IS NOT NULL OR NOT EXISTS (
      SELECT 1 FROM routing_destinations r
      WHERE r.category_id = k.category_id AND r.office_id = k.office_id
        AND r.barangay_id IS NULL AND r.status = 'active'))
GROUP BY c.category_name, k.status
ORDER BY c.category_name, k.status;

COMMIT;
