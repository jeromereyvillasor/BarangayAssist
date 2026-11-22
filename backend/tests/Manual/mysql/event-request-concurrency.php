<?php

/*
 * MANUAL VERIFICATION SCRIPT (not part of the automated suite).
 *
 * Event request concurrency and transaction tests on real MySQL, using the TEMPORARY
 * database barangayassist_p7_concurrency only: row locks, simultaneous decisions, stale
 * views, notes, requester updates, partial failures, and the duplicate-submission lock.
 * Simultaneous actors are separate PHP processes with their own connections.
 *
 * Run it through run-concurrency.sh, which exports the overrides (including the database
 * cache store and a temporary uploads folder) and always drops the temporary database.
 * See backend/tests/Manual/README.md.
 *   php event-request-concurrency.php create | run | drop
 *   php event-request-concurrency.php worker <task> <json>   (started by "run")
 *
 * Safety: refuses unless DB_DATABASE is exported as the temporary name, Laravel's configured
 * database and the open connection both match it, and APP_ENV is not production. MySQL
 * credentials come from Laravel's config; none are stored here.
 */

use App\Models\EventRequest;
use App\Models\EventRequestAttachment;
use App\Models\EventRequestHistory;
use App\Models\Role;
use App\Models\User;
use App\Services\EventRequests\EventRequestDecisionService;
use App\Services\EventRequests\EventRequestDuplicateGuard;
use App\Services\EventRequests\EventRequestNoteService;
use App\Services\EventRequests\EventRequestResubmissionService;
use App\Services\EventRequests\EventRequestSubmissionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

const TEMP_DB = 'barangayassist_p7_concurrency';
const LIVE_DB = 'barangayassist_db';

$mode = $argv[1] ?? '';
if (getenv('DB_DATABASE') !== TEMP_DB) {
    fwrite(STDERR, 'Refusing: DB_DATABASE must be exported as '.TEMP_DB."\n");
    exit(2);
}

$backend = dirname(__DIR__, 3);
chdir($backend);
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Safe error output: never the host, port, user, password, DSN, or a stack trace.
// Laravel's console error screen (which prints traces with connection arguments) is
// replaced; database errors are reported by SQLSTATE and MySQL error number only.
function dbErrorCode(Throwable $e): string
{
    $info = $e instanceof PDOException && is_array($e->errorInfo) ? $e->errorInfo : [];
    $state = $info[0] ?? (preg_match('/SQLSTATE\[(\w+)\]/', $e->getMessage(), $m) === 1 ? $m[1] : 'unknown');
    $code = $info[1] ?? (is_int($e->getCode()) && $e->getCode() !== 0 ? $e->getCode() : 'unknown');

    return "SQLSTATE {$state}, MySQL error {$code}";
}
/** Removes Laravel's "(Connection: …, Host: …, Port: …, Database: …, SQL: …)" suffix and any account name. */
function safeMessage(string $message): string
{
    $message = preg_replace('/ \(Connection: .*\)$/s', ' (connection details hidden)', $message);

    return preg_replace("/for user '[^']*'@'[^']*'/", 'for user <hidden>', $message);
}
function failSafely(string $what, Throwable $e): never
{
    fwrite(STDERR, "Could not {$what} (".dbErrorCode($e)."). Connection details are not shown; check that MySQL is running and the account's privileges.\n");
    exit(2);
}
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'Stopped: '.($e instanceof PDOException ? 'database error ('.dbErrorCode($e).')' : get_class($e).': '.safeMessage($e->getMessage()))
        .". No stack trace or connection details are shown.\n");
    exit(2);
});
if (app()->environment('production')) {
    fwrite(STDERR, "Refusing: never run verification scripts with APP_ENV=production.\n");
    exit(2);
}

$cfg = config('database.connections.mysql');
if (config('database.default') !== 'mysql' || $cfg['database'] !== TEMP_DB) {
    fwrite(STDERR, 'Refusing: the configured database is not '.TEMP_DB."\n");
    exit(2);
}

