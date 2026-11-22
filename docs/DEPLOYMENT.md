# Deployment Guide (Hostinger or similar PHP hosting)

This guide deploys BarangayAssist as **one application on one origin**: Laravel serves the API and the built React application from the same HTTPS address. It was prepared for the academic defense demo on Hostinger, but uses only standard PHP hosting features.

> **Status:** prepared and rehearsed locally (package build, production-mode smoke test, fresh MySQL install). **Not yet deployed.** Every step on the host needs the project owner's go-ahead.

Related guides: [ENVIRONMENT_CONFIGURATION.md](ENVIRONMENT_CONFIGURATION.md) · [QUEUE_CONFIGURATION.md](QUEUE_CONFIGURATION.md) · [DEMO_SETUP.md](DEMO_SETUP.md) · [AI_SETUP.md](AI_SETUP.md) · [SECURITY.md](SECURITY.md)

**Placeholders** are written as `<LIKE_THIS>`. Fill them in from hPanel; never put real values into this repository.

| Placeholder | Meaning | Where to find it |
|---|---|---|
| `<DOMAIN>` | The demo address, for example a subdomain | Chosen by you in hPanel |
| `<HOME>` | Your hosting home folder (the SSH login folder) | `echo ~` over SSH |
| `<DOCUMENT_ROOT>` | The folder the (sub)domain serves | hPanel → Domains / Subdomains |
| `<PHP_CLI>` | The PHP 8.4 command-line binary | See "Find the PHP CLI" below |
| `<DB_HOST>`, `<DB_NAME>`, `<DB_USER>` | The new hosted database | hPanel → Databases |

---

## 1. Architecture

```
https://<DOMAIN>/                  React app (public/index.html via SpaController)
https://<DOMAIN>/login, /staff/... React routes (refresh-safe: Laravel fallback route)
https://<DOMAIN>/assets/*          Built JS/CSS, served directly by the web server
https://<DOMAIN>/api/v1/*          Laravel API (JSON; unknown paths are JSON 404s)
https://<DOMAIN>/sanctum/csrf-cookie  Sanctum CSRF cookie
https://<DOMAIN>/up                Laravel health check

<HOME>/barangayassist/             the application (outside public_html)
  public/        <- the ONLY folder the web server may serve (document root)
  storage/       private uploads, logs, sessions (never web-accessible)
  .env           production settings (created on the host, never uploaded)
```

- **Same origin:** the frontend calls `/api/v1` and `/sanctum` on its own address, so Sanctum session cookies work without CORS.
- **Separate database:** the host uses its own new database. It is never connected to `barangayassist_db` on the development computer.
- **Queue:** one cron entry runs `php artisan schedule:run` every minute ([QUEUE_CONFIGURATION.md](QUEUE_CONFIGURATION.md)).
- **AI:** external calls are off (`AI_EXTERNAL_CALLS_ENABLED=false`). Staff classify concerns manually; the demo shows the review, routing, and assignment workflow.

## 2. Hosting requirements

