# Roles and Permissions

This document describes the access rules **as implemented**.

The roles come from the research document. Which LGU and barangay personnel receive which role is **for the LGU to decide**; no real accounts, offices, or personnel are seeded.

## Roles

| Role key | Name shown | Who it is for |
|---|---|---|
| *(none)* | Resident or organizer | Members of the public. **No account is needed:** they submit and track with a reference number and the mobile number they gave. |
| `administrator` | LGU Administrator | Manages configuration and staff accounts, and has every staff permission |
| `authorized_personnel` | Authorized Personnel | Reviews concerns (classification and initial assignment) and event requests, municipality-wide |
| `assigned_personnel` | Assigned Personnel | Sees only the concerns currently assigned to them |
| `resident` | Resident | Reserved for optional resident accounts. **Not used:** such an account cannot sign in to the staff workspace (`403`). |

## What each role can do

**✓** allowed, **—** refused (`401` signed out, `403` signed in without permission).

| Capability | Public | Administrator | Authorized Personnel | Assigned Personnel |
|---|---|---|---|---|
| Submit and track a concern | ✓ | ✓ | ✓ | ✓ |
| Submit, track, and update (when For Revision) an event request | ✓ | ✓ | ✓ | ✓ |
| Staff dashboard | — | ✓ (all counts, configuration readiness, AI service status) | ✓ (all concern and event request counts) | ✓ (only their assigned concerns) |
| View the concern list and details | — | ✓ all | ✓ all | ✓ only concerns currently assigned to them |
| Download concern photos | — | ✓ | ✓ | ✓ only for their assigned concerns |
| See the resident's name, mobile number, and email on a concern | — | ✓ | ✓ | ✓ only for concerns currently assigned to them (**pending LGU/DPO confirmation**, see below) |
| See the AI suggestion on a concern | — | ✓ (with provider and unavailable reason) | ✓ (same) | ✓ read-only, without provider or reason |
| Confirm a classification and make the initial assignment | — | ✓ | ✓ | — |
| Request another AI analysis | — | ✓ | ✓ | — |
| Move a concern to In Progress or Resolved | — | — | ✓ only when they are the current assignee (possible through manual assignment) | ✓ only for concerns currently assigned to them, through an active office membership |
| View, filter, and open event requests | — | ✓ all | ✓ all | — |
| Download event request documents | — | ✓ | ✓ | — |
| Record event request decisions | — | ✓ | ✓ | — |
| Add internal notes to event requests | — | ✓ | ✓ | — |
| Manage offices, personnel, routing destinations, categories, barangays | — | ✓ | — | — |
| Choose the office a concern is routed to | — | — (set by the routing rules) | — (set by the routing rules) | — |
| Manage staff accounts (create, edit, deactivate, reset passwords) | — | ✓ (Authorized and Assigned Personnel accounts only) | — | — |

Administrators and Authorized Personnel review **municipality-wide**. Restricting a reviewer to their own barangay is not implemented; it would need an LGU rule linking accounts to barangays.

## Where the rules are enforced

1. **Route middleware:**
   - `auth:sanctum` (signed in);
   - `active` (account status `active`; inactive and locked accounts are refused);
   - `role:<keys>` on each route group. Staff routes allow the three staff roles. Event request review routes allow `administrator,authorized_personnel`. Configuration routes allow `administrator`.
2. **Policies:**
   - `ConcernPolicy` (view, review, request analysis, download photo, update status). `updateStatus` allows only the current assignee: an active account, an assignable role, and an active office membership holding the current assignment (decision D5);
   - `EventRequestPolicy` (view, decide, add note, download document);
   - the administrator-only policies for configuration records;
   - `UserPolicy`, under which only Authorized and Assigned Personnel accounts can be edited from the web.
3. **Form requests** check the same permissions before validating, so a refused user never learns which fields would have failed.
4. **The frontend** hides navigation entries by role and wraps pages in `ProtectedRoute`. Assigned Personnel get an "access restricted" panel and the page code is not loaded. **This is convenience only: the API enforces every rule on its own.**

## Accounts

- **Administrator accounts** are created only from the command line: `php artisan barangayassist:create-admin`. The web interface cannot create an administrator or promote an account to administrator.
- **Authorized and Assigned Personnel accounts** are created by `php artisan barangayassist:create-staff` or by an administrator on the Staff Accounts page.
- An administrator cannot edit their own account on the web.
- **Deactivating or locking an account ends all its sessions.** Its next request is `401`, and signing in again is refused with `403`. A password reset also ends all sessions of that account. Both rely on the `database` session driver, which is the configured default.
- **No accounts are seeded.** Test accounts exist only in temporary test databases.

## Assignment eligibility (concerns)

A personnel record can receive a concern assignment only when **all** of these hold:
- the record is active;
- its office is active;
- its account is active;
- the account role is `authorized_personnel` or `assigned_personnel`;
- the record belongs to the destination office.

Personnel linked to an administrator account are not assignable. Administrators keep review and configuration access without becoming operational assignees.

**Routed office only (automatic routing, 2026-11-22).** The destination office must also be the office the confirmed category is routed to (one active municipality-wide rule, a municipal office). No reviewer, Administrator included, can assign a concern to another office, and missing or ambiguous routing blocks assignment until an Administrator fixes the routing rules. Barangay offices cannot receive routed concerns.

**Checked at the moment of assignment (2026-11-21).** These rules, and the reviewer's own permission, are checked again under row locks inside the assignment transaction. An account, membership, or office deactivated while the request runs is refused, and a reviewer deactivated or moved to another role meanwhile gets `403`. Only the review workflow (`ConcernReviewService`) creates assignments; no other endpoint or service writes them, and a saved assignment is never rewritten or deleted.

## Residents and requesters

Residents and organizers never sign in. They prove a submission is theirs with **the reference number plus the mobile number used when submitting**:
- An unknown reference and a wrong mobile number get the same `404`.
- Repeated failures lock that reference temporarily.

The public views never show contact details, staff names, internal remarks or notes, or AI data. See `SECURITY.md`.

**Pending privacy decision: resident contact details for Assigned Personnel.**
- **Current behaviour:** Assigned Personnel can see the resident's name, mobile number, and email on a concern while it is **currently** assigned to them (`StaffConcernDetailResource`). They lose this access when the concern is reassigned. The staff concern list never includes contact details.
- **Status:** this is a project-owner interim position based on the likely need to contact the resident to resolve the concern. **It is not an approved final policy.**
- **Open question:** under the Data Privacy Act of 2012 (RA 10173), the LGU and its Data Protection Officer must confirm whether Assigned Personnel need all three details (proportionality and data minimisation), or whether access should be narrowed, for example to the name and mobile number only.
