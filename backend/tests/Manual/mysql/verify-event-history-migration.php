<?php

/*
 * MANUAL VERIFICATION SCRIPT (not part of the automated suite).
 *
 * Verifies the Phase 7 migration 2026_11_05_100001_add_visibility_to_event_request_history
 * on real MySQL, using the TEMPORARY database barangayassist_p7_verify only: apply, rollback
 * with and without internal notes, re-runs after simulated partial failures, and keys/indexes.
 *
 * Run it through run-migration-verify.sh, which exports the overrides and always drops the
 * temporary database afterwards. See backend/tests/Manual/README.md.
 *   php verify-event-history-migration.php create | verify | drop
 *
 * Safety: refuses unless DB_DATABASE is exported as the temporary name, Laravel's configured
 * database and the open connection both match it, and APP_ENV is not production. The live
 * .env is never read for its values or edited; MySQL credentials come from Laravel's config.
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

const TEMP_DB = 'barangayassist_p7_verify';
const LIVE_DB = 'barangayassist_db';
const MIGRATION = '2026_11_05_100001_add_visibility_to_event_request_history';
const TABLE = 'event_request_history';

$phase = $argv[1] ?? '';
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

/** Server-level PDO without a selected database (for CREATE/DROP DATABASE only). */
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

if ($phase === 'create') {
    $pdo = serverPdo($cfg);
    if (in_array(TEMP_DB, databases($pdo), true)) {
        fwrite(STDERR, TEMP_DB." already exists; refusing to reuse it.\n");
        exit(2);
    }
    $pdo->exec('CREATE DATABASE `'.TEMP_DB.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    echo 'created '.TEMP_DB.'; databases now: '.implode(', ', databases($pdo))."\n";
    exit(0);
}

if ($phase === 'drop') {
    $pdo = serverPdo($cfg);
    $name = TEMP_DB;
    // Exact-name checks before dropping anything.
    if ($name !== 'barangayassist_p7_verify' || $name === LIVE_DB || ! in_array($name, databases($pdo), true)) {
        fwrite(STDERR, "Refusing to drop: name check failed.\n");
        exit(2);
    }
    echo 'before drop: '.implode(', ', databases($pdo))."\n";
    $pdo->exec('DROP DATABASE `barangayassist_p7_verify`');
    $after = databases($pdo);
    echo 'after drop: '.implode(', ', $after)."\n";
    echo (in_array(LIVE_DB, $after, true) && ! in_array(TEMP_DB, $after, true)) ? 'PASS  only the temporary database was dropped; '.LIVE_DB." still exists\n" : "FAIL  unexpected database list\n";
    exit(0);
}

if ($phase !== 'verify') {
    fwrite(STDERR, "Unknown phase.\n");
    exit(2);
}

// ------------------------------------------------------------------ verify phase
$conn = DB::connection();
if ($conn->getDatabaseName() !== TEMP_DB || $conn->getDriverName() !== 'mysql') {
    fwrite(STDERR, 'Refusing: connected to '.$conn->getDatabaseName()."\n");
    exit(2);
}

// Open the temporary-database connection now, so a failure is reported safely.
try {
    DB::connection()->getPdo();
} catch (Throwable $e) {
    failSafely('connect to the temporary database '.TEMP_DB, $e);
}

$failed = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $failed;
    if (! $ok) {
        $failed++;
    }
    echo ($ok ? 'PASS  ' : 'FAIL  ').$label.($ok || $detail === '' ? '' : "  ({$detail})")."\n";
}
/** SHOW CREATE TABLE without the AUTO_INCREMENT counter, which changes with every insert and is not part of the schema. */
function createTable(): string
{
    return preg_replace('/ AUTO_INCREMENT=\d+/', '', DB::selectOne('SHOW CREATE TABLE `'.TABLE.'`')->{'Create Table'});
}
function column(string $name): ?object
{
    return DB::selectOne('SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, COLLATION_NAME, ORDINAL_POSITION FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [TABLE, $name]);
}
function keysAndIndexes(): array
{
    $fks = DB::select('SELECT CONSTRAINT_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND table_name = ? AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY CONSTRAINT_NAME', [TABLE]);
    $rules = DB::select('SELECT CONSTRAINT_NAME, UPDATE_RULE, DELETE_RULE FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE() AND table_name = ? ORDER BY CONSTRAINT_NAME', [TABLE]);
    $idx = DB::select('SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME, NON_UNIQUE FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [TABLE]);

    return json_decode(json_encode([$fks, $rules, $idx]), true);
}
function rowsWithoutVisibility(): array
{
    return json_decode(json_encode(DB::table(TABLE)->orderBy('history_id')->get(['history_id', 'event_request_id', 'reviewed_by', 'decision', 'previous_status', 'new_status', 'remarks', 'updated_at'])), true);
}
function status(): string
{
    return (string) DB::table('migrations')->where('migration', MIGRATION)->value('batch') ?: 'pending';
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
function insertDecision(int $eventRequestId, string $decision, ?int $reviewer = null): void
{
    DB::table(TABLE)->insert(['event_request_id' => $eventRequestId, 'reviewed_by' => $reviewer, 'decision' => $decision, 'previous_status' => 'submitted', 'new_status' => 'for_review', 'remarks' => "MySQL verification: {$decision}"]);
}
function decisionRejected(int $eventRequestId, string $decision): bool
{
    try {
        insertDecision($eventRequestId, $decision);

        return false;
    } catch (QueryException) {
        return true;
    }
}

echo 'MySQL version: '.DB::selectOne('SELECT VERSION() v')->v.', sql_mode: '.DB::selectOne('SELECT @@SESSION.sql_mode m')->m."\n";
echo 'Connected database: '.$conn->getDatabaseName()."\n\n";

// 1-2. All migrations except the new one (batch 1).
$baseline = collect(glob(base_path('database/migrations/*.php')))
    ->reject(fn ($f) => str_contains($f, MIGRATION))
    ->map(fn ($f) => 'database/migrations/'.basename($f))->values()->all();
[$code, $out] = artisan('migrate', ['--path' => $baseline]);
check('1. project migrations (without the new one) run on the temporary database', $code === 0 && status() === 'pending', $out);
check('   all '.count($baseline).' other migrations recorded in batch 1', DB::table('migrations')->where('batch', 1)->count() === count($baseline));

$schemaBefore = createTable();
$keysBefore = keysAndIndexes();
echo "\n--- SCHEMA BEFORE ---\n{$schemaBefore}\n\n";

// Existing history rows covering all seven decisions.
$roleId = DB::table('roles')->insertGetId(['role_key' => 'verify_role', 'role_name' => 'Verify role'], 'role_id');
$userId = DB::table('users')->insertGetId(['role_id' => $roleId, 'full_name' => 'Verify Reviewer', 'email' => 'verify@p7.test', 'password_hash' => 'not-a-real-hash'], 'user_id');
$barangayId = DB::table('barangays')->insertGetId(['barangay_name' => 'Verify Barangay'], 'barangay_id');
$eventId = DB::table('event_requests')->insertGetId(['reference_no' => 'BA-E-2026-VERIFY01', 'barangay_id' => $barangayId, 'organizer_name' => 'Verify Organizer', 'contact_number' => '09171234567', 'event_title' => 'Verify event', 'event_type' => 'Other: verify', 'purpose' => 'MySQL migration verification record.', 'proposed_date' => '2026-12-01', 'proposed_start_time' => '08:00:00', 'proposed_venue' => 'Verify venue', 'expected_attendees' => 10], 'event_request_id');
foreach (['submitted', 'under_review', 'approved', 'rejected', 'request_information', 'request_revision', 'resubmitted'] as $i => $decision) {
    insertDecision($eventId, $decision, $i % 2 ? $userId : null);
}
$rowsBefore = rowsWithoutVisibility();
check('   7 existing history rows inserted (one per current decision)', count($rowsBefore) === 7);
check('   internal_note is rejected before the migration (strict mode)', decisionRejected($eventId, 'internal_note'));

// 3. Apply the new migration.
[$code, $out] = artisan('migrate');
check('3. new migration applies successfully', $code === 0 && status() === '2', $out);
$schemaAfter = createTable();
echo "\n--- SCHEMA AFTER ---\n{$schemaAfter}\n\n";

// 4-5. Column definitions.
$decision = column('decision');
check('4. decision enum has all eight values in order', $decision->COLUMN_TYPE === "enum('submitted','under_review','approved','rejected','request_information','request_revision','resubmitted','internal_note')", $decision->COLUMN_TYPE);
check('   decision still NOT NULL, utf8mb4_unicode_ci, no default', $decision->IS_NULLABLE === 'NO' && $decision->COLLATION_NAME === 'utf8mb4_unicode_ci' && $decision->COLUMN_DEFAULT === null);
$isPublic = column('is_public');
check('5. is_public is tinyint(1) NOT NULL DEFAULT 1, placed after remarks', $isPublic && $isPublic->COLUMN_TYPE === 'tinyint(1)' && $isPublic->IS_NULLABLE === 'NO' && (string) $isPublic->COLUMN_DEFAULT === '1' && (int) $isPublic->ORDINAL_POSITION === (int) column('remarks')->ORDINAL_POSITION + 1, json_encode($isPublic));

// 6. Existing rows.
check('6. existing history rows unchanged', rowsWithoutVisibility() === $rowsBefore);
check('   existing rows are all public (is_public = 1)', DB::table(TABLE)->pluck('is_public')->map(fn ($v) => (int) $v)->unique()->values()->all() === [1]);
insertDecision($eventId, 'approved');
check('   a new row without is_public defaults to 1', (int) DB::table(TABLE)->orderByDesc('history_id')->value('is_public') === 1);
DB::table(TABLE)->orderByDesc('history_id')->limit(1)->delete();
check('   invalid decisions are still rejected', decisionRejected($eventId, 'not_a_decision'));

// 10. Keys and indexes after applying.
check('10. foreign keys, their rules, and indexes identical after applying', keysAndIndexes() === $keysBefore);
check('    schema differs from before only by the enum value and the new column', str_replace(
    [",'internal_note')", "  `is_public` tinyint(1) NOT NULL DEFAULT '1',\n"], [')', ''], $schemaAfter) === $schemaBefore);

// 8. Rollback refused while an internal note exists.
DB::table(TABLE)->insert(['event_request_id' => $eventId, 'reviewed_by' => $userId, 'decision' => 'internal_note', 'previous_status' => 'for_review', 'new_status' => 'for_review', 'remarks' => 'Verification internal note', 'is_public' => false]);
$withNote = json_decode(json_encode(DB::table(TABLE)->orderBy('history_id')->get()), true);
[$code, $out] = artisan('migrate:rollback', ['--step' => 1]);
check('8. rollback is refused while an internal note exists', $code !== 0 && str_contains($out, 'internal notes exist'), $out);
check('   schema, rows, and migration record unchanged after the refusal', createTable() === $schemaAfter && json_decode(json_encode(DB::table(TABLE)->orderBy('history_id')->get()), true) === $withNote && status() === '2');

// 7. Rollback without internal notes (the verification note is removed in this temporary database only).
DB::table(TABLE)->where('decision', 'internal_note')->delete();
[$code, $out] = artisan('migrate:rollback', ['--step' => 1]);
check('7. rollback succeeds without internal notes', $code === 0 && status() === 'pending', $out);
check('   schema restored exactly to the original definition', createTable() === $schemaBefore);
check('   existing rows unchanged after rollback', rowsWithoutVisibility() === $rowsBefore);
check('   foreign keys and indexes identical after rollback', keysAndIndexes() === $keysBefore);
check('   internal_note rejected again after rollback', decisionRejected($eventId, 'internal_note'));

// 9. Re-run after a simulated partial migration: the enum change succeeded, the column add did not.
DB::statement('ALTER TABLE `'.TABLE."` MODIFY `decision` ENUM('submitted','under_review','approved','rejected','request_information','request_revision','resubmitted','internal_note') NOT NULL");
check('9. simulated partial state: enum extended, no is_public, migration pending', column('is_public') === null && str_contains(column('decision')->COLUMN_TYPE, 'internal_note') && status() === 'pending');
[$code, $out] = artisan('migrate');
check('   re-running migrate completes the migration', $code === 0 && status() !== 'pending', $out);
check('   resulting schema identical to a clean apply', createTable() === $schemaAfter);
check('   existing rows unchanged', rowsWithoutVisibility() === $rowsBefore);

// 9b. Other partial state: a compatible is_public column exists, enum not yet extended.
artisan('migrate:rollback', ['--step' => 1]);
DB::statement('ALTER TABLE `'.TABLE."` ADD `is_public` tinyint(1) NOT NULL DEFAULT '1' AFTER `remarks`");
DB::table(TABLE)->where('decision', 'approved')->update(['is_public' => 0]);
[$code, $out] = artisan('migrate');
check('9b. existing compatible column kept with its values; enum extended', $code === 0 && createTable() === $schemaAfter && (int) DB::table(TABLE)->where('decision', 'approved')->value('is_public') === 0, $out);
DB::table(TABLE)->where('decision', 'approved')->update(['is_public' => 1]);

// 9c. Incompatible existing column: refused before any change.
artisan('migrate:rollback', ['--step' => 1]);
DB::statement('ALTER TABLE `'.TABLE.'` ADD `is_public` varchar(5) NULL AFTER `remarks`');
$incompatible = createTable();
[$code, $out] = artisan('migrate');
check('9c. incompatible column refused before any change; migration stays pending', $code !== 0 && str_contains($out, 'unexpected definition') && createTable() === $incompatible && status() === 'pending', $out);
DB::statement('ALTER TABLE `'.TABLE.'` DROP COLUMN `is_public`');
[$code, $out] = artisan('migrate');
check('    after removing it, migrate completes with the clean schema', $code === 0 && createTable() === $schemaAfter, $out);

// 10. Final key/index check and FK behaviour.
check('10. final foreign keys and indexes identical to the original', keysAndIndexes() === $keysBefore);
DB::table('event_requests')->where('event_request_id', $eventId)->delete();
check('    ON DELETE CASCADE still removes history with its event request', DB::table(TABLE)->count() === 0);

echo "\n".($failed === 0 ? 'All MySQL verification checks passed.' : "{$failed} check(s) FAILED.")."\n";
exit($failed === 0 ? 0 : 1);
