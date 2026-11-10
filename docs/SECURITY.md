# Security and Privacy

This document describes the controls **implemented and tested** in the current code, followed by their known limitations. It is not a certification: no external security audit, penetration test, or Data Privacy Act (RA 10173) compliance review has been done.

## Authentication and sessions
- **Staff only:** staff sign in with email and password through Sanctum's cookie-based SPA authentication. Residents and organizers do not have accounts.
- **Passwords:** stored as bcrypt hashes. The sign-in response never includes password data.
- **Sign-in limits:**
  - 20 attempts per minute per IP address;
  - 5 failed attempts per email address and IP within 60 seconds;
  - 10 failed attempts per account (the email address, ignoring letter case and surrounding spaces) from any IP within 15 minutes. It counts unregistered addresses too, so the limit never reveals whether an account exists, and a successful sign-in clears it;
  - every attempt is recorded in `login_attempts`.
- **Session handling:**
  - the session ID is regenerated at sign-in;
  - sign-out invalidates the session and regenerates the CSRF token;
  - sessions last 120 minutes (`SESSION_LIFETIME`) in the `sessions` table.
- **Ending sessions:** deactivating or locking an account, or resetting its password, deletes that account's sessions (database session driver).
- **Signed-out requests:** every protected route answers with a JSON `401` and never redirects.

## CSRF and request integrity
- **CSRF, requests from the web app:** a `Referer` or `Origin` in `SANCTUM_STATEFUL_DOMAINS` gets a Sanctum session.
  - Every state-changing request then needs the `X-XSRF-TOKEN` header from `GET /sanctum/csrf-cookie`; without it the answer is `419` (checked on a real server by the isolated HTTP scripts).
  - This covers sign-in, public submissions and tracking made from the web app, and all staff actions.
- **Requests from other clients** (no web-app origin) get no session and no CSRF check:
  - sign-in is refused with `400`, and the API issues no access tokens, so staff endpoints cannot be used;
  - the public submission and tracking endpoints accept these requests, with the same validation, duplicate rules, tracking lockouts, and rate limits.
  - This is how Sanctum works and is intended: CSRF protection stops other websites from using a signed-in browser's cookies, and these requests carry none.
- **Allowed fields only:** models accept only listed fields, so requesters cannot set a status, owner, or reference number (tested).
- **Search input:** values are passed to the database as bound parameters, and `%`/`_` are escaped. SQL-like input is treated as text (tested).

## Authorization
See `ROLES_AND_PERMISSIONS.md`. Every rule is enforced by the API (route middleware plus policies). The frontend only hides what a role cannot use.

## Public submissions and tracking

| Control | Concerns | Event requests |
|---|---|---|
| Submissions per IP address | 5 per 10 minutes | 5 per 10 minutes |
| Tracking per IP address | 10 per minute | 10 per minute |
| Failed tracking attempts per reference | 5 per 15 minutes, then `429` with `Retry-After` | 5 per 15 minutes, shared by tracking and updates |
| Verification | Reference number + mobile number | Reference number + mobile number |
| Unknown reference vs wrong mobile | Same `404` message | Same `404` message |
| Duplicate protection | — | Same mobile number, date, and title while open; a database lock (`cache_locks`) makes simultaneous identical submissions wait, so only one is created |
| Requester updates | — | Only while For Revision; barangay, organizer, and mobile number cannot change |

All limits are configurable through `CONCERN_*` and `EVENT_*` environment variables.

**What public responses never contain:** contact details, submitter or organizer names, staff or reviewer names, internal remarks or notes, AI data, internal IDs, file paths, or download links.

## Files
- **Images** (concern photos and event request documents) are checked by extension and detected content type, decoded, and **re-encoded**. This removes hidden data such as appended code and location metadata.
- **PDFs** (event request documents only) are accepted only when:
  - the detected type is `application/pdf`;
  - the file starts with `%PDF-`;
  - the file contains no script, launch, automatic-action, embedded-file, rich-media, or XFA entries, including names hidden with `#xx` escapes.
