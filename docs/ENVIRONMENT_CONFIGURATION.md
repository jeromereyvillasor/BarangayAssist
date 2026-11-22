# Environment Configuration

BarangayAssist reads its settings from `backend/.env` (development) or `<HOME>/barangayassist/.env` (host). This page lists every setting the application uses, with the development and production values.

- **Templates:** `backend/.env.example` (development; maintained by the project owner) and `deploy/env.production.example` (production; placeholders only).
- **Never commit or upload a filled-in `.env`.** Never paste real passwords, keys, or database details into documentation, issues, or chat.
- **Cached configuration:** after `php artisan config:cache` (production), `.env` changes take effect only after running `config:cache` again. A running queue worker also needs `php artisan queue:restart`.
- **Empty values:** `KEY=` sets an empty string, which is not the same as leaving the line out. Leave out any line you do not need (notably `UPLOADS_ROOT`).

## Application

| Variable | Development | Production (host) | Notes |
|---|---|---|---|
| `APP_NAME` | `BarangayAssist` | `BarangayAssist` | |
| `APP_ENV` | `local` | `production` | The demo seeder refuses `production`; see [DEMO_SETUP.md](DEMO_SETUP.md) |
| `APP_KEY` | generated | generated **on the host** with `php artisan key:generate` | Encrypts sessions and cookies. Never copy the development key |
| `APP_DEBUG` | `true` | **`false`** | `true` in production would show stack traces and settings |
| `APP_URL` | `http://127.0.0.1:8000` | `https://<DOMAIN>` | |
| `FRONTEND_URL` | `http://localhost:5173` | `https://<DOMAIN>` | Same origin in production |
| `APP_TIMEZONE` | `Asia/Manila` | `Asia/Manila` | |
| `LOG_CHANNEL` / `LOG_LEVEL` | `stack` / `debug` | `daily` / `warning` | Logs hold IDs and codes only, never resident text |
| `LOG_DAILY_DAYS` | — | `14` | Log retention in days |

## Database

| Variable | Development | Production | Notes |
|---|---|---|---|
| `DB_CONNECTION` | `mysql` | **`mysql`** | Use `mysql` for MySQL **and** MariaDB |
| `DB_HOST`, `DB_PORT` | Laragon MySQL | from hPanel | |
| `DB_DATABASE` | `barangayassist_db` | `<DB_NAME>` (a new database) | The host never uses the development database |
| `DB_USERNAME`, `DB_PASSWORD` | local account | from hPanel | Secret |
| `DB_QUEUE_RETRY_AFTER` | `90` (default) | `90` | Must stay above the AI job timeout (`AI_TIMEOUT_SECONDS` + 15) |

## Sessions, cookies, Sanctum

The React app and the API share one origin, so Sanctum uses the session cookie with CSRF protection (no tokens, no CORS).

| Variable | Development | Production | Notes |
|---|---|---|---|
| `SESSION_DRIVER` | `database` | `database` | Ending sessions on account deactivation relies on it |
| `SESSION_LIFETIME` | `120` | `120` | Minutes |
| `SESSION_SECURE_COOKIE` | empty | **`true`** | Cookies only over HTTPS |
| `SESSION_SAME_SITE` | `lax` | `lax` | |
| `SESSION_DOMAIN` | `null` | `null` | Host-only cookie |
| `SANCTUM_STATEFUL_DOMAINS` | `localhost:5173,127.0.0.1:5173,...` | `<DOMAIN>` | Host name only (no `https://`, no path); wrong value = every sign-in returns 401 |

## Cache, queue, files

