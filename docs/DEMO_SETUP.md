# Demo Setup for the Defense

`Database\Seeders\DemoRoutingSeeder` creates the fictional offices, accounts, and routing rules needed to demonstrate routing and assignment. It is **demonstration data only** and is never part of `php artisan db:seed`.

## What it creates

| Record | Details |
|---|---|
| 5 municipal offices | One per category, with the provisional names from `REQUIREMENTS_SPECIFICATION.md` (Environment Office, Health and Welfare Office, Infrastructure Office, Public Safety Office, Sanitation Office). Real names need LGU confirmation |
| 1 reviewer account | Authorized Personnel, `reviewer.demo@barangayassist.test` |
| 5 staff accounts | Assigned Personnel, one per office: `environment.staff@`, `health.staff@`, `infrastructure.staff@`, `safety.staff@`, `sanitation.staff@barangayassist.test` |
| 5 routing rules | One municipality-wide rule per category, with the office's demo account as suggested personnel |

- **Identifiable:** every account is named "Demo …" and uses the reserved, never-routable `.test` domain (`email LIKE '%@barangayassist.test'`), and every demo office has the description "Demo office for testing routing. Provisional name; confirm with the LGU.", so demo records can be told apart from real LGU records.
- **No hardcoded password:** the password comes from `DEMO_PASSWORD` (at least 12 characters), given only on the command line, or a random one.
- **No duplicates:** a second run reuses existing records and creates nothing (verified by `tests/Feature/Seeders/DemoRoutingSeederTest.php` and the fresh-install rehearsal).
- **Never touches other accounts:** `DEMO_RESET_PASSWORD=1` resets only the six demo accounts above. Existing routing rules are never overridden.
- **Refuses `APP_ENV=production`.** This protection stays: it prevents demo accounts on a real LGU installation.
- The **administrator** account is not demo data: create it with `php artisan barangayassist:create-admin` (it asks for the password).

## On the hosted defense database (one time)

Run this only on the **new hosted defense database**, after section 7 of [DEPLOYMENT.md](DEPLOYMENT.md). The host's `.env` stays `APP_ENV=production`; the seeding command alone runs as `staging`.

```bash
cd <HOME>/barangayassist
<PHP_CLI> artisan config:clear      # a cached config would ignore the APP_ENV override below
read -rs -p "Demo password (12+ characters): " DEMO_PASSWORD; echo
DEMO_PASSWORD="$DEMO_PASSWORD" APP_ENV=staging <PHP_CLI> artisan db:seed --class=DemoRoutingSeeder --force
unset DEMO_PASSWORD
<PHP_CLI> artisan config:cache      # back to the cached production configuration
```

- `read -s` keeps the password out of the screen and shell history. Share it with the defense team privately.
- Check: sign in as `reviewer.demo@barangayassist.test`; Admin → Routing shows five active municipality-wide rules.
- **Forgot the password?** Run the same command with `DEMO_RESET_PASSWORD=1` added; only the six demo accounts change.

## On the development computer

`php artisan db:seed --class=DemoRoutingSeeder` (with `DEMO_PASSWORD` set in the shell) on `barangayassist_db` was already done once, after a verified backup (`database-backups/barangayassist_db_before_demo_seed_2026-11-23_002552.sql`). Re-running creates nothing.

## Demo data in a real deployment

Do not seed demo data into the LGU's production database. If demo records ever need removing from a defense database, do it with an explicitly approved, reviewed SQL script after a backup (no automatic clean-up exists): demo accounts are those with `@barangayassist.test` addresses, and the demo offices are the five listed above.

## Defense walkthrough (suggested)

1. Public: submit a concern (synthetic text and photo), note the reference number, track it.
2. Within about a minute it shows *For Review* (queue cron; AI "not configured").
3. Reviewer: open the concern, confirm the category; the page shows "Routed to: <office>".
4. Reviewer: assign the routed office's demo staff account.
5. Staff (for example `infrastructure.staff@barangayassist.test`): mark *In Progress*, then *Resolved* with a public remark.
6. Public: track again and see the resolution.
7. Public: submit an event suggestion; reviewer requests a revision; the submitter updates it; reviewer approves.
8. Administrator: show offices, personnel, routing rules, and accounts.
