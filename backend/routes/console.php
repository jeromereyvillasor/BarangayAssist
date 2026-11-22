<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Queue processing on shared hosting without a permanent worker
 * (docs/QUEUE_CONFIGURATION.md). The host runs "php artisan schedule:run" from
 * cron every minute; this starts one short-lived worker that processes the
 * waiting jobs and exits after at most 50 seconds.
 *
 * - withoutOverlapping: a cache lock (database cache store) prevents a second
 *   worker while one is still running; the lock expires after 10 minutes if a
 *   process dies without releasing it.
 * - Jobs set their own attempts, backoff, and timeout (ClassifyConcern: 2 attempts,
 *   AI timeout + 15 s). The database queue reserves each job for one worker only,
 *   and DB_QUEUE_RETRY_AFTER (90 s) stays above the job timeout.
 * - Failed jobs are kept in failed_jobs (php artisan queue:failed).
 *
 * Where a supervised "php artisan queue:work" runs instead, do not also add the cron.
 */
Schedule::command('queue:work database --queue=default --stop-when-empty --max-time=50 --sleep=1 --no-interaction')
    ->name('process-queued-jobs')
    ->everyMinute()
    ->withoutOverlapping(10);
