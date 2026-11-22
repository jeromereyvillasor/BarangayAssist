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
- **External calls are off by default.** Claude (Anthropic) is integrated, but nothing is sent unless `AI_PROVIDER=anthropic`, `AI_API_KEY`, and `AI_EXTERNAL_CALLS_ENABLED=true` are all set. Sending real resident descriptions needs LGU and Data Protection Officer approval (D15), an approved privacy notice, and a review of Anthropic's data-retention and model-training terms. Before that approval, enable it only for synthetic defense testing with invented descriptions.
- **Re-identification risk:** the sanitizer removes email addresses and phone numbers only. Names, purok or street names, landmarks, social media handles, spelled-out numbers and health details written inside a description are sent as written.
- **Data minimization:** a classifier receives only the description, with phone numbers and email addresses removed, plus the active category list. It never receives names, contact details, reference numbers, location, barangay, or photos. Names written inside a description cannot be removed reliably.
- **What is stored:** only the checked category ID, confidence, and a short reason. Invented or inactive category IDs are refused.
- **What staff see:** the numeric confidence and the internal error codes are never sent to the browser.
- **Tests:** they cannot reach the network. `Http::preventStrayRequests()` covers Laravel's HTTP client; the Anthropic SDK uses its own client, so `ClaudeClassifier::httpClient()` refuses to build a real network client in the testing environment, and Claude tests use fake transports. `phpunit.xml` forces `AI_PROVIDER` empty, and the isolated scripts force `AI_PROVIDER=`, `AI_API_KEY=` and `AI_EXTERNAL_CALLS_ENABLED=false`. The fake classifier works only in the testing environment.
- **API key:** read only from `.env` by Laravel; never sent to the browser, logged, or put into exception messages. Unexpected Claude errors are rethrown without the original exception or trace, and `ANTHROPIC_BASE_URL` in the environment cannot redirect requests. For production workers, also set `zend.exception_ignore_args=On` in `php.ini` so no function arguments appear in any stack trace.
- **Timeouts:** every Claude request is limited by Guzzle (`AI_TIMEOUT_SECONDS`, `AI_CONNECT_TIMEOUT_SECONDS`), and the job by the timeout plus 15 seconds.

## Logging
- **Application logs:** identifiers, codes, and exception class names only, never resident descriptions, contact details, or provider output (checked by tests and the isolated scripts).
- **Tests:** they log to the `null` channel. The isolated scripts log to stderr, never to `backend/storage/logs`.

## Secrets and server exposure
- **`.env`:** `backend/.env` is git-ignored and has never been committed. `.env.example` contains names and non-secret defaults only.
- **Apache:** `backend/.htaccess` denies all direct access, because Laragon's Apache serves the folder that contains the project.
- **Past exposure:** for about 15 minutes during the Laravel migration, before that file existed, Apache could serve the project's files. `APP_KEY` was regenerated afterwards (see `DEVELOPMENT_NOTES.md`).

## Interim privacy wording
The privacy notice on the event suggestion form, the public history wording, and the event suggestion limits are **[Interim]**, pending LGU and Data Protection Officer approval. Data-retention periods are not defined.

## Deployment security (prepared; see DEPLOYMENT.md)
Implemented in the code and the deployment package, verified by `tests/Feature/Deployment/SpaAndDeploymentTest.php` and a production-mode smoke test of the package:
- **Web root:** only `public/` is served. The application, `.env`, `storage/`, and `vendor/` live outside the document root. `public/.htaccess` refuses hidden files (`.env`, `.git`, `.htaccess`), except `/.well-known`, and disables directory listings. No public storage link exists; files are served only through permission-checked API endpoints.
- **Package:** `deploy/build-package.sh` excludes `.env` files, tests, dev dependencies, logs, sessions, uploads, database backups, and the Laragon-only `backend/.htaccess`, and fails if any of them appear.
- **HTTPS and cookies:** `SESSION_SECURE_COOKIE=true`, `APP_DEBUG=false`, `APP_URL` and `SANCTUM_STATEFUL_DOMAINS` set to the HTTPS address (`deploy/env.production.example`).
- **Security headers** (`App\Http\Middleware\SecurityHeaders`, plus `public/.htaccess` for static files): `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` (camera, microphone, geolocation, payment off). Headers a response sets itself (the file downloads' sandbox policy) are kept.
- **Content-Security-Policy** on the React page (`SpaController::CONTENT_SECURITY_POLICY`): scripts, styles, and connections from the same origin only, `frame-ancestors 'none'`, `object-src 'none'`, Google Fonts for the Inter font, and `blob:`/`data:` images for upload previews. Checked in headless Edge: the app renders with no CSP violations.
- **HSTS:** `Strict-Transport-Security` only on HTTPS responses and only with `SECURITY_HSTS=true`; enable it after HTTPS is confirmed on the final domain.
- **Trusted proxies:** `TRUSTED_PROXIES` (`config/trustedproxy.php`) is empty by default, so `X-Forwarded-*` headers from clients are ignored and per-IP rate limits cannot be escaped. Behind a CDN or proxy, set it to the proxy's own addresses:
  - **Not configured behind a proxy:** every visitor appears to come from the proxy, so all clients share one rate-limit budget.
  - **Configured too broadly** (for example `*` on a public network): clients can forge `X-Forwarded-For` and escape the limits.
- **Credentials on the host:** `.env` with `chmod 600`; `APP_KEY` generated on the host; demo passwords given only on the seeding command line (`read -s`), never stored.
- **Error output:** with `APP_DEBUG=false`, errors return the JSON envelope without traces (smoke-tested). For PHP workers, `zend.exception_ignore_args=On` is also recommended.
## Known limitations
1. **PDF checks are text-based.** Objects inside compressed object streams are not inspected, and there is no malware scanner. PDFs are only downloaded, never displayed, and only staff can download them.
2. **Tracking and requester updates rely on the reference number plus the mobile number.** Anyone holding both can see the public view or update a request that is For Revision. Lockouts and rate limits reduce guessing.
3. **The duplicate lock lasts 10 seconds.** A save that took longer could let an identical request through. Saves measured during testing took well under a second. The protection also needs a shared cache store: the database store, as configured.
4. **Titles that differ only by inner spacing** are not treated as duplicates.
5. **Most rate limits are per IP address.** Users behind one shared address share a limit. The per-account sign-in limit has the opposite trade-off: someone who knows a staff email address can make it unusable for 15 minutes by sending 10 wrong passwords. The account and its password are not affected, and the limit ends by itself.
6. **Not yet deployed.** Deployment is prepared and rehearsed locally; HTTPS, the hosting web server, and backups are verified only once the system runs on the host ([DEPLOYMENT.md](DEPLOYMENT.md)). There is no uptime monitoring.
7. **No compliance or external review.** There has been no external security review and no Data Privacy Act compliance assessment.