function serverPdo(array $cfg): PDO
{
    try {
        return new PDO("mysql:host={$cfg['host']};port={$cfg['port']}", $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (PDOException $e) {
        failSafely('connect to the MySQL server', $e);
    }
}
function databases(PDO $pdo): array
{
    return $pdo->query("SHOW DATABASES LIKE 'barangayassist%'")->fetchAll(PDO::FETCH_COLUMN);
}

if ($mode === 'create') {
    $pdo = serverPdo($cfg);
    if (in_array(TEMP_DB, databases($pdo), true)) {
        fwrite(STDERR, TEMP_DB." already exists; refusing to reuse it.\n");
        exit(2);
    }
    $pdo->exec('CREATE DATABASE `'.TEMP_DB.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    echo 'created '.TEMP_DB.'; databases now: '.implode(', ', databases($pdo))."\n";
    exit(0);
}

if ($mode === 'drop') {
    $pdo = serverPdo($cfg);
    $name = TEMP_DB;
    if ($name !== 'barangayassist_p7_concurrency' || $name === LIVE_DB || ! in_array($name, databases($pdo), true)) {
        fwrite(STDERR, "Refusing to drop: name check failed.\n");
        exit(2);
    }
    echo 'before drop: '.implode(', ', databases($pdo))."\n";
    $pdo->exec('DROP DATABASE `barangayassist_p7_concurrency`');
    $after = databases($pdo);
    echo 'after drop: '.implode(', ', $after)."\n";
    echo (in_array(LIVE_DB, $after, true) && ! in_array(TEMP_DB, $after, true)) ? "PASS  only the temporary database was dropped\n" : "FAIL  unexpected database list\n";
    exit(0);
}

if (DB::connection()->getDatabaseName() !== TEMP_DB || DB::connection()->getDriverName() !== 'mysql') {
    fwrite(STDERR, 'Refusing: connected to '.DB::connection()->getDatabaseName()."\n");
    exit(2);
}

// Open the temporary-database connection now, so a failure is reported safely.
try {
    DB::connection()->getPdo();
} catch (Throwable $e) {
    failSafely('connect to the temporary database '.TEMP_DB, $e);
}

// ------------------------------------------------------------------ worker mode
if ($mode === 'worker') {
    [$task, $args] = [$argv[2], json_decode($argv[3], true)];
    // Wait for the shared start time so every worker acts at the same moment.
    while (microtime(true) < $args['start_at']) {
        usleep(1000);
    }
    $t0 = microtime(true);
    $result = ['task' => $task, 'ok' => true];
    try {
        match ($task) {
            'hold' => DB::transaction(function () use ($args) {
                EventRequest::whereKey($args['id'])->lockForUpdate()->firstOrFail();
                usleep((int) ($args['hold_seconds'] * 1_000_000));
            }),
            'decide' => app(EventRequestDecisionService::class)->decide(EventRequest::findOrFail($args['id']), User::findOrFail($args['user']), $args['action'], $args['remarks'] ?? null, $args['expected']),
            'note' => app(EventRequestNoteService::class)->add(EventRequest::findOrFail($args['id']), User::findOrFail($args['user']), $args['note']),
            'resubmit' => app(EventRequestResubmissionService::class)->resubmit(EventRequest::findOrFail($args['id']), $args['data'] ?? ['response_note' => 'Concurrent requester update.', 'expected_attendees' => 150], []),
            'holdlock' => (function () use ($args) {
                $lock = Cache::lock($args['key'], 10);
                if (! $lock->get()) {
                    throw new RuntimeException('could not take the lock');
                }
                usleep((int) ($args['hold_seconds'] * 1_000_000));
                $lock->release();
            })(),
            'submit' => app(EventRequestSubmissionService::class)->submit($args['data'], []),
        };
    } catch (ConflictHttpException $e) {
        $result = ['task' => $task, 'ok' => false, 'conflict' => true, 'message' => $e->getMessage()];
    } catch (Throwable $e) {
        $result = ['task' => $task, 'ok' => false, 'error' => class_basename($e), 'message' => substr(safeMessage($e->getMessage()), 0, 160)];
    }
    $result['ms'] = (int) round((microtime(true) - $t0) * 1000);
    echo json_encode($result);
    exit(0);
}

if ($mode !== 'run') {
    fwrite(STDERR, "Unknown mode.\n");
    exit(2);
}

// ------------------------------------------------------------------ run mode
$failed = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $failed;
    if (! $ok) {
        $failed++;
    }
    echo ($ok ? 'PASS  ' : 'FAIL  ').$label.($detail === '' ? '' : "  [{$detail}]")."\n";
}

/** Starts one worker process per actor at the same instant and returns their results in order. */
function simultaneously(array $actors, float $delay = 2.5): array
{
    global $argv;
    $start = microtime(true) + $delay;
    $procs = [];
    foreach ($actors as $i => [$task, $args]) {
        $args['start_at'] = $start + ($args['offset'] ?? 0);
        $cmd = [PHP_BINARY, __FILE__, 'worker', $task, json_encode($args)];
        $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], getcwd());
    }
    $out = [];
    foreach ($procs as $i => $proc) {
        $stdout = stream_get_contents($pipes[$i][1]);
        $stderr = stream_get_contents($pipes[$i][2]);
        proc_close($proc);
        $out[$i] = json_decode($stdout, true) ?? ['ok' => false, 'error' => 'no output', 'message' => trim($stderr)];
    }

    return $out;
}

