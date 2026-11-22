# Workflows

The workflows below are those **implemented** in the current code. Where the research document describes something not built yet, it is marked **Not implemented**.

Values and wording marked **[Interim]** are placeholders pending confirmation by the LGU and its Data Protection Officer. They are not official LGU policy.

---

## 1. Citizen concerns

### 1.1 Submission (public, no account)
1. The resident enters:
   - **required:** name, Philippine mobile number, barangay (active barangays only), specific location, description (15–5,000 characters);
   - **optional:** email, one photo (JPG, PNG, or WebP, up to 5 MB and 6,000 px; re-saved without hidden data).
2. The concern, its first history entry, and the photo are saved in one transaction.
3. The resident receives a reference number `BA-C-YYYY-XXXXXXXX` (8 random characters).
4. One AI analysis job is queued after the save commits; the resident never waits for it.

### 1.2 AI-assisted analysis (advisory only)
- **When:** a queue worker runs the job.
- **What the classifier receives:** only the description, with phone numbers and email addresses removed, plus the list of active categories.
- **Provider:** Claude (Anthropic), used only when `AI_PROVIDER=anthropic`, `AI_API_KEY`, and `AI_EXTERNAL_CALLS_ENABLED=true` are set. External calls are **off by default**; then every analysis is recorded as **failed / not configured** and staff classify manually. Real resident data needs DPO approval (D15); before that, only synthetic defense testing.
- **If Claude fails:** timeouts, connection errors, 429 and 5xx are retried once by the queue; other errors, refusals and unusable answers are recorded at once. The concern still moves to For Review and is classified manually.
- **If a category is suggested:** the suggested office and default personnel come from the municipal routing resolver, for staff information only; with no single route, no destination is suggested. **The suggestion never routes the concern.**
- **The record:** each final outcome is stored once and never edited.
- **Status change:** a Submitted concern moves to **For Review**, with the public remark "Your concern is now under review." **[Interim wording]**

### 1.3 Human review (Administrator or Authorized Personnel)
- **When allowed:** while the concern is Submitted or For Review, before it is assigned. Manual review works with or without an AI result.
- **Automatic routing:** confirming a category routes the concern to the one municipal office configured for that category (for every barangay). Staff see "Routed to: …"; the concern stays For Review and no one is assigned yet. The office cannot be chosen by hand.
- **Missing or ambiguous routing:** no rule, or more than one active rule, for the category. The concern stays For Review with no office, an internal `ROUTING_MISSING` or `ROUTING_AMBIGUOUS` entry is recorded once, and assignment is blocked until an Administrator fixes the routing rules.
- **Category only:** the reviewer confirms a category. The concern stays (or becomes) For Review and the classification can be revised (and re-routed) until assignment.
- **Category and personnel:** also creates the **initial assignment**, to personnel of the routed office. The concern becomes **Assigned**, with the public remark "Your concern has been assigned to the responsible office." **[Interim wording]** If routing is missing or ambiguous at that moment, the category is still saved and the problem recorded, but no one is assigned (`422`).
- **Personnel rules:** the personnel must belong to the routed office and meet the eligibility rules in `ROLES_AND_PERMISSIONS.md`. A routing rule changed while the assignment runs is refused with `409`.
- **Remarks:** required when the decision differs from a usable AI suggestion.
- **The record:** each decision adds an internal history entry, and the AI row records who reviewed it and whether the decision matched.
- **Changed in the meantime:** if the AI suggestion changed, or the concern was already assigned, the review is refused with `409`.
- **Assignment integrity:**
  - A concern has at most one current assignment, enforced under the concern lock and by the database (migration M2). A duplicate is refused with `409`, and nothing is saved.
  - The chosen personnel, their account and office, and the reviewer's own account are checked again at the moment of assignment, so a deactivation made meanwhile is respected.
  - Earlier assignments are kept as history.

### 1.4 After assignment: status updates (Phase 8)
- **Who:** only the **current assignee** (decision D5), through an active office membership and an active account. Administrators and Authorized Personnel who are not the assignee cannot change the status.
- **Steps:** Assigned → **In Progress** (Start work) → **Resolved** (Mark as resolved), one step at a time. Skipped or backward steps are refused with `409`.
- **Start work:** the resident sees the public remark "The responsible office has started working on your concern." **[Interim wording]**
- **Resolve:** a resolution remark (10–1,000 characters) is required and **is shown to the resident** (D6). The entry is marked as the resolution.
- **Internal note:** optional with either step, visible to staff only, never on public tracking.
- **Final:** a resolved concern cannot be changed. Reopening is out of scope for this release (D7).
- **Changed in the meantime:** the update carries the status the user saw. If the concern changed, it is refused with `409` and the user reloads.
- **Staff page:** the assignee sees a "Progress" section with the next allowed action and a confirmation dialog.

**Still not implemented:**
- reassignment (out of scope for this release, decision D12);
- reports.

**Planned (not implemented):** `REQUIREMENTS_SPECIFICATION.md` specifies the rest of the next stage, including:
- routing by municipality-wide rules only, without deleting existing barangay-specific rules (confirmed);
- automatic assignment, dashboards, Event Suggestions, and the Deferred status. Items marked PROPOSED or PENDING APPROVAL in that document are not decided yet. Until they are built, this document describes the current behaviour.

