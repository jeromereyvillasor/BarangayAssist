<?php

/**
 * MANUAL VERIFICATION SCRIPT: a fresh deployment rehearsal on the temporary MySQL
 * database barangayassist_fresh_check (never barangayassist_db). Not part of the
 * automated suite. Run it through run-fresh-install-check.sh, which exports the
 * overrides and always drops the temporary database again.
 *
 *   php fresh-install-check.php create | run | drop
 *
 * "run" repeats what docs/DEPLOYMENT.md does on a new hosted database:
 *   1. all migrations on an empty database (php artisan migrate --force);
 *   2. the base seeders (roles, barangays, categories), twice: no duplicates;
 *   3. migration M2's guard: the VIRTUAL generated column and its unique index, and a
 *      second current assignment for one concern is refused (inside a rolled-back
 *      transaction);
 *   4. DemoRoutingSeeder with APP_ENV=staging, twice: no duplicate accounts, offices,
 *      personnel, or rules; it still refuses APP_ENV=production;
 *   5. rollback: M2 rolls back and re-applies cleanly; the baseline migrations refuse
 *      to roll back by design (BaselineMigration), so no table can be dropped.
 *
 * Safety: refuses unless DB_DATABASE is exported as the temporary name, Laravel's
 * configured database and the open connection both match it, and APP_ENV is staging.
 * MySQL credentials come from Laravel's config; none are stored or printed here.
 */

use App\Models\Concern;
use App\Models\Office;
use App\Models\Personnel;
use App\Models\RoutingDestination;
use App\Models\User;
use Database\Seeders\DemoRoutingSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

const TEMP_DB = 'barangayassist_fresh_check';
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
function dbErrorCode(Throwable $e): string
{
    $info = $e instanceof PDOException && is_array($e->errorInfo) ? $e->errorInfo : [];
    $state = $info[0] ?? (preg_match('/SQLSTATE\[(\w+)\]/', $e->getMessage(), $m) === 1 ? $m[1] : 'unknown');
    $code = $info[1] ?? (is_int($e->getCode()) && $e->getCode() !== 0 ? $e->getCode() : 'unknown');

    return "SQLSTATE {$state}, MySQL error {$code}";
}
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
if (! app()->environment('staging')) {
    fwrite(STDERR, "Refusing: run with APP_ENV=staging (the demo seeder's environment).\n");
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
    echo 'created '.TEMP_DB."\n";
    exit(0);
}

if ($mode === 'drop') {
    $pdo = serverPdo($cfg);
    $name = TEMP_DB;
    if ($name !== 'barangayassist_fresh_check' || $name === LIVE_DB || ! in_array($name, databases($pdo), true)) {
        fwrite(STDERR, "Refusing to drop: name check failed.\n");
        exit(2);
    }
    $pdo->exec('DROP DATABASE `barangayassist_fresh_check`');
    $after = databases($pdo);
    echo (in_array(LIVE_DB, $after, true) && ! in_array(TEMP_DB, $after, true)) ? "PASS  only the temporary database was dropped\n" : "FAIL  unexpected database list\n";
    exit(0);
}

if ($mode !== 'run') {
    fwrite(STDERR, "Usage: php fresh-install-check.php create|run|drop\n");
    exit(2);
}

try {
    DB::connection()->getPdo();
} catch (Throwable $e) {
    failSafely('connect to the temporary database '.TEMP_DB, $e);
}
if (DB::connection()->getDatabaseName() !== TEMP_DB || DB::connection()->getDriverName() !== 'mysql') {
    fwrite(STDERR, "Refusing: not connected to the temporary database.\n");
    exit(2);
}

$failures = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS  ' : 'FAIL  ').$label.($detail !== '' ? " ({$detail})" : '')."\n";
    $failures += $ok ? 0 : 1;
}
function artisan(string $command, array $options = []): int
{
    return Artisan::call($command, $options + ['--force' => true, '--no-interaction' => true]);
}
$counts = fn () => [
    'users' => User::count(), 'offices' => Office::count(), 'personnel' => Personnel::count(), 'rules' => RoutingDestination::count(),
    'roles' => DB::table('roles')->count(), 'barangays' => DB::table('barangays')->count(), 'categories' => DB::table('concern_categories')->count(),
];
$migrationFiles = count(glob(database_path('migrations/*.php')));

echo 'Server: '.DB::selectOne('select version() as v')->v."\n";

