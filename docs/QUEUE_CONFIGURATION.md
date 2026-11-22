# Queue Configuration

The queue runs one kind of job today: `App\Jobs\ClassifyConcern`, the AI-assisted analysis of a newly submitted concern. Event suggestions use no queue. **Manual review never depends on the queue:** without a worker, concerns stay *Submitted* and staff can still review them.

## Current configuration (verified in code)

| Setting | Value | Where |
|---|---|---|
| Queue driver | `database` (`jobs` table) | `QUEUE_CONNECTION` |
| Failed jobs | `failed_jobs` table (`database-uuids`) | `QUEUE_FAILED_DRIVER` |
| Job payload | the concern ID only (no description, name, or contact details) | `ClassifyConcern` |
| Attempts | `AI_MAX_ATTEMPTS` (2) | `ClassifyConcern::$tries` |
| Backoff | 15 s, then 60 s | `ClassifyConcern::$backoff` |
| Job timeout | `AI_TIMEOUT_SECONDS` + 15 (35 s) | `ClassifyConcern::$timeout` |
| Reservation timeout | `DB_QUEUE_RETRY_AFTER` (90 s), above the job timeout | `config/queue.php` |
| Logging | concern ID and exception class only | `ClassifyConcern::failed()`, `ConcernClassificationService` |

The database queue reserves each job for one worker, so two workers never process the same job. A job re-reads the concern when it runs and skips concerns that are already classified, assigned, or no longer awaiting analysis.

## Production on shared hosting (cron)

Shared hosting does not keep a `queue:work` process running. Instead, the scheduler (`backend/routes/console.php`) starts one short-lived worker every minute:

```
queue:work database --queue=default --stop-when-empty --max-time=50 --sleep=1
```

- `--stop-when-empty` exits as soon as the queue is empty; `--max-time=50` exits before the next minute.
- `withoutOverlapping(10)`: a lock in the database cache prevents a second worker while one is still running (for example a slow AI call). If a process dies, the lock expires after 10 minutes.

**The only cron entry** (hPanel → Advanced → Cron Jobs, "every minute"):

```
cd <HOME>/barangayassist && <PHP_CLI> artisan schedule:run >> /dev/null 2>&1
```

- `<HOME>`: your hosting home folder (`echo ~` over SSH).
- `<PHP_CLI>`: the full path of the **PHP 8.4 CLI** binary on your plan. Confirm it with `<PHP_CLI> -v` before saving the cron entry ([DEPLOYMENT.md](DEPLOYMENT.md#3-information-needed-before-deploying)). Do not guess the path.
- Check it after a minute: `cd <HOME>/barangayassist && <PHP_CLI> artisan schedule:list` shows the entry; submitting a synthetic concern moves it to *For Review* within about a minute.

Do not add a second cron entry that runs `queue:work` directly, and do not run a supervised worker at the same time.

## Monitoring and failed jobs

```bash
<PHP_CLI> artisan queue:failed            # list failed jobs (IDs and job class; no resident text)
<PHP_CLI> artisan queue:retry <uuid>      # retry one after fixing the cause
<PHP_CLI> artisan queue:forget <uuid>     # remove one
<PHP_CLI> artisan barangayassist:classify-pending   # list submitted concerns without an analysis (changes nothing)
```

A failed analysis is also recorded on the concern as `unexpected_error`, and staff classify it manually.

## Deployments and `.env` changes

A worker keeps the settings and code it started with. After an update or a `.env` change: `<PHP_CLI> artisan config:cache` and `<PHP_CLI> artisan queue:restart`. With the cron strategy, each new minute starts a fresh worker anyway; `queue:restart` stops a worker that is still running.

## Development computer

- `php artisan queue:work` in a separate terminal, or `composer dev` (which starts `queue:listen`).
- The development database currently holds **two waiting jobs** (concern IDs 3 and 4). Both concerns are already classified (one For Review, one Resolved), so a worker would skip them and send nothing anywhere. Check again before ever enabling external AI ([AI_SETUP.md](AI_SETUP.md)).
- Never run the scheduler or a worker against the development database while external AI calls are enabled without approval.
