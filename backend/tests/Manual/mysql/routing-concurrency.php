<?php

/*
 * MANUAL VERIFICATION SCRIPT (not part of the automated suite).
 *
 * Automatic concern routing on real MySQL (Phase 8), using the TEMPORARY database
 * barangayassist_p8_routing only. Simultaneous actors are separate PHP processes with
 * their own connections:
 *   R1. two administrators activating competing rules for one category (category row lock);
 *   R2. two administrators creating competing rules for one category;
 *   R3. a rule deactivated or moved to another office while an assignment runs, in both
 *       orders (routing-rule row lock in ConcernReviewService);
 *   R4. two reviewers confirming a category that has no route (one ROUTING_MISSING entry);
 *   R5. confirm and assign with no route: the category and the problem are committed, the
 *       assignment is refused (422), nothing else;
 *   R6. administrator rule changes and assignments for the same category at once: no
 *       deadlocks or failures;
 *   R7. invariants: never more than one active municipality-wide rule per category.
 * Administrator changes go through the real HTTP kernel (controller, form request, and
 * transaction), signed in with Sanctum in the worker process, not over the network.
 *
 * Run it through run-routing-verification.sh, which exports the overrides and always drops
 * the temporary database. See backend/tests/Manual/README.md.
 *   php routing-concurrency.php create | run | drop
 *   php routing-concurrency.php worker <task> <json>   (started by "run")
 *
 * Safety: refuses unless DB_DATABASE is exported as the temporary name, Laravel's configured
 * database and the open connection both match it, and APP_ENV is not production. MySQL
 * credentials come from Laravel's config; none are stored or printed here.
 */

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
use App\Services\Concerns\ConcernSubmissionService;
use App\Services\RoutingConfigurationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

const TEMP_DB = 'barangayassist_p8_routing';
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
    if ($name !== 'barangayassist_p8_routing' || $name === LIVE_DB || ! in_array($name, databases($pdo), true)) {
        fwrite(STDERR, "Refusing to drop: name check failed.\n");
        exit(2);
    }
    echo 'before drop: '.implode(', ', databases($pdo))."\n";
    $pdo->exec('DROP DATABASE `barangayassist_p8_routing`');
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