// 1. Fresh migration.
check('all migrations run on an empty database', artisan('migrate') === 0);
check('every migration is recorded', DB::table('migrations')->count() === $migrationFiles, DB::table('migrations')->count()." of {$migrationFiles}");

// 2. Base seeders, twice.
check('base seeders run', artisan('db:seed') === 0);
$base = $counts();
check('base data present', $base['roles'] === 4 && $base['barangays'] > 0 && $base['categories'] === 5, json_encode($base));
check('base seeders can run again without duplicates', artisan('db:seed') === 0 && $counts() === $base);

// 3. Migration M2 guard.
$column = DB::selectOne("SELECT EXTRA AS extra, GENERATION_EXPRESSION AS expr FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assignments' AND COLUMN_NAME = 'current_concern_id'");
check('M2 generated column is VIRTUAL', $column !== null && str_contains(strtoupper($column->extra), 'VIRTUAL'), $column->extra ?? 'missing');
$index = DB::select("SHOW INDEX FROM assignments WHERE Key_name = 'uq_assignments_current_concern'");
check('M2 unique index exists', count($index) === 1 && (int) $index[0]->Non_unique === 0);

// 4. Demo seeder (staging), twice; never in production.
check('demo seeder runs with APP_ENV=staging', artisan('db:seed', ['--class' => DemoRoutingSeeder::class]) === 0);
$demo = $counts();
check('demo accounts, offices, personnel, and rules exist', $demo['users'] === 6 && $demo['offices'] === 5 && $demo['personnel'] === 5 && $demo['rules'] === 5, json_encode($demo));
check('every demo account uses the reserved .test domain', User::where('email', 'not like', '%@'.DemoRoutingSeeder::DOMAIN)->count() === 0);
check('demo seeder can run again without duplicates', artisan('db:seed', ['--class' => DemoRoutingSeeder::class]) === 0 && $counts() === $demo);
$app['env'] = 'production';
try {
    (new DemoRoutingSeeder)->run();
    check('demo seeder refuses production', false);
} catch (RuntimeException $e) {
    check('demo seeder refuses production', str_contains($e->getMessage(), 'never runs in production'));
} finally {
    $app['env'] = 'staging';
}
check('nothing was added by the refused production run', $counts() === $demo);

// M2 behaviour: a second CURRENT assignment for one concern is refused (rolled back).
DB::beginTransaction();
try {
    $concern = Concern::factory()->create(['status' => 'assigned']);
    $personnel = Personnel::first();
    $confirmer = User::first();
    $row = ['concern_id' => $concern->concern_id, 'assigned_personnel_id' => $personnel->personnel_id, 'confirmed_by' => $confirmer->user_id, 'is_current' => true];
    DB::table('assignments')->insert($row);
    DB::table('assignments')->insert(['is_current' => false] + $row);
    check('a historical row next to the current one is allowed', true);
    try {
        DB::table('assignments')->insert($row);
        check('a second current assignment is refused by the database', false);
    } catch (QueryException $e) {
        check('a second current assignment is refused by the database', ($e->errorInfo[1] ?? null) === 1062, dbErrorCode($e));
    }
} finally {
    DB::rollBack();
}
check('the rehearsal rows were rolled back', Concern::count() === 0 && DB::table('assignments')->count() === 0);

// 5. Rollback: M2 is reversible; baseline migrations refuse by design.
$indexCount = fn () => count(DB::select("SHOW INDEX FROM assignments WHERE Key_name = 'uq_assignments_current_concern'"));
check('M2 rolls back (migrate:rollback --step=1)', artisan('migrate:rollback', ['--step' => 1]) === 0 && $indexCount() === 0
    && DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'assignments' AND COLUMN_NAME = 'current_concern_id'")->n == 0);
check('data survives the M2 rollback', $counts() === $demo);
check('M2 re-applies cleanly', artisan('migrate') === 0 && $indexCount() === 1 && DB::table('migrations')->count() === $migrationFiles);
try {
    artisan('migrate:reset');
    check('baseline migrations refuse a full rollback', false);
} catch (RuntimeException $e) {
    check('baseline migrations refuse a full rollback', str_contains($e->getMessage(), 'protects existing records'));
}
check('the refused rollback dropped no data', $counts() === $demo && DB::table('users')->count() === 6);

echo $failures === 0 ? "\nAll fresh-install checks passed.\n" : "\n{$failures} check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
