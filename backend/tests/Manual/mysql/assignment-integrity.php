<?php

/*
 * MANUAL VERIFICATION SCRIPT (not part of the automated suite).
 *
 * Assignment integrity on real MySQL (REQUIREMENTS_SPECIFICATION.md D9), using the
 * TEMPORARY database barangayassist_p8_assignment only:
 *   A. migration M2 (2026_11_21_100001_add_current_assignment_guard_to_assignments):
 *      refusal when duplicates exist, the VIRTUAL generated column and unique index,
 *      history rows, the cascading foreign key, idempotent re-runs, and an exact rollback;
 *   B. concurrency: row locks, simultaneous assignments of one concern, simultaneous raw
 *      inserts, account / membership / office / reviewer deactivation racing an
 *      assignment (both orders), simultaneous status updates, and deadlock freedom.
 *      Since automatic routing (Phase 8), each fixture office routes its own category
 *      (one active municipality-wide rule per category) and assignments go to that office.
 * Simultaneous actors are separate PHP processes with their own connections.
 *
 * Run it through run-assignment-integrity.sh, which exports the overrides and always
 * drops the temporary database. See backend/tests/Manual/README.md.
 *   php assignment-integrity.php create | run | drop
 *   php assignment-integrity.php worker <task> <json>   (started by "run")
 *
 * Safety: refuses unless DB_DATABASE is exported as the temporary name, Laravel's
 * configured database and the open connection both match it, and APP_ENV is not
 * production. MySQL credentials come from Laravel's config; none are stored here.
 */

use App\Models\AiClassification;
use App\Models\Assignment;
use App\Models\Concern;
use App\Models\ConcernCategory;
use App\Models\ConcernStatusHistory;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\Role;
use App\Models\RoutingDestination;
use App\Models\User;
use App\Services\Concerns\ConcernReviewService;
use App\Services\Concerns\ConcernStatusService;
use App\Services\Concerns\ConcernSubmissionService;
use App\Services\RoutingConfigurationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