- **Limits:** 5 MB per file, 3 documents per event request, 1 photo per concern.
- **Storage:** the private `uploads` disk, under random UUID names. Original names are cleaned and used only for display.
- **Downloads:**
  - only through permission-checked staff routes, with scoped bindings so a file from another record gives `404`;
  - headers: `X-Content-Type-Options: nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, `Cache-Control: private, no-store`;
  - **PDFs are always sent as downloads (`attachment`)** and never shown in the browser;
  - there is no public download link.
- **Failed saves:** if a save fails, files already stored for it are deleted.

## Concurrency and data integrity
- **Locks:** decisions, notes, reviews, assignments, and requester updates run in transactions that lock the record row.
- **Changed in the meantime:** staff actions carry the latest history or AI-suggestion ID they saw, and a newer state is refused with `409`.
- **Verified on MySQL 8.4.3:** simultaneous decisions, notes, updates, and duplicate submissions all resolve to exactly one outcome, and failed operations roll back completely. See `TESTING.md`.
- **No deletions:** configuration records are deactivated, never deleted. The application has no endpoints for deleting submissions.

## AI-assisted classification (privacy)
- **No external AI provider is connected.** External processing needs LGU and Data Protection Officer approval, an approved privacy notice, and a review of the provider's data-retention and model-training terms.
- **Data minimization:** a classifier receives only the description, with phone numbers and email addresses removed, plus the active category list. It never receives names, contact details, reference numbers, location, barangay, or photos. Names written inside a description cannot be removed reliably.
- **What is stored:** only the checked category ID, confidence, and a short reason. Invented or inactive category IDs are refused.
- **What staff see:** the numeric confidence and the internal error codes are never sent to the browser.
- **Tests:** they cannot reach the network (`Http::preventStrayRequests()`), and the fake classifier works only in the testing environment.

## Logging
- **Application logs:** identifiers, codes, and exception class names only, never resident descriptions, contact details, or provider output (checked by tests and the isolated scripts).
- **Tests:** they log to the `null` channel. The isolated scripts log to stderr, never to `backend/storage/logs`.

## Secrets and server exposure
- **`.env`:** `backend/.env` is git-ignored and has never been committed. `.env.example` contains names and non-secret defaults only.
- **Apache:** `backend/.htaccess` denies all direct access, because Laragon's Apache serves the folder that contains the project.
- **Past exposure:** for about 15 minutes during the Laravel migration, before that file existed, Apache could serve the project's files. `APP_KEY` was regenerated afterwards (see `DEVELOPMENT_NOTES.md`).

## Interim privacy wording
The privacy notice on the event request form, the public history wording, and the event request limits are **[Interim]**, pending LGU and Data Protection Officer approval. Data-retention periods are not defined.

## Deployment requirements (not yet applied)
The system runs only in local development. Before a production deployment:
- **HTTPS and secure cookies.** Serve the application over HTTPS and set `SESSION_SECURE_COOKIE=true`, so session cookies are never sent over plain HTTP. Keep it empty for local development over `http://`. Also set `APP_URL`, `FRONTEND_URL`, and `SANCTUM_STATEFUL_DOMAINS` to the production addresses, and `APP_DEBUG=false`.
- **Trusted proxies.** The public rate limits, the per email + IP sign-in limit, and the `login_attempts` records use the client IP address (`$request->ip()`). Tracking lockouts and the per-account sign-in limit do not: they are keyed by reference number and by email address. Behind a reverse proxy or load balancer, configure `$middleware->trustProxies(at: [...])` in `backend/bootstrap/app.php` with the proxy's own address(es):
  - **Not configured:** every visitor appears to come from the proxy, so all clients share one rate-limit budget.
  - **Configured too broadly** (for example `*` on a public network): clients can forge `X-Forwarded-For` and escape the limits.

  Nothing is configured today, which is correct while the application is served directly.
- **Security headers.** Add headers such as `X-Content-Type-Options`, `X-Frame-Options` (or a CSP `frame-ancestors`), and `Strict-Transport-Security` at the web server. Today only file downloads set their own safe headers.

## Known limitations
1. **PDF checks are text-based.** Objects inside compressed object streams are not inspected, and there is no malware scanner. PDFs are only downloaded, never displayed, and only staff can download them.
2. **Tracking and requester updates rely on the reference number plus the mobile number.** Anyone holding both can see the public view or update a request that is For Revision. Lockouts and rate limits reduce guessing.
3. **The duplicate lock lasts 10 seconds.** A save that took longer could let an identical request through. Saves measured during testing took well under a second. The protection also needs a shared cache store: the database store, as configured.
4. **Titles that differ only by inner spacing** are not treated as duplicates.
5. **Most rate limits are per IP address.** Users behind one shared address share a limit. The per-account sign-in limit has the opposite trade-off: someone who knows a staff email address can make it unusable for 15 minutes by sending 10 wrong passwords. The account and its password are not affected, and the limit ends by itself.
6. **Local development only.** There is no HTTPS, production web server, backup, or monitoring configuration yet.
7. **No compliance or external review.** There has been no external security review and no Data Privacy Act compliance assessment.