| Requirement | Why | Check on the host |
|---|---|---|
| **PHP 8.4** (web and CLI) | Locked Symfony 8 packages need PHP >= 8.4.1; 8.3 will not work | hPanel → PHP Configuration; `<PHP_CLI> -v` |
| PHP extensions: `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `fileinfo`, `gd` (with WebP), `exif`, `curl`, `intl`, `bcmath`, `zip` | Laravel, image re-encoding, upload checks | `<PHP_CLI> -m`; hPanel → PHP extensions |
| MySQL 8 or MariaDB 10.6+ database | Data, sessions, cache, queue | hPanel → Databases |
| SSH access and Composer | Running `artisan` commands | hPanel → Advanced → SSH Access |
| Cron jobs (every minute) | Queue processing | hPanel → Advanced → Cron Jobs |
| Free SSL certificate | HTTPS and secure cookies | hPanel → Security → SSL |
| About 300 MB disk | Application ~70 MB plus uploads and logs | — |
| Ability to point a (sub)domain at a folder, or to create a symbolic link over SSH | Only `public/` may be web-accessible | See section 5 |

Node.js is **not** needed on the host: the frontend is built on the development computer.

On Hostinger, these features are typically available on Premium/Business web hosting and Cloud plans, but **confirm them on your own plan** before starting (section 3).

**Database engine.** Hostinger's "MySQL" databases are commonly MariaDB. Always use `DB_CONNECTION=mysql` (it works for both). Migration M2 (`add_current_assignment_guard_to_assignments`) adds a VIRTUAL generated column with a unique index; it was verified on **MySQL 8.4.3**, and it also accepts Laravel's `mariadb` driver, but it has **not been run on MariaDB yet**. Section 7 includes the check to run on the new hosted database.

## 3. Information needed before deploying

Confirm and write down (privately, not in the repository):

1. The hosting plan, and that SSH, cron, and PHP 8.4 are available.
2. `<DOMAIN>`: the subdomain or domain for the demo, and that it is **empty** (no existing site that could be overwritten).
3. The database engine and version shown in hPanel (MySQL or MariaDB).
4. Whether Hostinger CDN or Cloudflare is enabled for `<DOMAIN>` (affects `TRUSTED_PROXIES`; recommended: off for the demo).
5. `<PHP_CLI>` (below).

**Find the PHP CLI.** Over SSH: `php -v`. If it is not 8.4, Hostinger offers versioned binaries; check `ls /opt/alt/` or `which php8.4`, or the PHP path shown in hPanel → Cron Jobs. Use the full path of the 8.4 binary as `<PHP_CLI>` in every command and cron entry. Do not guess: run `<PHP_CLI> -v` and confirm `PHP 8.4`.

## 4. Build the package (development computer)

Local development commands; nothing here touches any database.

1. **Commit first.** The project owner commits and merges the release; deploy committed code only.
2. Run the tests ([TESTING.md](TESTING.md)): `cd backend && php artisan test`, `vendor/bin/pint --test`; `cd frontend && npm run lint && npm run build`.
3. Build the package (Git Bash, from the repository root):
   ```bash
   bash deploy/build-package.sh                 # writes $HOME/barangayassist-deploy
   # or: bash deploy/build-package.sh --out /c/some/folder/outside/the/repository
   ```
   The script builds the frontend, copies the Laravel application, puts the React build into `public/`, installs Composer packages **without dev dependencies**, checks that nothing forbidden is included, and writes `PACKAGE_MANIFEST.txt`. It refuses an output folder inside the repository and replaces only a previous package folder.
4. Read `PACKAGE_MANIFEST.txt` (commit, entry script, file count).
5. Compress `barangayassist-deploy/barangayassist/` to a zip for upload (for example right-click → Compress in Windows Explorer, or `Compress-Archive` in PowerShell).

### What the package contains / never contains

| Uploaded (in the package) | Never uploaded |
|---|---|
| `app/`, `bootstrap/` (without cached PHP files), `config/`, `database/` (migrations, seeders, factories), `resources/`, `routes/`, `artisan`, `composer.json`, `composer.lock` | `backend/.env` or any `.env*` file from your computer |
| `public/` with `index.php`, `.htaccess`, `robots.txt`, `favicon.*`, **`index.html` and `assets/` (React build)** | `database-backups/` (local SQL dumps with real data) |
| `vendor/` (production packages only) | `node_modules/`, `frontend/` source |
| `storage/` folder structure with `.gitignore` placeholders only | `tests/`, `phpunit.xml`, `vendor/phpunit`, Pint, Faker |
| `env.production.example` (placeholders; next to the folder, not inside it) | `backend/.htaccess` (Laragon-only `Require all denied`; it would block the whole site) |
| | `storage/logs/*`, sessions, cached views, `storage/app/private/*` (resident uploads) |

**Local production-like check (optional):** `bash deploy/sync-frontend.sh` copies the build into `backend/public` so `php artisan serve` serves the React app at `http://127.0.0.1:8000`. The copied files (`backend/public/index.html`, `assets/`, `favicon.svg`, `.spa-sync-manifest`) are build output: **do not commit them.** Add these lines to a `.gitignore` before using it (the project owner maintains `.gitignore` files):
```
/backend/public/index.html
/backend/public/assets/
/backend/public/favicon.svg
/backend/public/.spa-sync-manifest
```
The package build does not need this: it writes only outside the repository.

## 5. Prepare the host (first deployment)

All commands in sections 5 to 8 run **on the host over SSH**, inside `<HOME>/barangayassist`, against the **new hosted database only**.

1. **Subdomain and SSL.** Create `<DOMAIN>` in hPanel, set PHP 8.4 for it, and issue the SSL certificate. Confirm `https://<DOMAIN>` loads (even an empty page).
2. **Database.** hPanel → Databases → create a new database and user with a strong password. Note `<DB_HOST>`, `<DB_NAME>`, `<DB_USER>`. Do not reuse any existing database.
3. **Upload.** Upload the zip to `<HOME>` with the File Manager or SFTP and extract it so the application is at `<HOME>/barangayassist` (it must contain `artisan` and `public/`). **Do not extract it into `public_html`** and do not overwrite any existing folder; if `<HOME>/barangayassist` already exists, stop and check what it is.
4. **Point the web root at `public/`.** Use whichever your plan supports:
   - **Preferred:** set the (sub)domain's document root to `<HOME>/barangayassist/public` in hPanel, if the plan allows a custom folder.
   - **Otherwise (symbolic link):** if hPanel forces `<DOCUMENT_ROOT>` (for example a folder under `public_html`) and that folder is **new and empty**:
     ```bash
     ls -la <DOCUMENT_ROOT>          # must be empty or contain only a default placeholder you created
     rmdir <DOCUMENT_ROOT>           # only if empty
     ln -s <HOME>/barangayassist/public <DOCUMENT_ROOT>
     ```
   - Never copy the whole application into `public_html`: `.env`, `storage/`, and `vendor/` would become downloadable.
5. **Permissions.** `storage/` and `bootstrap/cache/` must be writable by PHP:
   ```bash
   cd <HOME>/barangayassist
   find storage bootstrap/cache -type d -exec chmod 775 {} \;
   find storage bootstrap/cache -type f -exec chmod 664 {} \;
   ```
   Never use 777. Do **not** run `php artisan storage:link`: no public storage link is used; files are served only through permission-checked API endpoints.

## 6. Configure `.env` on the host

Upload `env.production.example` (from the package folder) to `<HOME>/barangayassist/` and rename it to `.env`, then:

```bash
cd <HOME>/barangayassist
chmod 600 .env
nano .env        # fill in every <...> value (see ENVIRONMENT_CONFIGURATION.md)
<PHP_CLI> artisan key:generate --force
```

Must-have values: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<DOMAIN>`, `SANCTUM_STATEFUL_DOMAINS=<DOMAIN>`, `SESSION_SECURE_COOKIE=true`, `DB_CONNECTION=mysql` plus the new database details, `AI_EXTERNAL_CALLS_ENABLED=false`. Leave `SECURITY_HSTS=false` until HTTPS is confirmed working, then set it to `true`.

## 7. Database: new hosted database only

> These commands create tables and base data. Run them **only** on the new, empty hosted database. Never point them at `barangayassist_db` or any existing LGU database.

```bash
cd <HOME>/barangayassist
<PHP_CLI> artisan migrate:status          # expect "Migration table not found" on a new database
<PHP_CLI> artisan migrate --force         # creates all tables (23 migrations)
<PHP_CLI> artisan db:seed --force         # roles, Bongabong barangays, the 5 concern categories
<PHP_CLI> artisan barangayassist:create-admin   # first administrator; asks for name, email, password
```

**Check migration M2 on this engine** (read-only):
```bash
<PHP_CLI> artisan tinker --execute="echo json_encode(DB::select(\"SHOW INDEX FROM assignments WHERE Key_name = 'uq_assignments_current_concern'\"));"
```
It must print one index entry. If `migrate` fails on M2, stop and report the error code (not the full message); nothing else depends on it, and the base data is unaffected.

**Demo data** for the defense: follow [DEMO_SETUP.md](DEMO_SETUP.md) (separate, explicit step).

## 8. Optimise, schedule, and verify

```bash
cd <HOME>/barangayassist
<PHP_CLI> artisan config:cache
<PHP_CLI> artisan route:cache
<PHP_CLI> artisan view:cache
```
After any later `.env` change: `<PHP_CLI> artisan config:cache` again (cached config ignores `.env` edits).

**Cron** (hPanel → Cron Jobs, every minute), see [QUEUE_CONFIGURATION.md](QUEUE_CONFIGURATION.md):
```
cd <HOME>/barangayassist && <PHP_CLI> artisan schedule:run >> /dev/null 2>&1
```

### Smoke test checklist (online)

| # | Check | Expected |
|---|---|---|
| 1 | `https://<DOMAIN>/up` | 200, Laravel health page |
| 2 | `https://<DOMAIN>/api/v1/health` | `{"success":true,...,"database":"connected"}` |
| 3 | `https://<DOMAIN>/` and refresh on `/login`, `/concerns/track` | The React app, no blank page |
| 4 | `https://<DOMAIN>/api/v1/does-not-exist` | JSON 404 |
| 5 | `https://<DOMAIN>/.env`, `/.htaccess`, `/storage/logs/laravel.log`, `/vendor/autoload.php` | 403 or 404, never file contents |
| 6 | `http://<DOMAIN>/` | Redirects to HTTPS (enable "Force HTTPS" in hPanel if not) |
| 7 | Sign in as the administrator; sign out | Works; the session cookie is `Secure` and `HttpOnly` (browser dev tools) |
| 8 | Submit a concern with synthetic text and a photo; track it with the reference number | Reference issued; tracking works |
| 9 | Within ~1 minute the concern shows "For Review" | Cron and queue work (AI "not configured") |
| 10 | Reviewer confirms the category; routing shows the office; assign personnel; the assignee updates status | Full workflow |
| 11 | Submit and track an event suggestion; a reviewer records a decision | Works |
| 12 | Response headers on `/login` | `Content-Security-Policy`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff` |
| 13 | `<PHP_CLI> artisan queue:failed` | No failed jobs |
| 14 | After confirming HTTPS works: set `SECURITY_HSTS=true`, run `config:cache` | `Strict-Transport-Security` header present |

## 9. Updating the hosted demo

1. Back up the hosted database (section 10) and keep the previous package zip.
2. Build a new package locally from the committed release (section 4).
3. On the host: `<PHP_CLI> artisan down`.
4. Upload and extract the new package **into a new folder** (for example `<HOME>/barangayassist-new`), copy the existing `.env` into it, then swap folders: `mv barangayassist barangayassist-previous && mv barangayassist-new barangayassist`. Copy `storage/app/private/` (uploads) from the previous folder: `cp -a barangayassist-previous/storage/app/private/. barangayassist/storage/app/private/`. Re-apply permissions (section 5).
5. `<PHP_CLI> artisan migrate --force` (only new migrations run), then `config:cache`, `route:cache`, `view:cache`, `queue:restart`, `up`.
6. Run the smoke test.

## 10. Backup and restore

- **Backup (host):** hPanel → Databases → phpMyAdmin → Export (SQL), or over SSH: `mysqldump -h <DB_HOST> -u <DB_USER> -p <DB_NAME> > <HOME>/backups/barangayassist-$(date +%F-%H%M).sql` (the password is prompted, not typed on the command line). Also back up `storage/app/private/` (uploads) and `.env`. Keep backups outside `public/` and download a copy.
- **Restore:** `artisan down`, import the SQL into an **empty** database (phpMyAdmin → Import, or `mysql ... < file.sql`), restore `storage/app/private/`, `config:cache`, `up`.
- Hosted backups contain personal data once real residents use the system: store and delete them according to the LGU's data-retention rules.

## 11. Rollback plan

- **Code:** swap back to `<HOME>/barangayassist-previous` (section 9), run `config:cache`, `route:cache`, `queue:restart`.
- **Database:** restore the backup taken before the update. **Never run `migrate:rollback` or `migrate:reset` on the host.** The baseline migrations refuse to roll back by design (they would drop tables with data), and rolling back later migrations also runs in reverse order first. Migration M2 alone can be reversed (`migrate:rollback --step=1` when it is the latest), but a restore is the supported path.
- **AI:** already off; if it was ever switched on, set `AI_EXTERNAL_CALLS_ENABLED=false`, `config:cache`, `queue:restart` ([AI_SETUP.md](AI_SETUP.md)).

## 12. Known limitations of this deployment

- M2 is verified on MySQL 8.4.3 only; MariaDB must be checked on the host (section 7).
- Shared hosting has no permanent queue worker: queued analyses run within about a minute through cron.
- No malware scanning of uploads; no external security review; no Data Privacy Act compliance assessment ([SECURITY.md](SECURITY.md)).
- Office names, the event types, and interim wording are provisional pending LGU confirmation.
- AI-assisted classification is switched off until the Data Protection Officer approves external processing (D15).
- Composer security advisories reported for `laravel/framework` (< 13.40.0) and some Symfony components should be resolved by updating dependencies in a separate, tested change.