$submission = app(EventRequestSubmissionService::class);
$n = 0;
function data(string $title, string $phone = '09171234567'): array
{
    return [
        'barangay_id' => 28, 'organizer_name' => 'Concurrency Test Organizer', 'contact_number' => $phone, 'contact_email' => null,
        'event_title' => $title, 'event_type' => 'Sports or recreational activity', 'event_type_other' => null,
        'purpose' => 'Concurrency test record in the temporary database only.', 'proposed_date' => today()->addDays(10)->toDateString(),
        'proposed_start_time' => '08:00', 'proposed_end_time' => '17:00', 'proposed_venue' => 'Test venue', 'expected_attendees' => 120,
    ];
}
function latestId(int $id): int
{
    return (int) EventRequestHistory::where('event_request_id', $id)->max('history_id');
}
function newRequest(string $title): EventRequest
{
    global $submission;

    return $submission->submit(data($title, '0917'.str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT)), []);
}

echo 'MySQL '.DB::selectOne('SELECT VERSION() v')->v.', isolation '.DB::selectOne('SELECT @@transaction_isolation i')->i.', innodb_lock_wait_timeout '.DB::selectOne('SELECT @@innodb_lock_wait_timeout t')->t."s\n";
echo 'Connected database: '.DB::connection()->getDatabaseName().', cache store: '.config('cache.default')."\n\n";
if (config('cache.default') !== 'database') {
    fwrite(STDERR, "Refusing: the duplicate lock must be tested with the database cache store.\n");
    exit(2);
}

Artisan::call('migrate', ['--force' => true]);
Artisan::call('db:seed', ['--force' => true]);
$migrationFiles = count(glob(base_path('database/migrations/*.php')));
check("temporary database migrated ({$migrationFiles} migrations) and seeded", DB::table('migrations')->count() === $migrationFiles && DB::table('barangays')->count() === 36);
$roleId = Role::where('role_key', 'authorized_personnel')->value('role_id');
$r1 = User::create(['role_id' => $roleId, 'full_name' => 'Concurrency Reviewer One', 'email' => 'one@concurrency.test', 'password_hash' => bin2hex(random_bytes(8)), 'account_status' => 'active']);
$r2 = User::create(['role_id' => $roleId, 'full_name' => 'Concurrency Reviewer Two', 'email' => 'two@concurrency.test', 'password_hash' => bin2hex(random_bytes(8)), 'account_status' => 'active']);