/** An administrator request through the real HTTP kernel (routes, middleware, form request, controller). */
function adminRequest(int $adminId, string $method, string $uri, array $body = []): array
{
    Sanctum::actingAs(User::findOrFail($adminId));
    $request = Request::create($uri, $method, [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    $response = app(HttpKernel::class)->handle($request);
    $json = json_decode($response->getContent(), true) ?? [];

    return ['status' => $response->getStatusCode(), 'message' => $json['message'] ?? null, 'errors' => $json['errors'] ?? null, 'data' => $json['data'] ?? null];
}

// ------------------------------------------------------------------ worker mode
if ($mode === 'worker') {
    [$task, $args] = [$argv[2], json_decode($argv[3], true)];
    if (($args['hold_seconds'] ?? 0) > 0 && in_array($task, ['admin_patch', 'admin_post'], true)) {
        // Keeps the controller's transaction open (the category row locked) just before the save.
        $hold = fn () => usleep((int) ($args['hold_seconds'] * 1_000_000));
        RoutingDestination::updating($hold);
        RoutingDestination::creating($hold);
    }
    if ($task === 'assign_slow') {
        // Keeps the review transaction open (the routing rule and parties locked) before the insert.
        Assignment::creating(fn () => usleep((int) ($args['hold_seconds'] * 1_000_000)));
    }
    while (microtime(true) < $args['start_at']) {
        usleep(1000);
    }
    $t0 = microtime(true);
    $result = ['task' => $task, 'ok' => true];
    try {
        match ($task) {
            'admin_patch' => $result += adminRequest($args['admin'], 'PATCH', "/api/v1/admin/routing-destinations/{$args['rule']}", $args['body']),
            'admin_post' => $result += adminRequest($args['admin'], 'POST', '/api/v1/admin/routing-destinations', $args['body']),
            // An administrator's direct change held open in a transaction (the rule row stays locked).
            'rule_change_slow' => DB::transaction(function () use ($args) {
                RoutingDestination::whereKey($args['rule'])->update($args['changes']);
                usleep((int) ($args['hold_seconds'] * 1_000_000));
            }),
            'review', 'assign_slow' => app(ConcernReviewService::class)->review(Concern::findOrFail($args['concern']), User::findOrFail($args['reviewer']), [
                'ai_id' => $args['ai_id'], 'category_id' => $args['category'], 'office_id' => $args['office'] ?? null, 'personnel_id' => $args['personnel'] ?? null,
            ]),
        };
        if (isset($result['status']) && $result['status'] >= 400) {
            $result['ok'] = false;
        }
    } catch (ConflictHttpException $e) {
        $result = ['task' => $task, 'ok' => false, 'conflict' => true, 'message' => $e->getMessage()];
    } catch (ValidationException $e) {
        $result = ['task' => $task, 'ok' => false, 'validation' => true, 'errors' => $e->errors()];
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

/** Active municipality-wide rules for the category. */
function activeMunicipalRules(int $categoryId): int
{
    return RoutingDestination::where('category_id', $categoryId)->whereNull('barangay_id')->where('status', 'active')->count();
}

echo 'MySQL '.DB::selectOne('SELECT VERSION() v')->v.', isolation '.DB::selectOne('SELECT @@transaction_isolation i')->i.', innodb_lock_wait_timeout '.DB::selectOne('SELECT @@innodb_lock_wait_timeout t')->t."s\n";
echo 'Connected database: '.DB::connection()->getDatabaseName()."\n\n";

$migrationFiles = count(glob(base_path('database/migrations/*.php')));
Artisan::call('migrate', ['--force' => true]);
Artisan::call('db:seed', ['--force' => true]);
check("temporary database migrated ({$migrationFiles} migrations) and seeded", DB::table('migrations')->count() === $migrationFiles && DB::table('barangays')->count() === 36);

// Fixtures in the temporary database only. Names are test data, not LGU offices or staff.
$role = fn (string $key) => Role::where('role_key', $key)->value('role_id');
$user = fn (string $name, string $roleKey) => User::create(['role_id' => $role($roleKey), 'full_name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@p8routing.test', 'password_hash' => bin2hex(random_bytes(8)), 'account_status' => 'active']);
$admin1 = $user('Routing Admin One', 'administrator');
$admin2 = $user('Routing Admin Two', 'administrator');
$reviewer1 = $user('Routing Reviewer One', 'authorized_personnel');
$reviewer2 = $user('Routing Reviewer Two', 'authorized_personnel');
$category = fn (string $name) => (int) ConcernCategory::where('category_name', $name)->value('category_id');
$office = fn (string $name) => Office::create(['office_name' => $name]);
$person = fn (string $name, Office $in) => Personnel::create(['user_id' => $user($name, 'assigned_personnel')->user_id, 'office_id' => $in->office_id, 'position' => 'Routing test worker']);
$submission = app(ConcernSubmissionService::class);
$newConcern = fn () => $submission->submit(['barangay_id' => 28, 'submitter_name' => 'Routing Test Resident', 'contact_number' => '09171234567', 'contact_email' => null, 'location' => 'Temporary database only', 'description' => 'Routing test concern in the temporary database only.'], null);
$aiId = fn (Concern $c) => DB::table('ai_classifications')->where('concern_id', $c->concern_id)->max('ai_id');
$routing = app(RoutingConfigurationService::class);

// ---------------------------------------------------------------- R1. competing activations
$health = $category('Health and Welfare');
$consistent = 0;
$detail = [];
for ($i = 1; $i <= 10; $i++) {
    RoutingDestination::where('category_id', $health)->update(['status' => 'inactive']);
    $a = RoutingDestination::create(['category_id' => $health, 'office_id' => $office("R1 Office A{$i}")->office_id, 'status' => 'inactive']);
    $b = RoutingDestination::create(['category_id' => $health, 'office_id' => $office("R1 Office B{$i}")->office_id, 'status' => 'inactive']);
    [$x, $y] = simultaneously([
        ['admin_patch', ['admin' => $admin1->user_id, 'rule' => $a->routing_id, 'body' => ['status' => 'active']]],
        ['admin_patch', ['admin' => $admin2->user_id, 'rule' => $b->routing_id, 'body' => ['status' => 'active']]],
    ], 1.5);
    $statuses = [$x['status'] ?? null, $y['status'] ?? null];
    sort($statuses);
    $ok = $statuses === [200, 422] && activeMunicipalRules($health) === 1 && $routing->municipalDestination($health)->routed();
    $consistent += (int) $ok;
    $detail[] = implode('/', [$x['status'] ?? 'x', $y['status'] ?? 'x'])." ({$x['ms']}/{$y['ms']} ms)";
}
check('R1. two administrators activating competing rules at once: one succeeds, the other gets 422, one active rule (10 of 10 rounds)', $consistent === 10, implode('; ', array_slice($detail, 0, 4)).' ...');

RoutingDestination::where('category_id', $health)->update(['status' => 'inactive']);
$a = RoutingDestination::create(['category_id' => $health, 'office_id' => $office('R1 Held A')->office_id, 'status' => 'inactive']);
$b = RoutingDestination::create(['category_id' => $health, 'office_id' => $office('R1 Held B')->office_id, 'status' => 'inactive']);
[$first, $second] = simultaneously([
    ['admin_patch', ['admin' => $admin1->user_id, 'rule' => $a->routing_id, 'body' => ['status' => 'active'], 'hold_seconds' => 2.0]],
    ['admin_patch', ['admin' => $admin2->user_id, 'rule' => $b->routing_id, 'body' => ['status' => 'active'], 'offset' => 0.4]],
]);
check('    the second activation waits for the category lock, then sees the first rule and gets 422', ($first['status'] ?? 0) === 200 && ($second['status'] ?? 0) === 422 && $second['ms'] >= 1300 && isset($second['errors']['category_id']), "second took {$second['ms']} ms: ".json_encode($second['errors'] ?? $second['message'] ?? null));

// ---------------------------------------------------------------- R2. competing creations
$environment = $category('Environment');
$consistent = 0;
for ($i = 1; $i <= 10; $i++) {
    RoutingDestination::where('category_id', $environment)->update(['status' => 'inactive']);
    [$x, $y] = simultaneously([
        ['admin_post', ['admin' => $admin1->user_id, 'body' => ['category_id' => $environment, 'office_id' => $office("R2 Office A{$i}")->office_id]]],
        ['admin_post', ['admin' => $admin2->user_id, 'body' => ['category_id' => $environment, 'office_id' => $office("R2 Office B{$i}")->office_id]]],
    ], 1.5);
    $statuses = [$x['status'] ?? null, $y['status'] ?? null];
    sort($statuses);
    $consistent += (int) ($statuses === [201, 422] && activeMunicipalRules($environment) === 1);
}
check('R2. two administrators creating competing rules at once: one 201, one 422, one active rule (10 of 10 rounds)', $consistent === 10);

// ---------------------------------------------------------------- R3. rule changes racing an assignment
$infrastructure = $category('Infrastructure');
$roads = $office('R3 Roads Office');
$otherRoads = $office('R3 Other Office');
$worker = $person('R3 Roads Worker', $roads);
$rule = RoutingDestination::create(['category_id' => $infrastructure, 'office_id' => $roads->office_id]);
$assignArgs = fn (Concern $c, User $r) => ['concern' => $c->concern_id, 'reviewer' => $r->user_id, 'ai_id' => $aiId($c), 'category' => $infrastructure, 'office' => $roads->office_id, 'personnel' => $worker->personnel_id];

foreach ([
    'deactivated' => ['status' => 'inactive'],
    'moved to another office' => ['office_id' => $otherRoads->office_id],
] as $label => $changes) {
    $rule->update(['status' => 'active', 'office_id' => $roads->office_id]);
    $c = $newConcern();
    [$change, $assign] = simultaneously([
        ['rule_change_slow', ['rule' => $rule->routing_id, 'changes' => $changes, 'hold_seconds' => 2.0]],
        ['review', [...$assignArgs($c, $reviewer1), 'offset' => 0.3]],
    ]);
    $fresh = $c->fresh();
    check("R3. rule {$label} first: the assignment waits for the rule lock, then gets 409 and saves nothing", $change['ok'] && ($assign['conflict'] ?? false) && $assign['message'] === ConcernReviewService::ROUTING_CHANGED && $assign['ms'] >= 1500
        && Assignment::where('concern_id', $c->concern_id)->doesntExist() && $fresh->category_id === null && $fresh->office_id === null, json_encode($assign));
}

$rule->update(['status' => 'active', 'office_id' => $roads->office_id]);
$c = $newConcern();
[$assign, $deactivate] = simultaneously([
    ['assign_slow', [...$assignArgs($c, $reviewer1), 'hold_seconds' => 2.0]],
    ['admin_patch', ['admin' => $admin1->user_id, 'rule' => $rule->routing_id, 'body' => ['status' => 'inactive'], 'offset' => 0.4]],
]);
check('    assignment first: the administrator\'s deactivation waits until the assignment commits', $assign['ok'] && ($deactivate['status'] ?? 0) === 200 && $deactivate['ms'] >= 1300
    && Assignment::where('concern_id', $c->concern_id)->where('is_current', true)->exists() && $rule->fresh()->status === 'inactive', "deactivation took {$deactivate['ms']} ms");
$rule->update(['status' => 'active']);

// ---------------------------------------------------------------- R4. simultaneous confirmations without a route
$sanitation = $category('Sanitation');
RoutingDestination::where('category_id', $sanitation)->update(['status' => 'inactive']);
$consistent = 0;
for ($i = 1; $i <= 5; $i++) {
    $c = $newConcern();
    [$x, $y] = simultaneously([
        ['review', ['concern' => $c->concern_id, 'reviewer' => $reviewer1->user_id, 'ai_id' => $aiId($c), 'category' => $sanitation]],
        ['review', ['concern' => $c->concern_id, 'reviewer' => $reviewer2->user_id, 'ai_id' => $aiId($c), 'category' => $sanitation]],
    ], 1.5);
    $entries = ConcernStatusHistory::where('concern_id', $c->concern_id)->where('remarks', 'like', 'ROUTING_MISSING:%')->count();
    $consistent += (int) ($x['ok'] && $y['ok'] && $entries === 1 && $c->fresh()->office_id === null && $c->fresh()->status === 'for_review');
}
check('R4. two reviewers confirming an unrouted category at once: both saved, one ROUTING_MISSING entry (5 of 5 rounds)', $consistent === 5);

// ---------------------------------------------------------------- R5. confirm and assign without a route
$c = $newConcern();
[$r5] = simultaneously([['review', ['concern' => $c->concern_id, 'reviewer' => $reviewer1->user_id, 'ai_id' => $aiId($c), 'category' => $sanitation, 'office' => $roads->office_id, 'personnel' => $worker->personnel_id]]], 1.0);
$fresh = $c->fresh();
check('R5. confirm and assign without a route: 422 for the assignment, the category and one problem entry committed', ($r5['validation'] ?? false) && isset($r5['errors']['office_id'])
    && $fresh->category_id === $sanitation && $fresh->status === 'for_review' && Assignment::where('concern_id', $c->concern_id)->doesntExist()
    && ConcernStatusHistory::where('concern_id', $c->concern_id)->where('remarks', 'like', 'ROUTING_MISSING:%')->count() === 1, json_encode($r5));

// ---------------------------------------------------------------- R6. administrator changes and assignments at once
$clean = 0;
$errors = [];
$spare = RoutingDestination::create(['category_id' => $infrastructure, 'office_id' => $office('R6 Spare Office')->office_id, 'status' => 'inactive']);
for ($i = 1; $i <= 10; $i++) {
    [$c1, $c2] = [$newConcern(), $newConcern()];
    $results = simultaneously([
        ['review', $assignArgs($c1, $reviewer1)],
        ['review', $assignArgs($c2, $reviewer2)],
        ['admin_patch', ['admin' => $admin1->user_id, 'rule' => $rule->routing_id, 'body' => ['notes' => "Round {$i}"]]],
        ['admin_patch', ['admin' => $admin2->user_id, 'rule' => $spare->routing_id, 'body' => ['status' => 'active']]],
    ], 1.5);
    // Expected: both assignments succeed, the notes edit succeeds, and activating the spare rule is refused (422).
    $ok = $results[0]['ok'] && $results[1]['ok'] && ($results[2]['status'] ?? 0) === 200 && ($results[3]['status'] ?? 0) === 422;
    $clean += (int) $ok;
    if (! $ok) {
        $errors[] = json_encode($results);
    }
}
check('R6. assignments and administrator rule changes for one category at once: no deadlocks or failures (10 of 10 rounds)', $clean === 10, implode(' | ', array_slice($errors, 0, 1)));

// ---------------------------------------------------------------- R7. invariants
$worst = (int) (DB::selectOne('SELECT MAX(n) m FROM (SELECT COUNT(*) n FROM routing_destinations WHERE barangay_id IS NULL AND status = ? GROUP BY category_id) t', ['active'])->m ?? 0);
check('R7. no category ever ended with more than one active municipality-wide rule', $worst <= 1, "max {$worst}");
check('    every assigned concern is assigned to personnel of its routed office', DB::selectOne('SELECT COUNT(*) n FROM concerns c JOIN assignments a ON a.concern_id = c.concern_id AND a.is_current = 1 JOIN personnel p ON p.personnel_id = a.assigned_personnel_id WHERE p.office_id <> c.office_id')->n == 0);

echo "\n".($failed === 0 ? 'All routing concurrency checks passed.' : "{$failed} check(s) FAILED.")."\n";
exit($failed === 0 ? 0 : 1);