### 1.5 Tracking (public)
- **How:** the reference number plus the mobile number used.
- **Shown:** status, barangay, location, description, the confirmed category (once confirmed), the office (only once the concern is Assigned or later), and the public history. Internal routing entries are never shown.
- **Never shown:** contact details, staff names, internal remarks, or AI data.

---

## 2. Barangay event suggestions

> **Terminology:** the feature is called **Event Suggestions** in everything users see. The code, API paths (`/api/v1/event-requests`, `/api/v1/staff/event-requests`), JSON fields, tables, and the `BA-E-` reference prefix keep the original `event_request` names for compatibility (REQUIREMENTS_SPECIFICATION.md 9.1). "Event request" in this document means an event suggestion.


**AI is not used.** Every decision is made and recorded by authorized personnel.

### 2.1 Submission (public, no account)

| Field | Rule |
|---|---|
| Barangay | An active barangay |
| Organizer or requesting group | 2–150 characters |
| Mobile number | A valid Philippine mobile number (used to track the request) |
| Email | Optional |
| Event title | 5–200 characters |
| Event type | One of the configured types; "Other" requires a 3–80 character description, stored as `Other: …` **[Interim list]** |
| Purpose and justification | 20–5,000 characters |
| Proposed date | At least 3 days and at most 365 days from today, Philippine time **[Interim]** |
| Start time, end time | `HH:MM`; the end time is optional and must be later than the start |
| Proposed venue | 3–255 characters |
| Expected participants | Whole number, 1–100,000 **[Interim]** |
| Supporting documents | Optional, up to 3 files: JPG, PNG, WebP (re-saved) or PDF (refused if it contains scripts, actions, or embedded files), 5 MB each |

**Interim event types:** Community assembly or meeting · Sports or recreational activity · Cultural, religious, or festival activity · Clean-up or environmental activity · Health, education, or outreach activity · Fundraising or livelihood activity · Other.

**What happens on submission:**
- The request, its first history entry, and its documents are saved together. If any part fails, nothing is kept, including stored files.
- The requester receives `BA-E-YYYY-XXXXXXXX`.
- **Submitting does not approve the request,** reserve a venue, or guarantee resources.

**Duplicates:** a request is refused when an open request (Submitted, For Review, or For Revision) already has the same mobile number, date, and title (ignoring case and surrounding spaces). Identical requests sent at the same moment wait for each other through a short database lock, so only one is created.

### 2.2 Status transitions

| Action | Who | From | To | Remarks |
|---|---|---|---|---|
| Submit | Requester | — | Submitted | System text |
| Start review | Staff | Submitted | For Review | Optional |
| Request more information | Staff | Submitted, For Review | For Revision | **Required**, 10–1,000 characters |
| Request revision | Staff | Submitted, For Review | For Revision | **Required**, 10–1,000 characters |
| Update the request | Requester | For Revision | For Review | **Required** response; a change summary is recorded |
| Approve | Staff | Submitted, For Review | **Approved** (final) | Optional conditions |
| Reject | Staff | Submitted, For Review, For Revision | **Rejected** (final) | **Required** reason |
| Internal note | Staff | any status | unchanged | Required; **never shown to the requester** |

- **Refused actions:** anything not in this table returns `409`. Approved and Rejected cannot be changed. Approving directly from For Revision is not allowed.
- **Changed in the meantime:** each staff decision carries the newest history entry the reviewer saw. If the request changed in the meantime, the decision is refused with `409` and the reviewer reloads.
- **Reviewer identity:** every decision records the reviewer. The requester sees the decision and its remarks, but **not the reviewer's name**.

### 2.3 Requester update (For Revision)
- **Verification:** reference number plus mobile number, as for tracking.
- **What can change:**
  - title, type, purpose, date, times, venue, expected participants;
  - email (a blank field keeps the stored email);
  - documents can be added, up to 3 in total.
- **What cannot change:** barangay, organizer, and mobile number.
- **Rules:** the date limits apply only if the date changes. The duplicate rule applies if the title or date changes.
- **The record:** a public "Updated by the submitter" entry with the response and a change summary. Purpose and email are recorded only as "updated", not their content.

### 2.4 Staff review (Administrator or Authorized Personnel)
- **List:** filters for status, "awaiting decision", barangay, reference or title search, and date range.
- **Detail:** organizer contact details, documents, the full history (each entry marked "Visible to requester" or "Internal"), and other requests on the same date. The same-date list is **for information only and never decides a request**.
- **Documents:** images open in a new tab; PDFs are always downloaded.
- **Not implemented:** email or SMS notifications. Requesters check the tracking page.

### 2.5 Tracking (public)
- **Shown:** status with a plain explanation, request details, document names (no download links), the revision request when For Revision, and the public timeline of decisions and remarks.
- **Never shown:** contact details, reviewer identities, internal notes, internal IDs, or file paths.

---

## 3. Administrative configuration (Administrator)
- **Barangays and concern categories:** add, rename, activate, or deactivate.
- **Offices:** municipal or barangay level.
- **Staff accounts:** Authorized and Assigned Personnel only.
- **Personnel:** link an active staff account to an active office.
- **Routing destinations:** a category to one **municipal** office for every barangay, optionally with suggested default personnel; one active rule per category. Includes a routing summary (routed, no route, ambiguous), a preview, and a "Review needed" list of legacy barangay-specific rules, which can only be deactivated or annotated.

**No delete endpoints:** records are deactivated so historical submissions stay valid. **No real offices, personnel, or routing rules are seeded**; the LGU must provide them. The 36 barangays and 5 categories in the seed must be verified by the LGU.