// ---------------------------------------------------------------- 1. lockForUpdate blocks
$req = newRequest('Lock wait request');
[$hold, $decide] = simultaneously([
    ['hold', ['id' => $req->event_request_id, 'hold_seconds' => 2.0]],
    ['decide', ['id' => $req->event_request_id, 'user' => $r1->user_id, 'action' => 'start_review', 'expected' => latestId($req->event_request_id), 'offset' => 0.3]],
]);
check('1. a decision waits while another transaction holds the row lock', $decide['ok'] && $decide['ms'] >= 1500, "decision took {$decide['ms']} ms while the lock was held for 2000 ms");
check('   the waiting decision then completes correctly', $req->fresh()->status === 'for_review' && EventRequestHistory::where('event_request_id', $req->event_request_id)->count() === 2);

// ---------------------------------------------------------------- 2. simultaneous decisions
$rounds = ['one_wins' => 0, 'detail' => []];
for ($i = 1; $i <= 10; $i++) {
    $req = newRequest("Simultaneous decisions {$i}");
    $expected = latestId($req->event_request_id);
    [$a, $b] = simultaneously([
        ['decide', ['id' => $req->event_request_id, 'user' => $r1->user_id, 'action' => 'approve', 'remarks' => 'Approved by reviewer one.', 'expected' => $expected]],
        ['decide', ['id' => $req->event_request_id, 'user' => $r2->user_id, 'action' => 'reject', 'remarks' => 'Rejected by reviewer two.', 'expected' => $expected]],
    ], 2.0);
    $winners = (int) $a['ok'] + (int) $b['ok'];
    $loserConflict = ($a['ok'] && ($b['conflict'] ?? false)) || ($b['ok'] && ($a['conflict'] ?? false));
    $final = $req->fresh()->status;
    $history = EventRequestHistory::where('event_request_id', $req->event_request_id)->count();
    $consistent = $winners === 1 && $loserConflict && $history === 2 && $final === ($a['ok'] ? 'approved' : 'rejected');
    $rounds['one_wins'] += (int) $consistent;
    $rounds['detail'][] = ($a['ok'] ? 'approve' : 'reject')." won ({$a['ms']}/{$b['ms']} ms)";
}
check('2. two reviewers deciding at the same moment: exactly one decision is recorded, the other gets 409 (10 of 10 rounds)', $rounds['one_wins'] === 10, implode('; ', array_slice($rounds['detail'], 0, 4)).' …');

// ---------------------------------------------------------------- 3. stale expected_history_id
$req = newRequest('Stale view request');
$seen = latestId($req->event_request_id);
app(EventRequestNoteService::class)->add($req, $r2, 'A note added after the first reviewer opened the page.');
[$stale] = simultaneously([['decide', ['id' => $req->event_request_id, 'user' => $r1->user_id, 'action' => 'approve', 'expected' => $seen]]], 1.5);
check('3. a decision based on an outdated view is refused with 409', ! $stale['ok'] && ($stale['conflict'] ?? false) && $req->fresh()->status === 'submitted', $stale['message'] ?? '');