| Variable | Value (both) | Notes |
|---|---|---|
| `CACHE_STORE` | `database` | Rate limits, the event duplicate lock, and the queue cron lock rely on a shared store |
| `QUEUE_CONNECTION` | `database` | See [QUEUE_CONFIGURATION.md](QUEUE_CONFIGURATION.md) |
| `QUEUE_FAILED_DRIVER` | `database-uuids` | Failed jobs are kept in `failed_jobs` |
| `UPLOAD_DISK` | `uploads` | Private disk: `storage/app/private/uploads` |
| `UPLOADS_ROOT` | **leave out** | Only for isolated test servers; an empty value breaks uploads |
| `UPLOAD_MAX_KB`, `UPLOAD_MAX_DIMENSION` | `5120`, `6000` | Concern photo limits |

## Security

| Variable | Development | Production | Notes |
|---|---|---|---|
| `SECURITY_HSTS` | `false` | `false`, then `true` once HTTPS is confirmed | Sent only on HTTPS responses |
| `SECURITY_HSTS_MAX_AGE` | `31536000` | `31536000` | Seconds |
| `TRUSTED_PROXIES` | empty | empty, unless a CDN/proxy is in front | Then the proxy's IP addresses, comma separated; never `*` on a public network ([SECURITY.md](SECURITY.md)) |

## AI-assisted classification (off)

See [AI_SETUP.md](AI_SETUP.md). For the defense demo all of these stay as shown.

| Variable | Value | Notes |
|---|---|---|
| `AI_PROVIDER` | empty | `anthropic` selects Claude (needs approval); `fake` works only in automated tests |
| `AI_API_KEY` | empty | Secret; read only by Laravel |
| `AI_MODEL` | empty | Defaults to `claude-opus-5-5` |
| `AI_BASE_URL` | empty | Defaults to `https://api.anthropic.com` |
| `AI_EXTERNAL_CALLS_ENABLED` | **`false`** | The explicit switch: nothing is sent unless `true` |
| `AI_TIMEOUT_SECONDS` | `20` | Whole request, enforced by Guzzle (minimum 1) |
| `AI_CONNECT_TIMEOUT_SECONDS` | `5` | Connection, enforced by Guzzle (minimum 1) |
| `AI_MAX_ATTEMPTS` | `2` | Attempts per analysis |
| `AI_MAX_INPUT_CHARS` | `5000` | Description length sent |
| `AI_LOW_CERTAINTY_THRESHOLD` | `0.6` | Below it, a suggestion is marked uncertain |

## Public rate limits and event suggestion limits

`CONCERN_SUBMIT_MAX` (5), `CONCERN_SUBMIT_DECAY_MINUTES` (10), `CONCERN_TRACK_PER_MINUTE` (10), `CONCERN_TRACK_FAILURES` (5), `CONCERN_TRACK_FAILURE_DECAY_SECONDS` (900), `EVENT_SUBMIT_MAX` (5), `EVENT_SUBMIT_DECAY_MINUTES` (10), `EVENT_TRACK_PER_MINUTE` (10), `EVENT_TRACK_FAILURES` (5), `EVENT_TRACK_FAILURE_DECAY_SECONDS` (900), `EVENT_RESUBMIT_MAX` (5), `EVENT_RESUBMIT_DECAY_MINUTES` (10), `EVENT_MIN_LEAD_DAYS` (3), `EVENT_MAX_ADVANCE_DAYS` (365), `EVENT_MAX_ATTENDEES` (100,000). The event values are interim, pending LGU confirmation.

## Demo seeding (never stored in `.env`)

`DEMO_PASSWORD` and `DEMO_RESET_PASSWORD` are given only to the one-off seeding command ([DEMO_SETUP.md](DEMO_SETUP.md)).

## `backend/.env.example` (development template)

The AI lines below must be present in `backend/.env.example` (the project owner maintains that file):

```
AI_PROVIDER=
AI_API_KEY=
AI_MODEL=
AI_BASE_URL=
AI_EXTERNAL_CALLS_ENABLED=false
AI_TIMEOUT_SECONDS=20
AI_CONNECT_TIMEOUT_SECONDS=5
SECURITY_HSTS=false
TRUSTED_PROXIES=
```