const TEMP_DB = 'barangayassist_p8_assignment';
const LIVE_DB = 'barangayassist_db';
const MIGRATION = '2026_11_21_100001_add_current_assignment_guard_to_assignments';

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
    if ($name !== 'barangayassist_p8_assignment' || $name === LIVE_DB || ! in_array($name, databases($pdo), true)) {
        fwrite(STDERR, "Refusing to drop: name check failed.\n");
        exit(2);
    }
    echo 'before drop: '.implode(', ', databases($pdo))."\n";
    $pdo->exec('DROP DATABASE `barangayassist_p8_assignment`');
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
    if ($task === 'assign_slow') {
        // Keeps the review transaction open (all its locks taken) just before the insert.
        Assignment::creating(fn () => usleep((int) ($args['hold_seconds'] * 1_000_000)));
    }
    while (microtime(true) < $args['start_at']) {
        usleep(1000);
    }
    $t0 = microtime(true);
    $result = ['task' => $task, 'ok' => true];
    $review = fn () => app(ConcernReviewService::class)->review(Concern::findOrFail($args['concern']), User::findOrFail($args['reviewer']), [
        'ai_id' => $args['ai_id'], 'category_id' => $args['category'], 'office_id' => $args['office'], 'personnel_id' => $args['personnel'],
    ]);
    try {
        match ($task) {
            'hold' => DB::transaction(function () use ($args) {
                Concern::whereKey($args['concern'])->lockForUpdate()->firstOrFail();
                usleep((int) ($args['hold_seconds'] * 1_000_000));
            }),
            'assign', 'assign_slow' => $review(),
            'raw_insert' => DB::table('assignments')->insert([
                'concern_id' => $args['concern'], 'assigned_personnel_id' => $args['personnel'], 'confirmed_by' => $args['reviewer'], 'is_current' => true,
            ]),
            // An administrator's change held open in a transaction (the row stays locked).
            'deactivate_slow' => DB::transaction(function () use ($args) {
                DB::table($args['table'])->where($args['key'], $args['id'])->update([$args['column'] => $args['value']]);
                usleep((int) ($args['hold_seconds'] * 1_000_000));
            }),
            // The same change as the admin pages make it (one autocommitted UPDATE).
            'deactivate' => DB::table($args['table'])->where($args['key'], $args['id'])->update([$args['column'] => $args['value']]),
            'status' => app(ConcernStatusService::class)->update(Concern::findOrFail($args['concern']), User::findOrFail($args['user']), [
                'status' => $args['status'], 'expected_status' => $args['expected'], 'remarks' => $args['remarks'] ?? null,
            ]),
        };
    } catch (ConflictHttpException $e) {
        $result = ['task' => $task, 'ok' => false, 'conflict' => true, 'message' => $e->getMessage()];
    } catch (UniqueConstraintViolationException $e) {
        $result = ['task' => $task, 'ok' => false, 'unique' => true, 'message' => substr(safeMessage($e->getMessage()), 0, 120)];
    } catch (ValidationException $e) {
        $result = ['task' => $task, 'ok' => false, 'validation' => true, 'message' => collect($e->errors())->flatten()->first()];
    } catch (AccessDeniedHttpException $e) {
        $result = ['task' => $task, 'ok' => false, 'forbidden' => true, 'message' => $e->getMessage()];
    } catch (Throwable $e) {
        $result = ['task' => $task, 'ok' => false, 'error' => class_basename($e), 'message' => substr(safeMessage($e->getMessage()), 0, 200)];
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
function simultaneously(array $actors, float $delay = 2.0): array
{
    $start = microtime(true) + $delay;
    $procs = [];
    $pipes = [];
    foreach ($actors as $i => [$task, $args]) {
        $args['start_at'] = $start + ($args['offset'] ?? 0);
        $procs[$i] = proc_open([PHP_BINARY, __FILE__, 'worker', $task, json_encode($args)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], getcwd());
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
function artisan(string $command, array $args = []): array
{
    try {
        $code = Artisan::call($command, $args + ['--force' => true]);

        return [$code, trim(Artisan::output())];
    } catch (Throwable $e) {
        return [1, get_class($e).': '.safeMessage($e->getMessage())];
    }
}
function createTable(): string
{
    return preg_replace('/ AUTO_INCREMENT=\d+/', '', DB::selectOne('SHOW CREATE TABLE `assignments`')->{'Create Table'});
}
function rows(): array
{
    return DB::table('assignments')->orderBy('assignment_id')->get(['assignment_id', 'concern_id', 'assigned_personnel_id', 'confirmed_by', 'remarks', 'is_current', 'assigned_at'])->map(fn ($r) => (array) $r)->all();
}
function migrationRecorded(): bool
{
    return DB::table('migrations')->where('migration', MIGRATION)->exists();
}
function maxCurrentPerConcern(): int
{
    return (int) (DB::selectOne('SELECT MAX(c) m FROM (SELECT COUNT(*) c FROM assignments WHERE is_current = 1 GROUP BY concern_id) t')->m ?? 0);
}

echo 'MySQL '.DB::selectOne('SELECT VERSION() v')->v.', isolation '.DB::selectOne('SELECT @@transaction_isolation i')->i.', innodb_lock_wait_timeout '.DB::selectOne('SELECT @@innodb_lock_wait_timeout t')->t."s\n";
echo 'Connected database: '.DB::connection()->getDatabaseName()."\n\n";

// ================================================================== A. migration M2
echo "--- A. migration M2 ---\n";
$files = collect(glob(base_path('database/migrations/*.php')))->map(fn ($f) => 'database/migrations/'.basename($f));
$baseline = $files->reject(fn ($f) => str_contains($f, MIGRATION))->values()->all();
[$code, $out] = artisan('migrate', ['--path' => $baseline]);
check('A1. every other migration runs first (batch 1)', $code === 0 && DB::table('migrations')->count() === count($baseline) && ! migrationRecorded(), $out);
Artisan::call('db:seed', ['--force' => true]);
$schemaBefore = createTable();

// Fixtures in the temporary database only.
$role = fn (string $key) => Role::where('role_key', $key)->value('role_id');
$user = fn (string $name, string $roleKey) => User::create(['role_id' => $role($roleKey), 'full_name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@p8.test', 'password_hash' => bin2hex(random_bytes(8)), 'account_status' => 'active']);
$reviewer1 = $user('Integrity Reviewer One', 'authorized_personnel');
$reviewer2 = $user('Integrity Reviewer Two', 'authorized_personnel');
$infrastructure = ConcernCategory::where('category_name', 'Infrastructure')->value('category_id');
$office = Office::create(['office_name' => 'Integrity Test Office']);
RoutingDestination::create(['category_id' => $infrastructure, 'office_id' => $office->office_id]);
$person = fn (string $name, ?Office $in = null) => Personnel::create(['user_id' => $user($name, 'assigned_personnel')->user_id, 'office_id' => ($in ?? $office)->office_id, 'position' => 'Integrity test worker']);
$p1 = $person('Integrity Worker One');
$p2 = $person('Integrity Worker Two');
$submission = app(ConcernSubmissionService::class);
$newConcern = fn () => $submission->submit(['barangay_id' => 28, 'submitter_name' => 'Integrity Test Resident', 'contact_number' => '09171234567', 'contact_email' => null, 'location' => 'Temporary database only', 'description' => 'Integrity test concern in the temporary database only.'], null);
$aiId = fn (Concern $c) => AiClassification::where('concern_id', $c->concern_id)->max('ai_id');
// Automatic routing (Phase 8): the category decides the office, and each category has one
// active municipality-wide rule, so every fixture office routes a category of its own.
$assignArgs = fn (Concern $c, Personnel $p, User $r, ?int $category = null) => ['concern' => $c->concern_id, 'reviewer' => $r->user_id, 'ai_id' => $aiId($c), 'category' => $category ?? $infrastructure, 'office' => $p->office_id, 'personnel' => $p->personnel_id];
$raceCategories = ['account' => 'Sanitation', 'membership' => 'Environment', 'office' => 'Public Safety'];

$dup = $newConcern();
foreach ([true, true] as $current) {
    DB::table('assignments')->insert(['concern_id' => $dup->concern_id, 'assigned_personnel_id' => $p1->personnel_id, 'confirmed_by' => $reviewer1->user_id, 'is_current' => $current]);
}
$rowsBefore = rows();
[$code, $out] = artisan('migrate');
check('A2. with a duplicate current assignment, M2 refuses and names the concern', $code !== 0 && str_contains($out, "concern_id: {$dup->concern_id}") && str_contains($out, 'Nothing was changed'), substr($out, 0, 200));
check('    nothing changed: schema, rows, and migration record', createTable() === $schemaBefore && rows() === $rowsBefore && ! migrationRecorded());

DB::table('assignments')->where('assignment_id', $rowsBefore[0]['assignment_id'])->update(['is_current' => false]);
[$code, $out] = artisan('migrate');
check('A3. after the duplicate is corrected, M2 applies (batch 2)', $code === 0 && (int) DB::table('migrations')->where('migration', MIGRATION)->value('batch') === 2, $out);
$column = DB::selectOne("SELECT COLUMN_TYPE, EXTRA, GENERATION_EXPRESSION FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'assignments' AND column_name = 'current_concern_id'");
check('    current_concern_id is a VIRTUAL generated int unsigned column', $column && $column->COLUMN_TYPE === 'int unsigned' && $column->EXTRA === 'VIRTUAL GENERATED' && str_contains(strtolower($column->GENERATION_EXPRESSION), 'if'), json_encode($column));
$index = DB::select("SELECT NON_UNIQUE, COLUMN_NAME FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'assignments' AND index_name = 'uq_assignments_current_concern'");
check('    uq_assignments_current_concern is a unique index on that column', count($index) === 1 && (int) $index[0]->NON_UNIQUE === 0 && $index[0]->COLUMN_NAME === 'current_concern_id');
$fk = DB::selectOne("SELECT UPDATE_RULE, DELETE_RULE FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND constraint_name = 'fk_assignments_concern'");
check('    fk_assignments_concern is unchanged (ON UPDATE / ON DELETE CASCADE)', $fk && $fk->UPDATE_RULE === 'CASCADE' && $fk->DELETE_RULE === 'CASCADE');
check('    existing rows unchanged by the migration', array_map(fn ($r) => [$r['assignment_id'], $r['is_current']], rows()) === array_map(fn ($r) => [$r['assignment_id'], $r['assignment_id'] === $rowsBefore[0]['assignment_id'] ? 0 : 1], $rowsBefore));

try {
    DB::table('assignments')->insert(['concern_id' => $dup->concern_id, 'assigned_personnel_id' => $p2->personnel_id, 'confirmed_by' => $reviewer1->user_id, 'is_current' => true]);
    check('A4. a second current assignment is refused by MySQL', false);
} catch (UniqueConstraintViolationException $e) {
    check('A4. a second current assignment is refused by MySQL (1062)', str_contains($e->getMessage(), '1062'));
}
foreach (range(1, 3) as $_) {
    DB::table('assignments')->insert(['concern_id' => $dup->concern_id, 'assigned_personnel_id' => $p2->personnel_id, 'confirmed_by' => $reviewer1->user_id, 'is_current' => false]);
}
check('A5. historical (not current) rows are unlimited', Assignment::where('concern_id', $dup->concern_id)->count() === 5 && maxCurrentPerConcern() === 1);

$cascade = DB::table('concerns')->insertGetId(['reference_no' => 'BA-C-2026-CASCADE1', 'barangay_id' => 28, 'submitter_name' => 'Cascade Test', 'contact_number' => '09170000000', 'location' => 'Temporary', 'description' => 'Cascade test record.', 'status' => 'assigned'], 'concern_id');
DB::table('assignments')->insert(['concern_id' => $cascade, 'assigned_personnel_id' => $p1->personnel_id, 'confirmed_by' => $reviewer1->user_id, 'is_current' => true]);
DB::table('concerns')->where('concern_id', $cascade)->delete();
check('A6. the cascading delete still works with the virtual column', DB::table('assignments')->where('concern_id', $cascade)->doesntExist());

[$code, $out] = artisan('migrate');
$migration = require base_path('database/migrations/'.MIGRATION.'.php');
$migration->up();
check('A7. re-running is harmless (nothing to migrate; up() again keeps one index)', $code === 0 && count(DB::select("SHOW INDEX FROM assignments WHERE Key_name = 'uq_assignments_current_concern'")) === 1);

$rowsGuarded = rows();
[$code, $out] = artisan('migrate:rollback', ['--step' => 1]);
check('A8. rollback restores the exact earlier schema', $code === 0 && createTable() === $schemaBefore && ! migrationRecorded(), $out);
check('    rollback keeps every assignment row', rows() === $rowsGuarded);
[$code, $out] = artisan('migrate');
check('A9. migrating again restores the guard', $code === 0 && migrationRecorded() && count(DB::select("SHOW INDEX FROM assignments WHERE Key_name = 'uq_assignments_current_concern'")) === 1, $out);

// ================================================================== B. concurrency
echo "\n--- B. concurrency ---\n";
$c = $newConcern();
[$hold, $assign] = simultaneously([
    ['hold', ['concern' => $c->concern_id, 'hold_seconds' => 2.0]],
    ['assign', [...$assignArgs($c, $p1, $reviewer1), 'offset' => 0.3]],
]);
check('B1. an assignment waits while another transaction holds the concern lock, then completes', $assign['ok'] && $assign['ms'] >= 1500 && $c->fresh()->status === 'assigned', "assignment took {$assign['ms']} ms");

$consistent = 0;
$detail = [];
for ($i = 1; $i <= 10; $i++) {
    $c = $newConcern();
    [$a, $b] = simultaneously([
        ['assign', $assignArgs($c, $p1, $reviewer1)],
        ['assign', $assignArgs($c, $p2, $reviewer2)],
    ]);
    $winners = (int) $a['ok'] + (int) $b['ok'];
    $loser = $a['ok'] ? $b : $a;
    $assigned = Assignment::where('concern_id', $c->concern_id)->get();
    $publicAssigned = ConcernStatusHistory::where('concern_id', $c->concern_id)->where('new_status', 'assigned')->count();
    $ok = $winners === 1 && ($loser['conflict'] ?? false) && $loser['message'] === ConcernReviewService::ALREADY_ASSIGNED
        && $assigned->count() === 1 && $assigned[0]->is_current && $publicAssigned === 1 && $c->fresh()->status === 'assigned';
    $consistent += (int) $ok;
    $detail[] = ($a['ok'] ? 'one' : 'two')." won ({$a['ms']}/{$b['ms']} ms)";
}
check('B2. two reviewers assigning one concern at the same moment: one assignment, the other gets 409 (10 of 10 rounds)', $consistent === 10, implode('; ', array_slice($detail, 0, 4)).' ...');

$consistent = 0;
for ($i = 1; $i <= 10; $i++) {
    $c = $newConcern();
    [$a, $b] = simultaneously([
        ['raw_insert', ['concern' => $c->concern_id, 'personnel' => $p1->personnel_id, 'reviewer' => $reviewer1->user_id]],
        ['raw_insert', ['concern' => $c->concern_id, 'personnel' => $p2->personnel_id, 'reviewer' => $reviewer2->user_id]],
    ], 1.5);
    $loser = $a['ok'] ? $b : $a;
    $consistent += (int) ((int) $a['ok'] + (int) $b['ok'] === 1 && ($loser['unique'] ?? false) && Assignment::where('concern_id', $c->concern_id)->where('is_current', true)->count() === 1);
}
check('B3. two raw inserts bypassing the application at the same moment: MySQL keeps one (10 of 10 rounds)', $consistent === 10);

// Deactivation committed while the assignment waits for the lock: the assignment must see it.
$races = [
    'account' => fn (Personnel $p) => ['table' => 'users', 'key' => 'user_id', 'id' => $p->user_id, 'column' => 'account_status', 'value' => 'inactive', 'expect' => "The selected personnel's account is not active."],
    'membership' => fn (Personnel $p) => ['table' => 'personnel', 'key' => 'personnel_id', 'id' => $p->personnel_id, 'column' => 'status', 'value' => 'inactive', 'expect' => 'The selected personnel record is inactive.'],
    'office' => fn (Personnel $p) => ['table' => 'offices', 'key' => 'office_id', 'id' => $p->office_id, 'column' => 'status', 'value' => 'inactive', 'expect' => "The selected personnel's office is inactive."],
];
foreach ($races as $label => $target) {
    $raceOffice = Office::create(['office_name' => "Race Office {$label}"]);
    $raceCategory = ConcernCategory::where('category_name', $raceCategories[$label])->value('category_id');
    RoutingDestination::create(['category_id' => $raceCategory, 'office_id' => $raceOffice->office_id]);
    $worker = $person("Race Worker {$label} first", $raceOffice);
    $t = $target($worker);
    $c = $newConcern();
    [$deactivate, $assign] = simultaneously([
        ['deactivate_slow', [...$t, 'hold_seconds' => 2.0]],
        ['assign', [...$assignArgs($c, $worker, $reviewer1, $raceCategory), 'offset' => 0.3]],
    ]);
    check("B4. {$label} deactivated first: the assignment waits for it and is refused", $deactivate['ok'] && ! $assign['ok'] && ($assign['validation'] ?? false) && $assign['message'] === $t['expect'] && $assign['ms'] >= 1500 && Assignment::where('concern_id', $c->concern_id)->doesntExist(), json_encode($assign));

    $worker2 = $person("Race Worker {$label} second", $raceOffice);
    if ($label === 'office') {
        $raceOffice->update(['status' => 'active']);
    }
    $t2 = $target($worker2);
    $c2 = $newConcern();
    [$assign2, $deactivate2] = simultaneously([
        ['assign_slow', [...$assignArgs($c2, $worker2, $reviewer1, $raceCategory), 'hold_seconds' => 2.0]],
        ['deactivate', [...$t2, 'offset' => 0.3]],
    ]);
    $after = DB::table($t2['table'])->where($t2['key'], $t2['id'])->value($t2['column']);
    check("B5. assignment first: the {$label} deactivation waits until the assignment commits", $assign2['ok'] && $deactivate2['ok'] && $deactivate2['ms'] >= 1500 && $after === 'inactive' && Assignment::where('concern_id', $c2->concern_id)->where('assigned_personnel_id', $worker2->personnel_id)->exists(), "deactivation took {$deactivate2['ms']} ms");
}

$c = $newConcern();
$reviewer3 = $user('Integrity Reviewer Three', 'authorized_personnel');
[$deactivate, $assign] = simultaneously([
    ['deactivate_slow', ['table' => 'users', 'key' => 'user_id', 'id' => $reviewer3->user_id, 'column' => 'account_status', 'value' => 'inactive', 'hold_seconds' => 2.0]],
    ['assign', [...$assignArgs($c, $p1, $reviewer3), 'offset' => 0.3]],
]);
check('B6. a reviewer deactivated while assigning is refused (403) and nothing is saved', ($assign['forbidden'] ?? false) && $assign['message'] === ConcernReviewService::REVIEWER_NOT_ALLOWED && Assignment::where('concern_id', $c->concern_id)->doesntExist() && $c->fresh()->category_id === null, json_encode($assign));

$consistent = 0;
for ($i = 1; $i <= 5; $i++) {
    $c = $newConcern();
    app(ConcernReviewService::class)->review($c, $reviewer1, ['ai_id' => $aiId($c), 'category_id' => $infrastructure, 'office_id' => $office->office_id, 'personnel_id' => $p1->personnel_id]);
    [$a, $b] = simultaneously([
        ['status', ['concern' => $c->concern_id, 'user' => $p1->user_id, 'status' => 'in_progress', 'expected' => 'assigned']],
        ['status', ['concern' => $c->concern_id, 'user' => $p1->user_id, 'status' => 'in_progress', 'expected' => 'assigned']],
    ], 1.5);
    $loser = $a['ok'] ? $b : $a;
    $consistent += (int) ((int) $a['ok'] + (int) $b['ok'] === 1 && ($loser['conflict'] ?? false)
        && ConcernStatusHistory::where('concern_id', $c->concern_id)->where('new_status', 'in_progress')->count() === 1 && $c->fresh()->status === 'in_progress');
}
check('B7. the assignee starting work twice at the same moment: one update, the other 409 (5 of 5 rounds)', $consistent === 5);

$clean = 0;
$errors = [];
for ($i = 1; $i <= 10; $i++) {
    [$x, $y] = [$newConcern(), $newConcern()];
    [$s1, $s2] = [$newConcern(), $newConcern()];
    foreach ([$s1, $s2] as $s) {
        app(ConcernReviewService::class)->review($s, $reviewer1, ['ai_id' => $aiId($s), 'category_id' => $infrastructure, 'office_id' => $office->office_id, 'personnel_id' => $p1->personnel_id]);
    }
    $results = simultaneously([
        ['assign', $assignArgs($x, $p1, $reviewer1)],
        ['assign', $assignArgs($y, $p1, $reviewer2)],
        ['status', ['concern' => $s1->concern_id, 'user' => $p1->user_id, 'status' => 'in_progress', 'expected' => 'assigned']],
        ['status', ['concern' => $s2->concern_id, 'user' => $p1->user_id, 'status' => 'in_progress', 'expected' => 'assigned']],
    ], 1.5);
    $allOk = collect($results)->every(fn ($r) => $r['ok']);
    $clean += (int) $allOk;
    if (! $allOk) {
        $errors[] = json_encode(collect($results)->reject(fn ($r) => $r['ok'])->values());
    }
}
check('B8. assignments and status updates touching the same person at once: no deadlocks or failures (10 of 10 rounds)', $clean === 10, implode(' | ', array_slice($errors, 0, 2)));

check('B9. final invariant: no concern has more than one current assignment', maxCurrentPerConcern() === 1);
$routing = app(RoutingConfigurationService::class);
check('    every fixture category still routes to exactly one office (no ambiguous routing)', collect(['Infrastructure', ...array_values($raceCategories)])
    ->every(fn (string $name) => $routing->municipalDestination(ConcernCategory::where('category_name', $name)->value('category_id'))->routed()));
check('    every assigned or in-progress concern has exactly one current assignment', DB::selectOne("SELECT COUNT(*) n FROM concerns c WHERE c.status IN ('assigned','in_progress','resolved') AND (SELECT COUNT(*) FROM assignments a WHERE a.concern_id = c.concern_id AND a.is_current = 1) <> 1")->n == 0);

echo "\n".($failed === 0 ? 'All assignment integrity checks passed.' : "{$failed} check(s) FAILED.")."\n";
exit($failed === 0 ? 0 : 1);