// ---------------------------------------------------------------- 4. note and decision at the same moment
$ok4 = 0;
$outcomes = [];
for ($i = 1; $i <= 10; $i++) {
    $req = newRequest("Note and decision {$i}");
    $expected = latestId($req->event_request_id);
    [$note, $decision] = simultaneously([
        ['note', ['id' => $req->event_request_id, 'user' => $r2->user_id, 'note' => "Concurrent note {$i}"]],
        ['decide', ['id' => $req->event_request_id, 'user' => $r1->user_id, 'action' => 'approve', 'expected' => $expected]],
    ], 2.0);
    $entries = EventRequestHistory::where('event_request_id', $req->event_request_id)->orderBy('history_id')->pluck('decision')->all();
    $status = $req->fresh()->status;
    // Valid outcomes: decision first then note (both succeed), or note first and the decision refused as stale.
    $valid = $note['ok'] && (
        ($decision['ok'] && $entries === ['submitted', 'approved', 'internal_note'] && $status === 'approved')
        || (! $decision['ok'] && ($decision['conflict'] ?? false) && $entries === ['submitted', 'internal_note'] && $status === 'submitted')
    );
    $ok4 += (int) $valid;
    $outcomes[] = $decision['ok'] ? 'decision first' : 'note first (decision 409)';
}
check('4. a note and a decision at the same moment never produce a decision on a stale view (10 of 10 rounds)', $ok4 === 10, implode(', ', array_count_values($outcomes) ? array_map(fn ($k, $v) => "{$k}: {$v}", array_keys(array_count_values($outcomes)), array_count_values($outcomes)) : []));

// ---------------------------------------------------------------- 5. requester update and rejection at the same moment
$ok5 = 0;
$outcomes = [];
for ($i = 1; $i <= 10; $i++) {
    $req = newRequest("Update and rejection {$i}");
    app(EventRequestDecisionService::class)->decide($req, $r1, 'request_revision', 'Please attach the endorsement letter.', latestId($req->event_request_id));
    $expected = latestId($req->event_request_id);
    [$update, $reject] = simultaneously([
        ['resubmit', ['id' => $req->event_request_id]],
        ['decide', ['id' => $req->event_request_id, 'user' => $r2->user_id, 'action' => 'reject', 'remarks' => 'No longer possible on that date.', 'expected' => $expected]],
    ], 2.0);
    $status = $req->fresh()->status;
    $valid = ((int) $update['ok'] + (int) $reject['ok']) === 1
        && (($update['ok'] && $status === 'for_review' && ($reject['conflict'] ?? false)) || ($reject['ok'] && $status === 'rejected' && ($update['conflict'] ?? false)))
        && EventRequestHistory::where('event_request_id', $req->event_request_id)->count() === 3;
    $ok5 += (int) $valid;
    $outcomes[] = $update['ok'] ? 'update first' : 'rejection first';
}
check('5. a requester update and a rejection at the same moment: exactly one applies, the other gets 409 (10 of 10 rounds)', $ok5 === 10, implode(', ', array_map(fn ($k, $v) => "{$k}: {$v}", array_keys(array_count_values($outcomes)), array_count_values($outcomes))));

// ---------------------------------------------------------------- 6. partial failures roll back
$disk = Storage::disk(config('barangayassist.uploads.disk'));
$tmp = sys_get_temp_dir();
$png = $tmp.'/p7c-'.bin2hex(random_bytes(4)).'.png';
$i = imagecreatetruecolor(120, 80);
imagepng($i, $png);
$bad = $tmp.'/p7c-'.bin2hex(random_bytes(4)).'.pdf';
file_put_contents($bad, "%PDF-1.4\n<< /S /JavaScript /JS (x) >>\n%%EOF\n");
$before = [EventRequest::count(), EventRequestHistory::count(), EventRequestAttachment::count(), count($disk->allFiles())];
try {
    $submission->submit(data('Partial failure submission', '09180000001'), [new UploadedFile($png, 'venue.png', 'image/png', null, true), new UploadedFile($bad, 'script.pdf', 'application/pdf', null, true)]);
    $threw = false;
} catch (Throwable) {
    $threw = true;
}
check('6a. a submission whose second document is refused leaves no request, history, attachment, or file', $threw && $before === [EventRequest::count(), EventRequestHistory::count(), EventRequestAttachment::count(), count($disk->allFiles())]);

$req = newRequest('Partial failure decision');
$beforeHistory = EventRequestHistory::where('event_request_id', $req->event_request_id)->count();
try {
    // Remarks longer than a MySQL TEXT column make the history insert fail after the status update.
    app(EventRequestDecisionService::class)->decide($req, $r1, 'approve', str_repeat('x', 70000), latestId($req->event_request_id));
    $threw = false;
} catch (Throwable) {
    $threw = true;
}
check('6b. a decision whose history entry fails rolls back the status change too', $threw && $req->fresh()->status === 'submitted' && EventRequestHistory::where('event_request_id', $req->event_request_id)->count() === $beforeHistory);

