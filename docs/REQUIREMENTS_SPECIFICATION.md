# Requirements and Implementation Specification (Phase 8 onward)

**Status:** requirements draft, 2026-11-17.
- **Decisions confirmed by the project owner (2026-11-17):** D5, D6, D7, D9, D11, D12, D16, D17 (section 17.1). The migrations among them (M1, M2, M3) are approved **in principle only**: each still needs migration review and temporary-MySQL testing, and separate explicit approval before it is applied to `barangayassist_db`.
- **All other decisions remain PENDING APPROVAL** (section 17.2).
- **Implemented so far:**
  - the concern status lifecycle (section 7), merged through pull request #9;
  - assignment integrity (D9: migration M2, row locking, and checks repeated under the lock), merged through pull request #10. M2 is **not applied** to `barangayassist_db`;
  - automatic municipal routing (section 5, decisions Q1 to Q8 of 2026-11-21), on branch `feature/automatic-routing` (2026-11-22). No migration.

  Nothing else in this document is implemented yet, apart from what section 2 lists as existing.

**Baseline:** `main` at `7831ad3` (pull request #7 merged). 576 tests and 5,560 assertions pass.

**Scope:** this document consolidates the requirements for the next development stage:
- the concern status lifecycle;
- municipality-wide automatic routing and hybrid personnel assignment;
- dashboards;
- Event Suggestions;
- the AI provider;
- the related security and database work.

It extends, and does not replace, the documents below.

| Document | What it covers |
|---|---|
| `WORKFLOWS.md` | Implemented behaviour |
| `ROLES_AND_PERMISSIONS.md` | Current access rules |
| `DATABASE_DOCUMENTATION.md` | Current schema |
| `SECURITY.md` | Current controls |
| `TESTING.md` | Current test suite |

**How to read the labels:**

| Label | Meaning |
|---|---|
| **CONFIRMED** | Decided by the project owner. Built as written. |
| **PROPOSED** | A design or rule recommended here. It becomes CONFIRMED only when the project owner explicitly confirms it, either for this document or at the start of the relevant checkpoint. Until then it must not be treated as decided. |
| **PENDING APPROVAL** | A policy decision, an LGU or DPO confirmation, or a database migration that needs explicit approval before the dependent work can start. Each has a recommended default in section 17. |

**Other conventions:**
- **[V]** marks a fact verified in the code at the baseline commit.
- Office names, wording, and limits marked **[Interim]** are placeholders until the LGU confirms them.

---

## 1. Project overview and scope

BarangayAssist lets residents of Bongabong submit concerns and barangay event suggestions without an account, and track them by reference number. Municipal staff then review, route, and act on them.

**Technology stack:**
- Laravel 13 API under `/api/v1`, with Sanctum cookie sessions;
- a React and TypeScript frontend;
- MySQL 8.4.

**In scope for this stage:**
- the concern lifecycle after assignment;
- automatic, rule-based routing and assignment;
- dashboards;
- the Event Suggestions wording and the Deferred status;
- the AI provider adapter (built and tested, but disabled until approved);
- the related integrity and security work.

**Out of scope:**
- **Notifications:** email and SMS.
- **Reports and evaluation:** reports beyond the dashboard counts, and the ISO/IEC 25010 evaluation (Phase 9).
- **Reassignment:** reassigning a concern after it has been assigned. Out of scope for this release (CONFIRMED, D12).
- **Reopening:** reopening a resolved concern. Out of scope for this release (CONFIRMED, D7).
- **Cleanup of live data:** any change to existing data in `barangayassist_db`, which needs separate approval.

---

## 2. Existing verified functionality [V]

| Area | Implemented today |
|---|---|
| Public concerns | Submission without a category field, an optional photo, a reference number `BA-C-YYYY-XXXXXXXX`, and tracking by reference plus mobile number |
| AI pipeline | Every submission queues one `ClassifyConcern` job:<br>- the description is cleaned by `DescriptionSanitizer`;<br>- the output is checked by `ClassifierResponseValidator`;<br>- the result is stored in `ai_classifications`;<br>- the concern moves to For Review.<br><br>The bound classifier is `UnconfiguredClassifier`, so every live result is `failed / not_configured`. The AI suggests only a category. |
| Human review | Authorized Personnel and Administrators confirm or correct the category. They then **choose the office and personnel manually** to create the initial assignment:<br>- the concern row is locked;<br>- `409` if the AI suggestion changed or the concern is already assigned;<br>- `confirmed_by` records the reviewer. |
| Routing configuration | Administrators manage rules mapping a category to an office, for every barangay (`barangay_id` NULL) or for one barangay, with optional default personnel. **Barangay-specific rules are allowed and currently take priority** (`RoutingConfigurationService::destinationsFor()`). |
| Eligibility check | `RoutingConfigurationService::assignmentProblem()` requires:<br>- active personnel in the selected office;<br>- the office is active;<br>- the account is active;<br>- the role is Authorized Personnel **or** Assigned Personnel (`Role::ASSIGNABLE_ROLES`). |
| After assignment | **Not implemented.** No code moves a concern to In Progress or Resolved. The schema already has both statuses and `concern_status_history.is_resolution`. |
| Event requests | Public submission with up to 3 documents, tracking, requester updates while For Revision, staff decisions following a transition table, internal notes (`is_public`), and duplicate protection over `EventRequest::OPEN_STATUSES` = submitted, for_review, for_revision. |
| Dashboard | `StaffOverviewService` returns concern totals and counts by status, scoped to current assignments for Assigned Personnel. There is no activity feed and no workload view. |
| Platform | - Response contract, `/api/v1` with a deprecated `/api` alias, filtering, sorting, policies, rate limits including the per-account sign-in limit, model factories.<br>- Private file storage with policy-checked downloads.<br>- Inactive accounts are blocked by the `active` middleware. |

**Gaps found during this review [V]:**
1. **Inactive office memberships keep access.** `ConcernPolicy::view` lets Assigned Personnel see a concern whenever a current assignment's personnel record belongs to them. It **does not check that the personnel record (office membership) is still active.** A user whose membership is deactivated, but whose account stays active, keeps access to concerns still assigned through that membership. Severity: low, because the user must still be active staff. The fix is SEC-3.
2. **One current assignment is guaranteed only by the code.** No database constraint enforces one current assignment per concern. The indexes on `assignments` are not unique. Today only the row lock in `ConcernReviewService` prevents duplicates. *(Addressed on `feature/assignment-integrity` by migration M2; see 6.6.)*
3. **No record of configuration changes.** There is no audit trail of changes to routing, office, or personnel configuration beyond `created_at` and `updated_at`.

---

## 3. Confirmed business requirements

### 3.1 Concern classification

| ID | Requirement | Label |
|---|---|---|
| CL-1 | Residents never choose a concern category. | CONFIRMED (already implemented) |
| CL-2 | Every submitted concern goes through the AI classification pipeline. | CONFIRMED (already implemented) |
| CL-3 | Five official categories: Environment, Health and Welfare, Infrastructure, Public Safety, Sanitation. | CONFIRMED. These are exactly the five seeded by `ConcernCategorySeeder` [V]. |
| CL-4 | Authorized Personnel confirm or correct the AI-suggested category. | CONFIRMED (already implemented) |
| CL-5 | The human-confirmed category is the only basis for routing. | CONFIRMED |
| CL-6 | The AI never selects an office or a personnel account. | CONFIRMED |
| CL-7 | The AI suggestion still shows a *suggested office*, taken from the routing rules, for information only. Under section 5 it is computed with the same municipality-wide resolver. It is stored on the AI row only and never routes the concern. | CONFIRMED (2026-11-21) (implemented 2026-11-22 on `feature/automatic-routing`) |

### 3.2 Summary of the other confirmed decisions

These are detailed in sections 5–9:

- **Routing:**
  - one category-to-office mapping for all barangays;
  - barangay-specific rules are blocked in both the backend and the administration interface;
  - existing barangay-specific rules are kept until cleanup is explicitly approved;
  - missing or ambiguous routing is flagged, and the system never picks an office arbitrarily.
- **Automatic assignment:**
  - only Assigned Personnel accounts are chosen;
  - workload is counted per person, across that person's office memberships, as current assignments whose concern is Assigned or In Progress;
  - the lowest workload wins, and ties are broken by rotation (round-robin); the exact method is proposed in section 6.3 and still pending (D21);
  - manual fallback through Authorized Personnel;
  - transactional and safe under concurrency, with no duplicate current assignments;
  - `confirmed_by` records the approving reviewer.
- **Lifecycle:**
  - Assigned → In Progress → Resolved;
  - only the current assignee changes the status (D5);
  - resolution remarks are visible to the resident, and optional internal notes stay private (D6);
  - no reopening and no reassignment in this release (D7, D12).
- **Integrity and audit:**
  - a database-level guard allowing one current assignment per concern (M2), subject to a read-only duplicate check and migration review (D9);
  - a configuration audit log table (M3), approved in principle (D16).
- **Event requests:**
  - user-facing wording becomes "Event Suggestions";
  - API paths and database identifiers stay unchanged;
  - a new Deferred status is added; its migration M1 is approved subject to temporary-MySQL testing and separate approval for the live database (D17);
  - Deferred counts as open for duplicate protection, and the "awaiting decision" filter is separated (D11);
  - For Revision is kept.
- **AI provider:** external calls stay disabled until the project owner and the DPO approve them.

---

## 4. Complete concern workflow (target)

```
Resident submits ─► Submitted ─► (AI job) ─► For Review
                                              │
             Authorized Personnel confirms or corrects the category
                                              │
                     Municipality-wide routing resolver (section 5)
               ┌──────────────┬──────────────────┴──────────────┐
          exactly one     missing rule              more than one rule
          usable office       │                           │
               │              └──── flagged: stays For Review ────┘
               │                    (internal history entry)
     Hybrid assignment (section 6)
       ┌───────┴─────────────────────┐
  an eligible Assigned       no eligible Assigned Personnel
  Personnel account          → flagged; manual fallback by
       │                       Authorized Personnel (section 6.5)
       ▼
    Assigned ─► In Progress ─► Resolved        (section 7, current assignee only)
```

| Step | Who or what | Concern status after | History entry | Label |
|---|---|---|---|---|
| Submit | Resident | Submitted | Public, system | CONFIRMED (existing) |
| AI analysis | Queue job | For Review | Public interim remark | CONFIRMED (existing) |
| Confirm category | Authorized Personnel or Administrator | For Review | Internal | CONFIRMED (existing) |
| Route and assign automatically | System, inside the reviewer's confirmation request | Assigned | Public "assigned to the responsible office" **[Interim]**, plus an internal entry naming the method (automatic) | PROPOSED |
| Flag | System | For Review (unchanged) | Internal, with a reason code (section 5.4) | PROPOSED |
| Manual assignment (fallback) | Authorized Personnel or Administrator | Assigned | Public plus internal (method: manual, with a required reason) | PROPOSED |
| Start work | Current assignee | In Progress | Public interim remark | PROPOSED |
| Resolve | Current assignee (D5) | Resolved | Public resolution entry (`is_resolution = 1`, D6), plus an optional internal note | CONFIRMED (rules); PROPOSED (endpoint design) |

**The two review actions (PROPOSED):**
- **"Confirm and assign automatically"** is the default.
- **"Confirm category only"** is the existing action.

Automatic assignment runs **synchronously inside the review request**, not in a queue. The reviewer sees the result, or the flag reason, immediately, and `confirmed_by` is the reviewer.

---

## 5. Municipality-wide routing specification

### 5.1 Rules

| ID | Requirement | Label |
|---|---|---|
| RT-1 | Routing applies to all 36 barangays in the seed. The list must be verified by the LGU. | CONFIRMED (36 seeded [V]; LGU verification pending) |
| RT-2 | Only **municipality-wide** rules (`barangay_id` NULL) are used for routing, automatic or manual. Barangay-specific rules are ignored by the resolver. | CONFIRMED |
| RT-3 | Creating a barangay-specific rule, or changing a rule's scope to one barangay, is refused with `422` in `SaveRoutingDestinationRequest`. The administration form removes the barangay selector. | CONFIRMED |
| RT-4 | Existing barangay-specific rules are **not deleted or changed** automatically. Administrators see them in a "Legacy barangay rules: review needed" list and may deactivate them with the existing action. Any bulk cleanup needs separate approval. | CONFIRMED |
| RT-5 | Deactivating or editing the notes of a legacy rule stays allowed. Re-activating one, or changing its category, office, scope, or default personnel, is refused. | CONFIRMED (Q5) (implemented 2026-11-22 on `feature/automatic-routing`) |
| RT-6 | At most **one active municipality-wide rule per category**. Saving or activating a second one is refused with `422`, naming the existing rule. This prevents ambiguity at its source. Ambiguity can still exist in old data, and the resolver handles it (RT-8). The check is repeated under a lock on the category row. | CONFIRMED (Q4) (implemented 2026-11-22 on `feature/automatic-routing`) |
| RT-7 | The rule only counts as **usable** when the rule, the category, and the office are all active, and the office is municipal (`offices.barangay_id` NULL). | CONFIRMED (Q3, D2) (implemented 2026-11-22 on `feature/automatic-routing`) |
| RT-8 | The resolver returns exactly one office, or a flag (section 5.4). It never chooses between several usable rules. | CONFIRMED |
| RT-9 | The routing rule's default personnel (`routing_destinations.personnel_id`) **is not used** by automatic assignment, so workload balancing is not bypassed. The column is kept. It is only a suggestion shown to the reviewer; it never creates or changes an assignment. | CONFIRMED (Q6, D3) (implemented 2026-11-22 on `feature/automatic-routing`) |
| RT-10 | The office names in the provisional mapping are created by the Administrator through the existing pages. **No office names are seeded or invented.** | CONFIRMED |

**Provisional mapping [Interim]**, with the office names to be confirmed by the LGU:

| Category | Office |
|---|---|
| Environment | Environment Office |
| Health and Welfare | Health and Welfare Office |
| Infrastructure | Infrastructure Office |
| Public Safety | Public Safety Office |
| Sanitation | Sanitation Office |

**Consequence of RT-2 and RT-7:**
- Barangay-level offices can no longer receive concerns through routing. Today a barangay office may only be the destination of a rule for its own barangay [V].
- The offices themselves are not affected.
- This is listed in the checklist as D2 for acknowledgement.

### 5.2 Resolver algorithm (CONFIRMED; implemented 2026-11-22 on `feature/automatic-routing`)

```
resolve(category_id):
  rules = active routing rules
          where category_id = :category and barangay_id IS NULL
          joined to active category and active municipal office
  0 rules  → flag ROUTING_MISSING
  2+ rules → flag ROUTING_AMBIGUOUS (list the candidate offices in the internal entry)
  1 rule   → office_id
```

- **Where it lives:** in `RoutingConfigurationService`. It replaces the barangay-first ordering for review and AI-suggestion purposes.
- **Database work:** one query with no N+1. It is tested with the CP-05 query-count pattern.

### 5.3 Administration interface (CONFIRMED; implemented 2026-11-22 on `feature/automatic-routing`)

- **Coverage page:** shows one status per category:
  - OK, with the office name;
  - Missing;
  - Ambiguous, with the offices listed;
  - Office has no eligible Assigned Personnel.
- **Legacy barangay rules:** shown in a separate read-only section with a deactivate action.
- **Rule form:** has no barangay selector.

### 5.4 Flagging (CONFIRMED, Q7, no migration; implemented 2026-11-22 on `feature/automatic-routing`)

A flagged concern **stays For Review** with its category confirmed. An internal history entry is added:
- `is_public = 0`;
- `previous_status` and `new_status` both `for_review`;
- remarks begin with a fixed reason code.

| Reason code | Cause |
|---|---|
| `ROUTING_MISSING` | No usable municipality-wide rule for the confirmed category |
| `ROUTING_AMBIGUOUS` | More than one usable rule |
| `NO_ELIGIBLE_PERSONNEL` | The office has no eligible Assigned Personnel (section 6.5) |

**How "needs attention" is found:** a concern needs attention when its status is For Review, its category has been confirmed by a reviewer (the existing `confirmed` list field), and it has no current assignment. This is derived, so **no flag column is needed**. The reason shown is the latest internal entry with a reason code.

**Who resolves a flag:**
- **Administrator:** fixes the configuration.
- **Authorized Personnel:** then retries "assign automatically", or uses manual fallback.

**Alternative:** a dedicated `concerns.routing_flag` column (migration M6). It would make filtering simpler but is **not recommended** at this size.

---

## 6. Hybrid personnel assignment algorithm

### 6.1 Eligibility (CONFIRMED, with the PROPOSED precise definition)

A **candidate** for automatic assignment to office *O* is a `personnel` row with all of the following:
- `personnel.office_id = O` and `personnel.status = 'active'`;
- the office is active;
- `users.account_status = 'active'`;
- the user's role is **Assigned Personnel only**. Authorized Personnel are never chosen automatically (CONFIRMED). `assignmentProblem()` stays unchanged for manual assignment, which still allows both roles.

### 6.2 Workload (CONFIRMED rule, PROPOSED query)

```
workload(user) = count of assignments a
                 join personnel p on p.personnel_id = a.assigned_personnel_id
                 join concerns  c on c.concern_id = a.concern_id
                 where p.user_id = :user
                   and a.is_current = 1
                   and c.status in ('assigned', 'in_progress')
```

**What it counts:**
- per **person**, across all of the person's memberships, including inactive memberships that still hold current assignments;
- Resolved concerns and non-current assignments are excluded.

**How it runs:** one grouped query for all candidates.

### 6.3 Selection: lowest workload, then least recently assigned (PROPOSED, D21)

**Selection order:**
1. **Lowest workload** (section 6.2) wins. This is the CONFIRMED primary rule.
2. **Equal workload:** the candidate whose **latest assignment is oldest** wins.
   - **Recency is measured by assignment ID:** `MAX(assignments.assignment_id)` over the person's assignments (joined through `personnel.user_id`). This includes assignments of any kind: automatic or manual, in any office, current or not.
   - **Never assigned:** a person with no assignment at all counts as the oldest, so they win the tie.
3. **Still equal:** `users.user_id` ascending. This happens only between people who have never been assigned, and keeps the choice deterministic.

**Why the assignment ID rather than `assigned_at`:**
- `assigned_at` is a `DATETIME` with **one-second precision** [V], so two assignments in the same second would tie.
- `assignment_id` is an auto-increment key: unique, never reused, and increasing in insertion order.
- The candidate lock in 6.4 makes insertion order match decision order (see below).
- `assigned_at` is kept for display and reports only.
- No schema change is needed.

**This is least-recently-assigned balancing, not a strict persistent round-robin.** The difference:

| | Least recently assigned (proposed) | Strict persistent round-robin (not proposed) |
|---|---|---|
| **State** | None. Computed from existing assignments on every decision. | A stored pointer per office, for example `offices.last_assigned_user_id` or a `rotation_state` table. **Needs a migration.** |
| **Order** | No fixed cyclic list. Among people with equal workload, whoever waited longest goes next. | A fixed order (for example by user ID) that the pointer walks through. |
| **When it applies** | Only among people with **equal workload**. Workload decides first. | Can ignore workload or be combined with it. |
| **Assignments elsewhere** | A manual assignment, or an assignment through another office membership, counts as that person's latest assignment and moves them to the back. This matches the confirmed per-person workload rule. | The pointer only sees assignments made by its own office's rotation. |
| **Membership changes** | Self-correcting: new members (never assigned) go first; removed members simply stop being candidates. | The pointer can point to a removed person and needs repair rules. |
| **Fairness result** | Over time, equal-workload candidates receive turns in waiting order. Exact alternation (A, B, C, A, B, C) is **not guaranteed**, because workload changes as concerns are resolved. | Exact alternation, at the cost of stored state and the same locking. |

**Recommendation:** least recently assigned, as above. A strict persistent rotation is not proposed. If one is ever required, it needs a new decision and a migration.

**Concurrency requirements:**
- **CR-1:** an automatic assignment computes workload and recency only **after** locking every candidate's `users` row (6.4, step 5). Two automatic assignments that share any candidate therefore run one after the other, and the second sees the first one's result.
- **CR-2:** a manual assignment (6.5) also locks the chosen person's `users` row before inserting. Manual and automatic assignments for the same person are therefore serialized, and ID order matches decision order.
- **CR-3:** a status change (section 7) locks the concern row and then the assignee's `users` row, in that order (the same order as assignment). A concurrent assignment then never counts a workload that is just being reduced by a resolution.
- **CR-4:** locks are always taken in the order concern row, then `users` rows by ascending `user_id`. With one consistent order, two of these transactions cannot deadlock each other.
- **CR-5:** the transaction is retried automatically on a deadlock (Laravel `DB::transaction(..., attempts: 3)`). If it still fails, or a lock wait times out, nothing is saved and the reviewer gets `409` with "Please try again."

**Limitations (accepted):**
- **Imported data:** recency assumes assignment IDs follow assignment time. Assignments inserted out of order (for example a data import) would distort recency. None exist today, and imports are out of scope.
- **Waiting under load:** the `users` row locks make simultaneous approvals for the same office wait for each other, briefly. This is expected at the municipal scale. The lock also briefly delays an Administrator editing one of those accounts.
- **Reads are not locked:** the lock protects decisions, not reads. A dashboard may show a workload that changes a moment later.
- **Database support:** the locks need MySQL InnoDB (8.4 in use [V]). SQLite, used by the automated tests, serializes transactions as a whole, so the PHPUnit tests check the logic and a temporary-MySQL script checks real concurrency (section 15).

### 6.4 Transaction and locking (PROPOSED)

All of the following happens in **one database transaction**, in this order. The order is fixed so that two transactions cannot deadlock.

1. Lock the concern row (`SELECT … FOR UPDATE`, as `ConcernReviewService` does today).
2. Re-check the status and that there is no current assignment; otherwise `409`. Re-check the latest AI suggestion, as today.
3. Save the confirmed category: AI review outcome and internal history.
4. Resolve the office (section 5.2). If there is a flag: write the internal entry, commit, and return `200` with `assignment: null` and the flag reason.
5. Lock the candidates' `users` rows **in ascending `user_id` order** (`FOR UPDATE`). This serializes automatic assignments that could choose the same people, including assignments for other offices, because workload is counted per person.
6. Compute workload and recency; choose the candidate.
7. Insert the assignment (`is_current = 1`, `confirmed_by` = reviewer), set the concern to Assigned, and write the public and internal history.
8. Commit.

**On any failure:** nothing is kept. Deadlocks and lock timeouts follow CR-5 in section 6.3.

**If no candidate exists:** add a `NO_ELIGIBLE_PERSONNEL` flag, as in step 4.

**Database guard:** if M2 is in place (section 12), a second current assignment for the same concern is also refused by the database. The application treats that error as `409`, like the check in step 2.

### 6.5 Manual fallback (scope partly CONFIRMED by Q2, 2026-11-21; the rest PROPOSED for the personnel-assignment branch)

- **Who and when:** Authorized Personnel or Administrators may assign manually when a concern is flagged, or at any time before assignment.
- **What is used:** the existing manual path, with these changes:
  - **Office:** must be the resolved office. If routing is ambiguous, it must be one of the candidate offices; this is a human choice, not an arbitrary one. If routing is missing, manual assignment is refused until an Administrator configures a rule.
  - **Personnel:** any person passing `assignmentProblem()` for that office. This includes Authorized Personnel members of the office, which matters when the office has no Assigned Personnel.
  - **Remarks:** a remark is required, saying why manual assignment was used.
- **The same transaction rules apply,** including steps 1, 2, 7, and 8, and the chosen person's `users` row is locked first (CR-2).

### 6.6 Duplicate prevention

- **Application:** the steps in 6.4 (CONFIRMED requirement).
- **Database:** migration M2. CONFIRMED in principle (D9), subject to a read-only duplicate check on `barangayassist_db`, migration review, temporary-MySQL testing, and separate approval before it is applied to the live database.
- **Implemented (2026-11-21, `feature/assignment-integrity`):**
  - **M2** (`2026_11_21_100001_add_current_assignment_guard_to_assignments`): a **virtual** generated column `current_concern_id` with the unique index `uq_assignments_current_concern` on MySQL, and a partial unique index on SQLite. It is virtual, not stored as first proposed: MySQL 8.4 refuses a stored generated column whose base column has a cascading foreign key (`fk_assignments_concern`, error 1215), which was confirmed on scratch MySQL.
  - **The migration checks for duplicates itself** and refuses, changing nothing, when any concern has more than one current assignment.
  - **Manual assignment** locks the office, personnel, and account rows after the concern row and checks eligibility and the reviewer's permission again under the lock. A duplicate refused by the database is answered with the standard `409`.
  - **History:** through the `Assignment` model, a saved assignment can only be ended (`is_current` from true to false); other changes and deletion are refused.
  - **Verified** on SQLite (PHPUnit) and on a temporary MySQL 8.4.3 database (migration, rollback, and concurrency). Not applied to `barangayassist_db`; applying it needs the duplicate check below and separate approval.
  - **Read-only duplicate check** for `barangayassist_db` (run by the project owner; it changes nothing):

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

---

## 7. Concern status lifecycle

| ID | Rule | Label |
|---|---|---|
| ST-1 | The sequence is Assigned → In Progress → Resolved. | CONFIRMED |
| ST-2 | Only the **current assignee** may change the status. Reviewers and Administrators cannot change the status of a concern assigned to someone else. (An Authorized Personnel account can be the assignee only through manual assignment, section 6.5.) | CONFIRMED (D5) |
| ST-2a | Precise check: the current assignment's personnel record belongs to the user, and the membership and the account are both active (SEC-3). | PROPOSED |
| ST-3 | No skipped steps (Assigned → Resolved is refused) and no backward steps. A refused move returns `409`. | PROPOSED |
| ST-4 | Each change locks the concern row, then the assignee's `users` row (CR-3), and checks the expected current status sent by the client. If the concern changed in the meantime, the answer is `409`. | PROPOSED |
| ST-5 | **Start work** (Assigned → In Progress): remarks are optional and internal. The resident sees the interim public remark "The responsible office has started working on your concern." **[Interim wording]** | PROPOSED |
| ST-6 | **Resolve** (In Progress → Resolved): a resolution remark is required, 10–1,000 characters. One history entry is written with `is_resolution = 1`. | PROPOSED |
| ST-7 | The resolution remark is **visible to the resident** on public tracking (`is_public = 1`). An optional separate internal note stays private (`is_public = 0`, no status change). | CONFIRMED (D6) |
| ST-7a | Both are saved in the same transaction as the status change. The form warns staff that the resolution remark is public and must not contain personal information. | PROPOSED |
| ST-8 | Internal remarks are never shown on public tracking or to roles without access. This reuses `is_public`. | CONFIRMED |
| ST-9 | Resolved is final in this release. **Reopening is out of scope.** | CONFIRMED (D7) |
| ST-9a | If reopening is wanted in a later release: Authorized Personnel only, Resolved → In Progress, required public reason, assignment unchanged, no migration. | PROPOSED (future; not part of this release) |
| ST-10 | The staff concern detail's existing `permissions` object gains `can_start_work` and `can_resolve`, computed from `ConcernPolicy::updateStatus` and the next allowed step. The interface shows only allowed actions. | CONFIRMED (2026-11-17); implemented |
| ST-11 | Endpoint: `POST /api/v1/staff/concerns/{concern}/status` with `{ "status": "in_progress" or "resolved", "expected_status": …, "remarks": …, "internal_note": … }`. `remarks` is the public resolution remark (required to resolve, refused when starting work); `internal_note` is optional and private. A concern reassigned between the permission check and the lock is answered with `403`. | CONFIRMED (2026-11-17); implemented |

**Migrations:** none. All the needed statuses and columns already exist [V].

---

## 8. Dashboard requirements

The existing visibility rules are kept (CONFIRMED). Every new panel uses the same record scope as the concern list.

| ID | Requirement | Who sees it | Label |
|---|---|---|---|
| DS-1 | Real counts for Assigned, In Progress, and Resolved, plus Submitted and For Review. Today the In Progress and Resolved counts are always 0. | All staff, each within their own scope (Assigned Personnel: concerns currently assigned to them) | CONFIRMED |
| DS-2 | A "Needs attention" count: flagged concerns (section 5.4) and confirmed concerns awaiting assignment. | Authorized Personnel and Administrators | PROPOSED |
| DS-3 | **Recent activity:** the latest 20 concern history entries within the user's scope. | All staff, scoped | CONFIRMED (requirement); PROPOSED (fields) |
| DS-4 | **Personnel workload per office:** each office, then each person, with their Assigned and In Progress counts (the section 6.2 definition), and Resolved in the last 30 days. Inactive memberships that still hold current assignments are shown with a warning. | Authorized Personnel and Administrators | CONFIRMED (requirement); PROPOSED (columns) |
| DS-5 | **Authorized Personnel overview:** municipality-wide counts, needs attention, workload, and recent activity. | Authorized Personnel | CONFIRMED |
| DS-6 | **Administrator monitoring:** everything in DS-5 plus configuration health:<br>- routing coverage (OK, missing, or ambiguous per category);<br>- offices with no eligible Assigned Personnel;<br>- the count of legacy barangay rules;<br>- whether the AI provider is configured;<br>- the queue backlog and failed job counts. | Administrators | CONFIRMED (requirement); PROPOSED (contents) |
| DS-7 | Resolved counts: all-time plus the last 30 days. | — | PENDING APPROVAL (D8) |

**DS-3 field limits:**
- The feed shows the reference number, the status change, the time, and the staff member's display name.
- **Remarks are left out of the feed.** Staff open the concern to read them, which keeps exposure low.
- Internal entries appear only for roles that can see them on the concern detail.
- No contact details and no description.

**Requirements for every dashboard query:**
- a bounded number of queries, tested with the CP-05 query-count pattern;
- no contact details;
- served from `GET /api/v1/staff/overview`, extended, plus new `GET /api/v1/staff/overview/activity` and `GET /api/v1/staff/overview/workload`; the workload endpoint is refused with `403` for Assigned Personnel.

**Migrations:** none.

---

## 9. Event Suggestions requirements

### 9.1 Renaming (CONFIRMED; IMPLEMENTED 2026-11-23)

Implemented on `feature/automatic-routing`: frontend text, backend user-facing messages, and documentation now say "event suggestion" and "submitter"; paths, fields, tables, and class names are unchanged. The status labels in 9.2 are **not** changed (D18 is still pending).

**What changes:** every user-facing text: page titles, navigation, buttons, messages, `utils/labels.ts`, and the documentation wording. About 17 frontend files mention "event request" [V].

**What stays unchanged (CONFIRMED):**
- API paths (`/api/v1/event-requests`, `/api/v1/staff/event-requests`);
- JSON field names, the database tables and columns, and the reference prefix `BA-E-`.

The API documentation explains the naming difference.

### 9.2 Status labels

| Stored value | Current label | New label | Label |
|---|---|---|---|
| `submitted` | Submitted | **Pending Review** | PROPOSED |
| `for_review` | For Review | **Under Evaluation** | PROPOSED |
| `for_revision` | For Revision | For Revision (kept) | CONFIRMED |
| `approved` | Approved | **Accepted** | PROPOSED |
| `rejected` | Rejected | **Declined** | PROPOSED |
| `deferred` (new) | — | **Deferred** | CONFIRMED (status; migration M1 approved in principle, D17) |

### 9.3 Deferred behaviour (PROPOSED unless stated)

| ID | Rule |
|---|---|
| EV-1 | **Defer** (staff action): from Pending Review or Under Evaluation to Deferred. It is not final. |
| EV-2 | **Resume** (staff action): from Deferred to Under Evaluation. |
| EV-3 | **Decline** from Deferred is allowed. **Accept from Deferred is refused:** the suggestion must be resumed first, like the existing rule for For Revision. |
| EV-4 | **Internal reason:** required, 10–1,000 characters, stored as an internal note entry (`is_public = 0`) written in the same transaction as the status change. The public entry carries an optional public remark, or the fixed text "Your suggestion has been deferred for later evaluation." **[Interim wording]** No new column is needed. |
| EV-5 | **Target review date:** not required and not stored as a field. Staff may mention a date in the internal reason. A stored date needs migration M4. PENDING APPROVAL (D10). |
| EV-6 | **Duplicate protection (CONFIRMED, D11):** Deferred counts as **open**, so the requester cannot submit the same title and date again while it is deferred. The "awaiting decision" staff filter is **separated** from the duplicate rule: today both use `EventRequest::OPEN_STATUSES` [V]. **Proposed implementation:** two constants, "open for the duplicate rule" (submitted, for_review, for_revision, deferred) and "awaiting decision" (submitted, for_review, for_revision), plus a status filter for Deferred. |
| EV-7 | Requesters cannot update a deferred suggestion. Updates stay limited to For Revision. |
| EV-8 | Public tracking shows "Deferred" with a plain explanation and the public remark, never the internal reason. |
| EV-9 | Everything else is kept unchanged: public tracking, attachments, requester updates, internal notes, decision history, the `409` check for changes made in the meantime, and reviewer anonymity. (CONFIRMED) |

### 9.4 Required fields

- **Today [V]:** the date, start time, and venue are required in the request validation, and their database columns are `NOT NULL`.
- **Recommended default:** keep them required until the LGU says otherwise.
- **If they become optional:** that needs migration M5, plus changes to the duplicate rule (which uses the date), the date-range filters, the same-date view, and sorting.
- **Decision needed:** PENDING APPROVAL, LGU (D13).

---

## 10. AI integration and privacy requirements

### 10.1 Existing contract [V]

`App\Services\Ai\Contracts\ConcernClassifier` defines four methods:
- `isAvailable()`;
- `provider()`;
- `model()`;
- `classify(ClassificationInput): ClassificationResult`, which throws `TransientClassifierException` when a retry may succeed.

**Current configuration:**
- **Settings:** `AI_PROVIDER`, `AI_API_KEY`, `AI_MODEL`, `AI_BASE_URL`, `AI_TIMEOUT_SECONDS` (20), `AI_MAX_ATTEMPTS` (2), `AI_MAX_INPUT_CHARS` (5,000), and `AI_LOW_CERTAINTY_THRESHOLD` (0.6).
- **Job retries:** `ClassifyConcern` uses `backoff [15, 60]`, with a job timeout equal to the provider timeout plus 15 seconds.

### 10.2 Provider adapter (PROPOSED; activation PENDING APPROVAL, D14 and D15)

| ID | Requirement |
|---|---|
| AI-1 | **One adapter class** implements `ConcernClassifier` for the provider the project owner chooses. The choice is not made in this document. The adapter is bound in `AppServiceProvider` only when the configuration is complete. |
| AI-2 | **Double lock.** `isAvailable()` is true only when (a) provider, key, and model are set **and** (b) a new explicit switch `AI_EXTERNAL_CALLS_ENABLED=true` is set. The switch defaults to `false` and is documented in `.env.example`. Otherwise `UnconfiguredClassifier` stays in effect. |
| AI-3 | **Reuse the existing safeguards.** The input comes only from `ClassificationInput`, which already holds the sanitized description and the active categories. The output passes through `ClassifierResponseValidator`. Invalid output is recorded as `invalid`, and the concern still goes to human review. |
| AI-4 | **Timeouts.** A connection timeout plus the total `AI_TIMEOUT_SECONDS`. |
| AI-5 | **Transient failures** throw `TransientClassifierException`, so the job retries up to `AI_MAX_ATTEMPTS` with the existing backoff: connection errors, HTTP 408, 429 (respecting `Retry-After` up to the backoff limit), and 5xx. **Other 4xx answers fail at once** (`failed`, with a reason code). |
| AI-6 | **No logging of content.** The description, prompt, and response body are never logged, only status codes and timings. The API key is never logged or returned. |
| AI-7 | **Cost limits:** maximum input characters (exists); a maximum output size in the request; a daily call limit (new `AI_DAILY_CALL_LIMIT`, counted in the cache). When the limit is reached, the result is `failed: limit_reached` and the concern goes to human review. |
| AI-8 | **Queue monitoring:**<br>- a supervised worker (a Windows service or Task Scheduler on Laragon; Supervisor or systemd on Linux) running `php artisan queue:work --tries` from the configuration;<br>- `queue:failed` checked daily;<br>- the dashboard (DS-6) shows the backlog and failed jobs;<br>- a failure never blocks a submission (existing behaviour). |
| AI-9 | **Tests use faked HTTP responses only.** No test or script contacts the provider. |

### 10.3 Privacy safeguards (CONFIRMED that they are needed; content PENDING the DPO)

- **No external call until approved.** No resident data is sent to an external provider until the project owner **and** the LGU's DPO approve it in writing. Approval is recorded in `DEVELOPMENT_NOTES.md`. (CONFIRMED)
- **Names and addresses can still be sent.** `DescriptionSanitizer` removes phone numbers and email addresses only. Descriptions can still contain names, addresses, health details, or allegations about third parties. A Privacy Impact Assessment under RA 10173 must decide whether this is acceptable. Further masking is possible but cannot be complete.
- **Provider terms to check:**
  - a data processing agreement;
  - no use of submitted data for training;
  - the retention period, ideally zero retention;
  - the processing location and cross-border transfer;
  - breach notification.
- **Tell residents.** The submission page states that the description may be processed by an automated service.
  - **Recommended:** add a privacy notice line. The wording needs DPO approval.
- **Data minimisation:** only the description and the category names are sent. No reference number, barangay, location, contact details, or photo.

---

## 11. Security and authorization requirements

| ID | Requirement | Label |
|---|---|---|
| SEC-1 | **Deactivated accounts** are refused on every staff route by the existing `active` middleware. | CONFIRMED (existing [V]) |
| SEC-2 | Deactivated accounts and memberships are never candidates for automatic assignment (6.1) or manual assignment (existing check). | CONFIRMED |
| SEC-3 | **Inactive membership:** Assigned Personnel can view a concern, download its photo, or change its status only through an **active** personnel membership. This closes gap 1 in section 2. Concerns held through an inactive membership appear under "Needs reassignment" for Authorized Personnel (DS-4). Reassignment itself is out of scope for this release (CONFIRMED, D12), so these concerns cannot be moved in the system yet; see D20. | PROPOSED |
| SEC-4 | **Current-assignee authorization:** only the current assignee changes the status (CONFIRMED, D5). Checked by a new `ConcernPolicy::updateStatus` and re-checked under the row lock. Former assignees get `403`, using the CP-07 test pattern. | CONFIRMED (rule); PROPOSED (method) |
| SEC-5 | **No duplicate current assignments:** application locking (6.4), plus the database guard M2. | CONFIRMED (requirement and M2 in principle, D9). Implemented and verified on SQLite and scratch MySQL (2026-11-21); applying M2 to `barangayassist_db` still needs the duplicate check and separate approval |
| SEC-6 | **Concurrent approvals:** two reviewers confirming the same concern produce exactly one assignment; the second gets `409`. Concurrent approvals of different concerns never overload one person because of a race. | CONFIRMED (requirement); PROPOSED (method) |
| SEC-7 | **Configuration audit trail:** every create, update, activate, or deactivate of routing rules, offices, personnel memberships, and staff accounts records who, when, which record, and the changed fields (old and new values, never passwords). | CONFIRMED (D16): an audit log **table**, migration M3, approved in principle. Exact columns PROPOSED in section 12. |
| SEC-8 | **Private files:** concern photos and event documents stay on the private disk. Downloads stay policy-checked (`downloadAttachment` follows `view`, so SEC-3 applies to photos too). Deferred does not change document access. | CONFIRMED (existing [V]) |
| SEC-9 | **Internal and public visibility:** public tracking shows only `is_public = 1` entries. The activity feed (DS-3) follows the concern-detail visibility. Internal reasons for flags and deferrals are always `is_public = 0`. Workload data is never sent to Assigned Personnel. | CONFIRMED |
| SEC-10 | **Transaction boundaries,** each in one transaction:<br>- confirm, route, and assign (6.4);<br>- status change with its history (ST-4);<br>- defer or resume with the status, public entry, and internal reason (EV-4);<br>- configuration change with its audit record (SEC-7).<br><br>No external call (AI) ever happens inside a database transaction. | PROPOSED |
| SEC-11 | **Unchanged controls:** the response contract, rate limits, CSRF, list field allow-lists, and the `/api` alias deprecation stay unchanged. New list endpoints get allow-listed fields and an exact-fields test, following CP-07 L5. | CONFIRMED |

---

## 12. Database migration inventory

**No migration below has been written or run.** M1, M2, and M3 are approved **in principle** (D17, D9, D16). That approval covers writing and testing them, not applying them. Each migration still needs:
- review of the migration code at its checkpoint;
- a rehearsal on a temporary MySQL database;
- a backup of `barangayassist_db` and baseline row counts before it is applied there;
- separate approval to apply it to the live database.

All of them follow the Phase 7 pattern of the `2026_11_05_100001` migration: safe to re-run, with a rollback that refuses to run while it would lose data (M1, M3). M2 adds no data, so its rollback simply removes the guard. Where MySQL and SQLite differ (M2), the migration branches on the database driver, and both branches are tested.

| ID | Purpose | Change | Rollback | Data risk | Tests | Label |
|---|---|---|---|---|---|---|
| **M1** | Deferred status | Append `deferred` to the `event_requests.status` enum and to `event_request_history.previous_status` and `.new_status`. Append the decisions `deferred` and `resumed` to `event_request_history.decision`. | Refused while any row uses a new value; otherwise restore the previous enums. | Low. Values are **appended at the end**, which MySQL 8.4 applies as a metadata-only change; inserting them in the middle would rewrite the table. Sorting uses CASE expressions, so enum order does not matter [V]. | SQLite feature tests; temporary-MySQL script for up, down, the refused rollback, and re-run; existing event tests unchanged. | CONFIRMED in principle (D17); live application needs separate approval |
| **M2** | One current assignment per concern | **MySQL:** a **virtual** generated column `current_concern_id = IF(is_current = 1, concern_id, NULL)` with the unique index `uq_assignments_current_concern`. (A stored column is refused by MySQL because `fk_assignments_concern` cascades.) **SQLite (tests):** a partial unique index `WHERE is_current = 1`. Implemented as `2026_11_21_100001_add_current_assignment_guard_to_assignments`. | Drop the index and column; rows are never changed. Verified to restore the exact earlier schema on MySQL. | Medium. **The migration refuses, changing nothing, if duplicates already exist,** and lists the concern IDs; cleanup of any duplicates is a separate approval. A virtual column adds no stored data. | Read-only duplicate check first; insert-duplicate test (expects a database error); concurrency script on temporary MySQL; the whole review suite. | CONFIRMED in principle (D9), subject to the duplicate check and review; live application needs separate approval |
| **M3** | Configuration audit trail | New table `configuration_audit_log` (`audit_id`, `actor_user_id`, `entity`, `entity_id`, `action`, `changes` JSON, `created_at`). | Refused while rows exist (audit data must not be lost silently); otherwise drop the table. | Low; the table is only added to. | Every admin write produces one record; no password or secret in `changes`. | CONFIRMED in principle (D16); columns PROPOSED; live application needs separate approval |
| **M4** | Deferred target review date | `event_requests.review_after DATE NULL` | Refused while values exist; otherwise drop the column. | Low | Validation, display | PENDING APPROVAL (D10); **not recommended** |
| **M5** | Optional date, time, or venue for suggestions | Make `proposed_date`, `proposed_start_time`, and `proposed_venue` nullable. | Refused while NULLs exist. | Medium: affects duplicate checks, filters, and sorting. | Broad event-suite changes | PENDING APPROVAL, LGU (D13); **not recommended now** |
| **M6** | Routing flag column | `concerns.routing_flag` | — | — | — | **Not proposed** (section 5.4 derives the flag) |
| — | Rotation state | — | — | — | — | **Not proposed** (section 6.3) |

**Features that need no migration:** the status lifecycle, routing, automatic assignment, dashboards, the Event Suggestions wording, and the AI adapter.

---

## 13. Feature branch plan

The project owner creates every branch from the latest `main`, and switches, stages, commits, pushes, and merges. Each branch is one checkpoint. The next branch starts only after the previous one is reviewed, committed, and merged.

| Order | Branch | Depends on | Confirmed decisions it uses | Still blocked by |
|---|---|---|---|---|
| 0 | `docs/requirements-specification` (this document) | — | — | Project-owner review of this document |
| 1 | `feature/concern-status-lifecycle` | 0 | D5, D6, D7 | D19 for final wording (interim text can be used) |
| 2 | `feature/assignment-integrity` | 1 | D9, D12 | Read-only duplicate check before M2 is applied to `barangayassist_db` (section 6.6). SEC-3 stays out until approved. |
| 3 | `feature/automatic-routing` | 2 | Routing decisions (section 5) | D2, D3 |
| 4 | `feature/personnel-assignment` | 3 | — | D4 |
| 5 | `feature/dashboard-workload` | 1, 4 | D12 ("Needs reassignment" list) | D8 |
| 6 | `feature/event-suggestions` | 0 | — | D18 |
| 7 | `feature/event-deferred-status` | 6 | D11, D17 | D10 |
| 8 | `feature/configuration-audit-trail` | 3 | D16 | — |
| 9 | `feature/ai-provider-integration` | — | — | D14, D15 (code may be built and tested with external calls disabled; activation only after approval) |

Every migration commit (branches 2, 7, 8) also needs the separate approval described in section 12 before the migration is applied to `barangayassist_db`.

---

## 14. Meaningful commit breakdown

Each line is a self-contained change with its tests passing. There are no empty, formatting-only, or split-for-count commits.

**0. `docs/requirements-specification` (1 commit)**
1. Add the requirements and implementation specification for Phase 8.

**1. `feature/concern-status-lifecycle` (7, as approved on 2026-11-17)**
1. Add the concern status transition service with row locking.
2. Add the update-status policy and request validation for the current assignee.
3. Add the staff status endpoint and status permissions in the concern detail.
4. Add in-progress and resolved states to the concern factory.
5. Add Start work and Mark as resolved actions to the staff concern page.
6. Add concern status lifecycle tests and HTTP script steps.
7. Document the concern status lifecycle.

**2. `feature/assignment-integrity` (6, revised 2026-11-21; SEC-3 was moved out of this branch because it is still PROPOSED)**
1. Add the one-current-assignment database guard (migration M2).
2. Lock and re-check the assignment parties, and answer database duplicates with 409.
3. Keep assignment history immutable in the model.
4. Add assignment integrity tests.
5. Add the scratch-MySQL assignment integrity script.
6. Document assignment integrity.

**3. `feature/automatic-routing` (7, revised 2026-11-22)**
1. Add the municipal routing resolver and use it for AI suggestions and the administrator preview.
2. Route confirmed categories and restrict assignment to the routed office.
3. Restrict routing rules to municipal offices and one active rule per category, and lock legacy rules.
4. Hide the routed office from residents until assignment.
5. Show the routed office and routing problems in the review and administration pages.
6. Add automatic routing tests and update the verification scripts.
7. Document automatic routing and add the read-only routing audit.

**4. `feature/personnel-assignment` (6)**
1. Add the per-person workload query.
2. Add the least-recently-assigned tie-break with ordered candidate locking (CR-1 to CR-5).
3. Add the automatic assignment service.
4. Integrate "Confirm and assign automatically" into review, with the manual fallback rules.
5. Update the review form for automatic assignment and flag messages.
6. Add assignment tests (equal and unequal workload, rotation order, ineligible users, races) and documentation.

**5. `feature/dashboard-workload` (5)**
1. Return real status counts and the needs-attention count in the staff overview.
2. Add the scoped recent activity endpoint.
3. Add the personnel workload endpoint for Authorized Personnel and Administrators.
4. Add the activity, workload, and configuration health panels to the dashboard.
5. Add dashboard scope, field, and query-count tests, and documentation.

**6. `feature/event-suggestions` (4)**
1. Rename the event request labels and status names to Event Suggestions wording.
2. Update the public submission and tracking pages.
3. Update the staff list, detail, and decision pages.
4. Update the user-facing documentation and explain the unchanged API names.

**7. `feature/event-deferred-status` (6)**
1. Add the Deferred status migration with a guarded rollback.
2. Add the defer and resume transitions with an internal reason.
3. Separate the open-status and awaiting-decision rules for Deferred.
4. Add the Defer and Resume actions and the Deferred filter to the staff pages.
5. Show Deferred on public tracking.
6. Add Deferred tests, the temporary-MySQL migration script, and documentation.

**8. `feature/configuration-audit-trail` (3)**
1. Add the configuration audit log migration and model.
2. Record audit entries for administrative configuration changes.
3. Add audit trail tests and documentation.

**9. `feature/ai-provider-integration` (5)**
1. Add the provider adapter behind the external-calls switch.
2. Add timeout, retry, and permanent-failure handling.
3. Add the daily call limit.
4. Add queue backlog and failed-job monitoring to the administrator dashboard.
5. Add adapter tests with faked responses, and the privacy and deployment documentation.

**Totals:**
- 50 work commits, or 45 without the AI branch (which waits for D14 and D15).
- Plus one merge commit per branch: 10, or 9 without the AI branch.
- Starting from 27, `main` reaches **about 87 commits** with everything included (27 + 50 + 10), and **about 81** without the AI branch (27 + 45 + 9). Both exceed the 50-commit target with real work only.

---

## 15. Regression and security testing strategy

**On every branch, before handover:**
- `php artisan test`: the full suite, which must stay green;
- Pint;
- TypeScript, oxlint, and the frontend build;
- the four HTTP scripts;
- route parity between `/api/v1` and the alias;
- documentation consistency checks;
- the CP-05 query-count tests extended to every new list, feed, and workload query;
- the exact-fields tests (CP-07 L5) for new list resources.

**New tests by area:**

| Area | Tests |
|---|---|
| Status lifecycle | Every allowed and refused transition; skipped and backward moves give `409`; a stale `expected_status` gives `409`; current assignee only; former assignee, inactive membership, inactive account, Authorized Personnel and Administrators who are not the assignee (D5) get `403`; resolution remarks are required, `is_resolution = 1`, and shown on public tracking (D6); the optional internal note never appears on public tracking; no transition out of Resolved (D7) |
| Routing | Barangay-specific create and update give `422`; a second active municipality-wide rule gives `422`; legacy rules are ignored but listed; missing and ambiguous cases are flagged with an internal entry; an inactive or barangay office is not usable |
| Assignment | Lowest workload wins; ties go to the oldest latest assignment ID, then the lowest user ID; a manual or other-office assignment moves a person to the back; Resolved and non-current assignments are excluded; Authorized Personnel are never chosen automatically; inactive users and memberships are excluded; `confirmed_by` = reviewer; no candidates → flag; manual fallback rules |
| Concurrency | PHPUnit tests for second-approval `409`; a temporary-MySQL script running parallel approvals for the same concern (exactly one assignment) and for different concerns sharing candidates (no person chosen twice from the same workload reading, per CR-1 to CR-3); M2 rejects a direct duplicate insert |
| Dashboard | Each role's scope; no internal entries for roles that cannot see them; workload refused for Assigned Personnel; no contact fields; bounded query counts |
| Event Suggestions | Labels; Deferred transitions; reason stored internally and never public; duplicate rule while Deferred; awaiting-decision filter; Accept from Deferred refused; all 99 existing event tests still pass |
| Migrations | Temporary-MySQL up, down, refused rollback (M1, M3), and re-run for M1, M2, and M3; duplicate pre-check for M2 |
| AI | Faked HTTP responses for success, invalid output, timeout, 429 and 5xx (retried), 4xx (not retried), and the daily limit; switch off → `not_configured`; no description in the logs |

**Mutation checks:** each new rule is broken on purpose in a scratch copy, and a test must fail. Files are restored byte-for-byte.

**Browser checks:** the Phase 6 and Phase 7 isolated-stack checks are extended to the new staff actions, the dashboard panels, and the Event Suggestions wording.

---

## 16. Deployment and rollback considerations

**Deployment:**
- **One branch at a time.** Each merged branch can be deployed on its own.
- **Code-only branches** (1, 3, 4, 5, 6) roll back by reverting the merge commit; no data cleanup is needed.
- **Activation order matters.** Automatic assignment needs:
  - one municipality-wide rule per category;
  - at least one eligible Assigned Personnel account per destination office.

  **Recommended:** a configuration switch `AUTO_ASSIGNMENT_ENABLED`, default `false`, turned on once the coverage page shows every category as OK. This allows a rollback without a code change: manual assignment still works. PENDING APPROVAL (D22).
- **Before blocking barangay rules,** run a read-only listing of existing barangay-specific rules for the project owner's review (RT-4). Nothing is deleted.
- **Migrations (M1, M2, M3), approved in principle only:**
  1. For M2 only: run the read-only duplicate check on `barangayassist_db` and report the result. Any duplicate cleanup needs its own approval.
  2. Rehearse on a temporary MySQL database.
  3. Back up into `database-backups/`.
  4. Take baseline row counts.
  5. Apply to `barangayassist_db` only with separate approval.
  6. Compare row counts afterwards.

  Rollbacks follow section 12.
- **AI provider:** deployed switched off. Turning it on needs the D14 and D15 approvals, a supervised queue worker, and the daily limit set. Switching it off again (`AI_EXTERNAL_CALLS_ENABLED=false`) takes effect at once and safely, because concerns still go to human review.
- **Production prerequisites from `SECURITY.md` still apply:** HTTPS with `SESSION_SECURE_COOKIE=true`, trusted proxies, and security headers.

---

## 17. Outstanding LGU and project-owner decisions

### 17.1 Confirmed by the project owner (2026-11-17)

| ID | Decision | Where it applies |
|---|---|---|
| D5 | Only the current assignee can change a concern's status. | ST-2, SEC-4 |
| D6 | Resolution remarks are visible to residents; optional internal notes stay private. | ST-7 |
| D7 | Reopening resolved concerns is out of scope for this release. | ST-9, section 1 |
| D9 | A database-level unique guard for current assignments (M2) is approved, subject to a read-only duplicate check and migration review. | 6.6, SEC-5, section 12 |
| D11 | Deferred counts as open for duplicate protection; the "awaiting decision" staff filter is separated. | EV-6 |
| D12 | Reassignment is out of scope for this release. | SEC-3, section 1 |
| D16 | A configuration audit log table (M3) is approved. | SEC-7, section 12 |
| D17 | The Deferred migration (M1) is approved, subject to temporary-MySQL testing and explicit approval before it is applied to the live database. | 9.2, section 12 |

**Confirmed on 2026-11-21 for automatic routing (Q1 to Q9):**

| ID | Decision | Where it applies |
|---|---|---|
| Q1 | The routed office is stored in `concerns.office_id` when the category is confirmed; the concern stays For Review; no assignment is created; residents see the office only once the concern is Assigned or later. | 4, 5.2, SEC-9 |
| Q2 (D4, for this release) | Manual assignment only to the routed office; no other office can be chosen; missing or ambiguous routing blocks assignment until an administrator fixes it. When confirm and assign are sent together, the confirmation and the routing problem are kept and only the assignment is refused (2026-11-22). | 6.5 |
| Q3 (D2) | Only municipal offices are routing destinations. | RT-7 |
| Q4 (RT-6) | At most one active municipality-wide rule per category. | RT-6 |
| Q5 (RT-5) | Legacy barangay-specific rules are kept, never used, never reactivated, and can be deactivated or annotated. | RT-4, RT-5 |
| Q6 (D3) | A rule's default personnel is only a suggestion. | RT-9 |
| Q7 | Routing problems are internal history entries (`ROUTING_MISSING`, `ROUTING_AMBIGUOUS`), not repeated when nothing changed. | 5.4 |
| Q8 | The admin preview keeps accepting `barangay_id` but ignores it. | 5.3 |
| Q9 | A read-only SQL audit of `barangayassist_db` is prepared for the project owner (`backend/tests/Manual/mysql/routing-audit.sql`). | 16 |

**Conditions that still apply to D9, D16, and D17:** each migration is reviewed at its checkpoint and tested on a temporary MySQL database, and it is applied to `barangayassist_db` only after a separate explicit approval (section 12).

### 17.2 Still pending approval

Each has a recommended default. **None of these is confirmed** until the project owner, or the named party (**LGU** or **DPO**), explicitly confirms it.

| ID | Decision | Recommended default | Consequence of the default |
|---|---|---|---|
| D1 | Verify the 36 barangays, the 5 categories, and the provisional office names (**LGU**) | Build with Administrator-entered office names | Nothing is invented; offices are named through the admin pages |
| D4 | Manual fallback scope | Resolved office only (or one of the ambiguous candidates); any person eligible under the existing check, including Authorized Personnel; required reason; refused when routing is missing | Missing routing must be fixed by an Administrator before assignment |
| D8 | Resolved count period | All-time plus the last 30 days | — |
| D10 | Target review date for Deferred (M4) | Not stored | No migration; the date may be written in the internal reason |
| D13 | Should suggestions still require date, time, and venue? (**LGU**) | Keep them required | No migration (M5 not needed) |
| D14 | AI provider choice and the project owner's approval of external calls | Build the adapter switched off | No resident data leaves the system |
| D15 | DPO approval, Privacy Impact Assessment, and privacy notice (**DPO**) | Required before activation | AI stays `not_configured` until it is approved |
| D18 | Final Event Suggestions status labels (section 9.2) | Approve as listed | Wording only; the stored values do not change |
| D19 | Public wording for In Progress, Resolved, and Deferred (**LGU**) | Use the interim text marked **[Interim]** | Can be changed later without a migration |
| D20 | Concerns whose assignee's membership or account is deactivated, given D5 (only the assignee changes status) and D12 (no reassignment) | Show them under "Needs reassignment" (DS-4); the office handles them outside the system until reassignment is built in a later release | Such concerns stay Assigned or In Progress in the system and keep counting in that person's workload; residents see no progress |
| D21 | Equal-workload tie-break: least recently assigned by latest assignment ID, then user ID, with locking rules CR-1 to CR-5 (section 6.3); no persistent rotation state | Approve | Deterministic and fair over time without a migration; exact alternation is not guaranteed |
| D22 | `AUTO_ASSIGNMENT_ENABLED` switch, default off until routing coverage is complete (section 16) | Approve | Automatic assignment can be turned off without a code change |