$req = newRequest('Partial failure update');
app(EventRequestDecisionService::class)->decide($req, $r1, 'request_revision', 'Please attach the endorsement letter.', latestId($req->event_request_id));
$filesBefore = count($disk->allFiles());
$historyBefore = EventRequestHistory::where('event_request_id', $req->event_request_id)->count();
try {
    app(EventRequestResubmissionService::class)->resubmit($req, ['response_note' => 'Update with a refused document.', 'expected_attendees' => 200], [new UploadedFile($png, 'venue.png', 'image/png', null, true), new UploadedFile($bad, 'script.pdf', 'application/pdf', null, true)]);
    $threw = false;
} catch (Throwable) {
    $threw = true;
}
$fresh = $req->fresh();
check('6c. an update whose second document is refused changes nothing and leaves no file', $threw && $fresh->status === 'for_revision' && $fresh->expected_attendees === 120
    && EventRequestHistory::where('event_request_id', $req->event_request_id)->count() === $historyBefore && count($disk->allFiles()) === $filesBefore);
@unlink($png);
@unlink($bad);

// ---------------------------------------------------------------- 7. duplicate submission race
$created = [];
$refusedTotal = 0;
$otherTotal = 0;
for ($round = 1; $round <= 3; $round++) {
    $title = "Duplicate race round {$round}";
    $phone = '0918000010'.$round;
    $results = simultaneously(array_fill(0, 8, ['submit', ['data' => data($title, $phone)]]), 3.0);
    $created[] = EventRequest::where('event_title', $title)->count();
    $refused = count(array_filter($results, fn ($r) => ! $r['ok'] && ($r['error'] ?? '') === 'ValidationException'));
    $others = count(array_filter($results, fn ($r) => ! $r['ok'] && ($r['error'] ?? '') !== 'ValidationException'));
    $refusedTotal += $refused;
    $otherTotal += $others;
    echo "      round {$round}: 8 identical submissions at once → {$created[$round - 1]} created, {$refused} refused as duplicates, {$others} other errors\n";
}
check('7. eight identical submissions at the same instant: exactly one created, seven refused as duplicates (3 of 3 rounds)', $created === [1, 1, 1] && $refusedTotal === 21, 'created per round: '.implode(', ', $created)."; refused: {$refusedTotal}; other errors: {$otherTotal}");

// ---------------------------------------------------------------- 8. simultaneous updates to the same new details
$ok8 = 0;
$detail8 = [];
for ($round = 1; $round <= 3; $round++) {
    $phone = '0918000020'.$round;
    $a = $submission->submit(data("Update race A {$round}", $phone), []);
    $b = $submission->submit(data("Update race B {$round}", $phone), []);
    foreach ([$a, $b] as $r) {
        app(EventRequestDecisionService::class)->decide($r, $r1, 'request_revision', 'Please choose the final event name.', latestId($r->event_request_id));
    }
    $target = ['response_note' => 'Using the final event name.', 'event_title' => "Final shared title {$round}", 'proposed_date' => today()->addDays(25)->toDateString()];
    [$ua, $ub] = simultaneously([
        ['resubmit', ['id' => $a->event_request_id, 'data' => $target]],
        ['resubmit', ['id' => $b->event_request_id, 'data' => $target]],
    ], 2.5);
    $withTitle = EventRequest::where('event_title', $target['event_title'])->count();
    $applied = (int) $ua['ok'] + (int) $ub['ok'];
    $refused = (int) (! $ua['ok'] && ($ua['error'] ?? '') === 'ValidationException') + (int) (! $ub['ok'] && ($ub['error'] ?? '') === 'ValidationException');
    $loser = $ua['ok'] ? $b : $a;
    $ok8 += (int) ($withTitle === 1 && $applied === 1 && $refused === 1 && $loser->fresh()->status === 'for_revision');
    $detail8[] = "round {$round}: {$applied} applied, {$refused} refused";
}
check('8. two requests updated at the same instant to the same title and date: one applies, the other is refused as a duplicate (3 of 3 rounds)', $ok8 === 3, implode('; ', $detail8));

// ---------------------------------------------------------------- 9. a submission and an update racing for the same details
$ok9 = 0;
$detail9 = [];
for ($round = 1; $round <= 3; $round++) {
    $phone = '0918000030'.$round;
    $existing = $submission->submit(data("Mixed race original {$round}", $phone), []);
    app(EventRequestDecisionService::class)->decide($existing, $r1, 'request_revision', 'Please rename the event.', latestId($existing->event_request_id));
    $title = "Mixed race target {$round}";
    [$update, $new] = simultaneously([
        ['resubmit', ['id' => $existing->event_request_id, 'data' => ['response_note' => 'Renaming the event as asked.', 'event_title' => $title]]],
        ['submit', ['data' => data($title, $phone)]],
    ], 2.5);
    $ok9 += (int) (EventRequest::where('event_title', $title)->count() === 1 && ((int) $update['ok'] + (int) $new['ok']) === 1);
    $detail9[] = $update['ok'] ? 'update won' : 'submission won';
}
check('9. a new submission and an update racing for the same details: exactly one wins (3 of 3 rounds)', $ok9 === 3, implode(', ', $detail9));

// ---------------------------------------------------------------- 10. lock timeout and 11. unrelated submissions
$title = 'Lock timeout request';
$phone = '09180000401';
$key = EventRequestDuplicateGuard::lockKey($phone, today()->addDays(10)->toDateString(), $title);
[$holder, $blocked, $unrelated] = simultaneously([
    ['holdlock', ['key' => $key, 'hold_seconds' => 7.0]],
    ['submit', ['data' => data($title, $phone), 'offset' => 0.3]],
    ['submit', ['data' => data('Unrelated request during the hold', $phone), 'offset' => 0.3]],
], 2.5);
check('10. a submission blocked by a held lock waits about 5 s, then gets 409 and creates nothing', ! $blocked['ok'] && ($blocked['conflict'] ?? false) && $blocked['ms'] >= 4500 && $blocked['ms'] < 7000 && EventRequest::where('event_title', $title)->count() === 0, "waited {$blocked['ms']} ms: ".($blocked['message'] ?? ''));
check('11. an unrelated submission is not delayed by the held lock', $unrelated['ok'] && $unrelated['ms'] < 1500, "took {$unrelated['ms']} ms");
[$after] = simultaneously([['submit', ['data' => data($title, $phone)]]], 1.5);
check('    the same submission succeeds once the lock is released', $after['ok'] && EventRequest::where('event_title', $title)->count() === 1);
check('    no duplicate locks are left behind', DB::table('cache_locks')->count() === 0, DB::table('cache_locks')->count().' lock rows');

// ---------------------------------------------------------------- 12. no orphaned records or files
$orphanHistory = EventRequestHistory::whereNotIn('event_request_id', EventRequest::query()->select('event_request_id'))->count();
$withoutHistory = EventRequest::whereDoesntHave('history')->count();
$paths = EventRequestAttachment::pluck('file_path')->all();
$files = $disk->allFiles();
check('12. no orphaned history, requests without history, attachment rows without files, or files without rows', $orphanHistory === 0 && $withoutHistory === 0 && array_diff($paths, $files) === [] && array_diff($files, $paths) === [], "history orphans {$orphanHistory}, requests without history {$withoutHistory}, rows ".count($paths).', files '.count($files));

echo "\n".($failed === 0 ? 'All MySQL concurrency checks passed.' : "{$failed} check(s) FAILED.")."\n";
exit($failed === 0 ? 0 : 1);
