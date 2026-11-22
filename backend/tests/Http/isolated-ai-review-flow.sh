#!/usr/bin/env bash
#
# Isolated end-to-end HTTP check for Phase 6 (AI-assisted classification and
# human review).
#
# Starts a throwaway Laravel server on a scratch SQLite database with
# APP_ENV=testing and AI_PROVIDER=fake (the test-only classifier; no external
# AI service exists or is called), queues analyses on the database queue, and
# processes them with a queue worker that is checked to be connected to the
# scratch database before it runs. Covers submission, queued analysis, the
# reviewer and Assigned Personnel views, stale suggestions, the remarks rule,
# initial assignment, the Phase 8 status lifecycle (current assignee only,
# public resolution remark, private internal notes), manual classification,
# re-analysis, public tracking privacy, and logs without resident text.
#
# Isolation: same guarantees as isolated-concern-flow.sh. Database, uploads,
# cache, sessions, and compiled views live in a temp directory; logs go to
# stderr (captured in the temp directory); backend/storage is snapshotted
# before and after.
#
# Usage (Git Bash):   bash backend/tests/Http/isolated-ai-review-flow.sh
set -uo pipefail

BACKEND="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$BACKEND"
PORT="${PORT:-8013}"
BASE="http://127.0.0.1:${PORT}"
WORK="$(mktemp -d)"
SERVER_PID=""
FAILED=0

cleanup() {
  [ -n "$SERVER_PID" ] && kill "$SERVER_PID" 2>/dev/null
  rm -rf "$WORK"
}
trap cleanup EXIT

pass() { echo "PASS  $1"; }
fail() { echo "FAIL  $1"; FAILED=1; }
expect() { if [ "$2" = "$3" ]; then pass "$1"; else fail "$1 (expected '$2', got '$3')"; fi; }
json() { php -r '$v = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $v = is_array($v) ? ($v[$k] ?? null) : null; } echo $v === null ? "" : (is_scalar($v) ? $v : json_encode($v));' "$1"; }
jcount() { php -r '$v = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $v = is_array($v) ? ($v[$k] ?? null) : null; } echo is_array($v) ? count($v) : -1;' "$1"; }
snapshot() { find storage -type f ! -name .gitignore -printf '%P %s %T@\n' | sort; }

# One cookie jar per browser session ("public" is the resident).
xsrf() { php -r 'echo urldecode($argv[1]);' "$(grep XSRF-TOKEN "$1" | awk '{print $7}')"; }
as() { local jar="$WORK/$1.cookies"; shift; curl -s -c "$jar" -b "$jar" -H 'Accept: application/json' -H 'X-Requested-With: XMLHttpRequest' -H "Referer: ${BASE}/" -H "X-XSRF-TOKEN: $(xsrf "$jar" 2>/dev/null)" "$@"; }
code() { local who="$1"; shift; as "$who" -o /dev/null -w '%{http_code}' "$@"; }
send() { local who="$1" method="$2" path="$3" body="$4"; as "$who" -X "$method" -H 'Content-Type: application/json' -d "$body" "$BASE$path"; }
sign_in() { as "$1" -o /dev/null "$BASE/sanctum/csrf-cookie"; code "$1" -X POST -H 'Content-Type: application/json' -d "{\"email\":\"$2\",\"password\":\"$3\"}" "$BASE/api/v1/auth/login"; }
submit() { as public -X POST -F barangay_id=28 -F "submitter_name=$1" -F contact_number=09171234567 -F contact_email=resident@isolated.test -F "location=$2" -F "description=$3" "$BASE/api/v1/public/concerns"; }
track() { send public POST /api/v1/public/concerns/track "{\"reference_no\":\"$1\",\"contact_number\":\"09171234567\"}"; }
# Reads the scratch database (the exported settings point artisan at it).
dbq() { php artisan tinker --execute="$1" 2>/dev/null | tr -d '\r\n'; }
# Processes queued jobs on the scratch database only (connection checked below).
work() { php artisan queue:work database --stop-when-empty --sleep=0 --no-interaction >>"$WORK/worker.log" 2>&1; }

if curl -s -o /dev/null "$BASE" 2>/dev/null; then
  echo "Port ${PORT} is already in use. Set PORT to a free port." >&2
  exit 2
fi

export APP_ENV=testing AI_PROVIDER=fake AI_API_KEY= AI_EXTERNAL_CALLS_ENABLED=false APP_URL="$BASE" DB_CONNECTION=sqlite DB_DATABASE="$WORK/database.sqlite" \
  UPLOADS_ROOT="$WORK/uploads" UPLOAD_DISK=uploads CACHE_STORE=database SESSION_DRIVER=database QUEUE_CONNECTION=database \
  LOG_CHANNEL=stderr VIEW_COMPILED_PATH="$WORK/views" SANCTUM_STATEFUL_DOMAINS="127.0.0.1:${PORT}"
mkdir -p "$UPLOADS_ROOT" "$VIEW_COMPILED_PATH"
touch "$DB_DATABASE"
case "$DB_DATABASE" in "$WORK"/*) ;; *) echo "Refusing to run: DB_DATABASE is not inside the temp directory." >&2; exit 2 ;; esac

# The worker and every artisan call must reach the scratch SQLite file, never MySQL.
CONNECTION="$(dbq 'echo DB::connection()->getDriverName()."|".basename(DB::connection()->getDatabaseName())."|".config("queue.default");')"
if [ "$CONNECTION" != "sqlite|database.sqlite|database" ]; then
  echo "Refusing to run: artisan is not connected to the scratch database ($CONNECTION)." >&2; exit 2
fi

snapshot > "$WORK/storage-before.txt"
echo "Scratch directory: $WORK"
php artisan migrate --force --no-interaction >/dev/null || { echo "migrate failed" >&2; exit 1; }
php artisan db:seed --force --no-interaction >/dev/null || { echo "db:seed failed" >&2; exit 1; }

ADMIN_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
REVIEWER_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
WORKER_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
php artisan tinker --execute="
\$role = fn (\$k) => App\Models\Role::where('role_key', \$k)->value('role_id');
App\Models\User::create(['role_id' => \$role('administrator'), 'full_name' => 'Isolated Test Admin', 'email' => 'admin@isolated.test', 'password_hash' => '${ADMIN_PW}', 'account_status' => 'active']);
App\Models\User::create(['role_id' => \$role('authorized_personnel'), 'full_name' => 'Isolated Test Reviewer', 'email' => 'reviewer@isolated.test', 'password_hash' => '${REVIEWER_PW}', 'account_status' => 'active']);
\$worker = App\Models\User::create(['role_id' => \$role('assigned_personnel'), 'full_name' => 'Isolated Field Worker', 'email' => 'worker@isolated.test', 'password_hash' => '${WORKER_PW}', 'account_status' => 'active']);
\$office = App\Models\Office::create(['office_name' => 'Test Municipal Office']);
\$person = App\Models\Personnel::create(['user_id' => \$worker->user_id, 'office_id' => \$office->office_id, 'position' => 'Test field worker']);
App\Models\RoutingDestination::create(['category_id' => App\Models\ConcernCategory::where('category_name', 'Infrastructure')->value('category_id'), 'office_id' => \$office->office_id, 'personnel_id' => \$person->personnel_id]);
" >/dev/null

cat_id() { dbq "echo App\\Models\\ConcernCategory::where('category_name', '$1')->value('category_id');"; }
INFRA="$(cat_id Infrastructure)"; SANITATION="$(cat_id Sanitation)"; SAFETY="$(cat_id 'Public Safety')"
OFFICE_ID="$(dbq 'echo App\Models\Office::value("office_id");')"
WORKER_PERSONNEL="$(dbq 'echo App\Models\Personnel::value("personnel_id");')"

# ------------------------------------------------------------------ provider binding
expect "the fake provider is active in the isolated testing environment" FakeClassifier "$(dbq 'echo class_basename(app(App\Services\Ai\Contracts\ConcernClassifier::class));')"
expect "the fake provider is ignored outside the testing environment" UnconfiguredClassifier "$(APP_ENV=local php artisan tinker --execute='echo class_basename(app(App\Services\Ai\Contracts\ConcernClassifier::class));' 2>/dev/null | tr -d '\r\n')"

(cd public && exec php -S "127.0.0.1:${PORT}" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) >"$WORK/server.log" 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 50); do curl -s -o /dev/null "$BASE/up" && break; sleep 0.2; done
if [ "$(curl -s "$BASE/api/v1/health" | json data.database)" != "connected" ]; then
  echo "The isolated server did not start correctly." >&2; tail -20 "$WORK/server.log" >&2; exit 1
fi

# --------------------------------------------------------- submission and queued analysis
as public -o /dev/null "$BASE/sanctum/csrf-cookie"
A="$(submit 'Maria Santos' 'Purok 3, near the basketball court' 'The streetlight post is a broken infrastructure hazard. Call 09171234567 or maria@isolated.test.')"
REF_A="$(echo "$A" | json data.reference_no)"
expect "submission returns at once with status submitted" submitted "$(echo "$A" | json data.status)"
REF_B="$(submit 'Juan Cruz' 'Purok 1' 'Loud karaoke every night until two in the morning.' | json data.reference_no)"
REF_C="$(submit 'Ana Reyes' 'Market road' 'A sanitation problem: garbage has not been collected for a week.' | json data.reference_no)"
id_of() { dbq "echo App\\Models\\Concern::where('reference_no', '$1')->value('concern_id');"; }
A_ID="$(id_of "$REF_A")"; B_ID="$(id_of "$REF_B")"; C_ID="$(id_of "$REF_C")"
expect "one analysis job is queued per submission" 3 "$(dbq 'echo DB::table("jobs")->count();')"
expect "nothing is analysed before the worker runs" 0 "$(dbq 'echo App\Models\AiClassification::count();')"

work
expect "the worker processed every job" "0|3|0" "$(dbq 'echo DB::table("jobs")->count()."|".App\Models\AiClassification::count()."|".DB::table("failed_jobs")->count();')"

# ------------------------------------------------------------------ reviewer view
expect "authorized personnel sign-in" 200 "$(sign_in reviewer reviewer@isolated.test "$REVIEWER_PW")"
DETAIL_A="$(as reviewer "$BASE/api/v1/staff/concerns/${A_ID}")"
AI_A="$(echo "$DETAIL_A" | json data.ai_recommendation.ai_id)"
expect "the concern moved to For Review after analysis" for_review "$(echo "$DETAIL_A" | json data.status)"
expect "suggested category" Infrastructure "$(echo "$DETAIL_A" | json data.ai_recommendation.category.category_name)"
expect "suggested destination comes from the routing rule" "Test Municipal Office" "$(echo "$DETAIL_A" | json data.ai_recommendation.office.office_name)"
expect "suggested default personnel" "Isolated Field Worker" "$(echo "$DETAIL_A" | json data.ai_recommendation.personnel.full_name)"
expect "the suggestion is not marked uncertain" "" "$(echo "$DETAIL_A" | json data.ai_recommendation.uncertain)"
expect "reviewers see the provider" fake "$(echo "$DETAIL_A" | json data.ai_recommendation.source)"
expect "the final decision is still empty" "" "$(echo "$DETAIL_A" | json data.category)"
expect "no numeric confidence is sent to the browser" 0 "$(echo "$DETAIL_A" | grep -c '"confidence"\|0\.9')"

TRACK_A="$(track "$REF_A")"
expect "resident sees For Review" for_review "$(echo "$TRACK_A" | json data.status)"
expect "resident history uses the neutral wording" "Your concern is now under review." "$(echo "$TRACK_A" | json data.timeline.1.remarks)"
expect "resident sees no category before human review" "" "$(echo "$TRACK_A" | json data.category)"
# The resident's own description is echoed back (Phase 4) and mentions "infrastructure", so it is left out of this check.
expect "resident view has no AI suggestion" 0 "$(echo "$TRACK_A" | php -r '$d = json_decode(stream_get_contents(STDIN), true); unset($d["data"]["description"]); echo json_encode($d);' | grep -ci 'infrastructure\|fake\|suggest\|confidence')"

# ------------------------------------------------------ assigned personnel cannot review
expect "assigned personnel sign-in" 200 "$(sign_in worker worker@isolated.test "$WORKER_PW")"
expect "assigned personnel cannot open an unassigned concern" 403 "$(code worker "$BASE/api/v1/staff/concerns/${A_ID}")"
expect "assigned personnel cannot review" 403 "$(code worker -X POST -H 'Content-Type: application/json' -d "{\"ai_id\":${AI_A},\"category_id\":${INFRA}}" "$BASE/api/v1/staff/concerns/${A_ID}/review")"
expect "assigned personnel cannot load routing options" 403 "$(code worker "$BASE/api/v1/staff/concerns/${A_ID}/routing-options?category_id=${INFRA}")"

# ------------------------------------------------------- review and initial assignment
OPTIONS="$(as reviewer "$BASE/api/v1/staff/concerns/${A_ID}/routing-options?category_id=${INFRA}")"
expect "routing options list the configured office" "Test Municipal Office" "$(echo "$OPTIONS" | json data.destinations.0.office.office_name)"
expect "routing options list assignable personnel" "Isolated Field Worker" "$(echo "$OPTIONS" | json data.destinations.0.personnel.0.full_name)"
expect "an unknown suggestion ID is refused as stale" 409 "$(code reviewer -X POST -H 'Content-Type: application/json' -d "{\"ai_id\":999999,\"category_id\":${INFRA}}" "$BASE/api/v1/staff/concerns/${A_ID}/review")"
expect "a missing suggestion ID is a validation error" 422 "$(code reviewer -X POST -H 'Content-Type: application/json' -d "{\"category_id\":${INFRA}}" "$BASE/api/v1/staff/concerns/${A_ID}/review")"
CHANGED="$(send reviewer POST "/api/v1/staff/concerns/${A_ID}/review" "{\"ai_id\":${AI_A},\"category_id\":${SANITATION}}")"
expect "changing the suggestion without remarks is refused" "Explain why your decision differs from the AI suggestion." "$(echo "$CHANGED" | json errors.remarks.0)"
CONFIRMED="$(send reviewer POST "/api/v1/staff/concerns/${A_ID}/review" "{\"ai_id\":${AI_A},\"category_id\":${INFRA},\"office_id\":${OFFICE_ID},\"personnel_id\":${WORKER_PERSONNEL}}")"
expect "confirming the suggestion makes the initial assignment" assigned "$(echo "$CONFIRMED" | json data.status)"
expect "the decision is recorded as matching the AI suggestion" confirmed "$(echo "$CONFIRMED" | json data.ai_recommendation.review_outcome)"
expect "the reviewer is recorded" "Isolated Test Reviewer" "$(echo "$CONFIRMED" | json data.assignment.confirmed_by)"
expect "the original AI row is unchanged" "completed|${INFRA}|${OFFICE_ID}|${WORKER_PERSONNEL}" "$(dbq "\$a = App\\Models\\AiClassification::find(${AI_A}); echo \$a->result_status.'|'.\$a->suggested_category_id.'|'.\$a->suggested_office_id.'|'.\$a->suggested_personnel_id;")"
expect "an assigned concern cannot be reviewed again" 409 "$(code reviewer -X POST -H 'Content-Type: application/json' -d "{\"ai_id\":${AI_A},\"category_id\":${SANITATION}}" "$BASE/api/v1/staff/concerns/${A_ID}/review")"
expect "an assigned concern cannot be re-analysed" 409 "$(code reviewer -X POST "$BASE/api/v1/staff/concerns/${A_ID}/ai-analysis")"

WORKER_VIEW="$(as worker "$BASE/api/v1/staff/concerns/${A_ID}")"
expect "assigned personnel can now open the concern" Infrastructure "$(echo "$WORKER_VIEW" | json data.ai_recommendation.category.category_name)"
expect "assigned personnel do not see the provider" "" "$(echo "$WORKER_VIEW" | json data.ai_recommendation.source)"
expect "assigned personnel cannot review" "" "$(echo "$WORKER_VIEW" | json data.permissions.can_review)"

TRACK_A="$(track "$REF_A")"
expect "resident sees the assignment" "assigned|Test Municipal Office|3" "$(echo "$TRACK_A" | json data.status)|$(echo "$TRACK_A" | json data.assigned_office)|$(echo "$TRACK_A" | jcount data.timeline)"
expect "resident view has no internal remarks, staff names, or AI details" 0 "$(echo "$TRACK_A" | grep -ci 'classification confirmed\|Isolated Field Worker\|Isolated Test Reviewer\|fake\|suggest')"

# ---------------------------------------------------- status lifecycle (Phase 8, D5 to D7)
STATUS_URL="$BASE/api/v1/staff/concerns/${A_ID}/status"
status_code() { code "$1" -X POST -H 'Content-Type: application/json' -d "$2" "${3:-$STATUS_URL}"; }
expect "the assignee is offered Start work only" "1|" "$(echo "$WORKER_VIEW" | json data.permissions.can_start_work)|$(echo "$WORKER_VIEW" | json data.permissions.can_resolve)"
expect "the reviewer is offered no status action" "|" "$(as reviewer "$BASE/api/v1/staff/concerns/${A_ID}" | php -r '$p = json_decode(stream_get_contents(STDIN), true)["data"]["permissions"]; echo ($p["can_start_work"] ? 1 : "")."|".($p["can_resolve"] ? 1 : "");')"
expect "the reviewer cannot change the status" 403 "$(status_code reviewer '{"status":"in_progress","expected_status":"assigned"}')"
expect "administrator sign-in for the status checks" 200 "$(sign_in lifecycle_admin admin@isolated.test "$ADMIN_PW")"
expect "administrators cannot change the status" 403 "$(status_code lifecycle_admin '{"status":"in_progress","expected_status":"assigned"}')"
expect "the legacy alias refuses the reviewer the same way" 403 "$(status_code reviewer '{"status":"in_progress","expected_status":"assigned"}' "$BASE/api/staff/concerns/${A_ID}/status")"
expect "the legacy alias carries the Deprecation header" 1 "$(as reviewer -D - -o /dev/null -X POST -H 'Content-Type: application/json' -d '{"status":"in_progress","expected_status":"assigned"}' "$BASE/api/staff/concerns/${A_ID}/status" | grep -ci '^deprecation: @')"
expect "skipping straight to Resolved is refused" 409 "$(status_code worker '{"status":"resolved","expected_status":"assigned","remarks":"Skipping the in-progress step."}')"
STARTED="$(send worker POST "/api/v1/staff/concerns/${A_ID}/status" '{"status":"in_progress","expected_status":"assigned","internal_note":"Crew scheduled for Tuesday (internal only)."}')"
expect "the assignee starts work" "in_progress||1" "$(echo "$STARTED" | json data.status)|$(echo "$STARTED" | json data.permissions.can_start_work)|$(echo "$STARTED" | json data.permissions.can_resolve)"
expect "a stale expected status is refused" 409 "$(status_code worker '{"status":"in_progress","expected_status":"assigned"}')"
expect "resolving without a remark is refused" "Describe how the concern was resolved. The resident will see this." "$(send worker POST "/api/v1/staff/concerns/${A_ID}/status" '{"status":"resolved","expected_status":"in_progress"}' | json errors.remarks.0)"
RESOLVED="$(send worker POST "/api/v1/staff/concerns/${A_ID}/status" '{"status":"resolved","expected_status":"in_progress","remarks":"The damaged post was replaced and the light works again.","internal_note":"Spare post taken from the warehouse (internal only)."}')"
expect "the assignee resolves the concern" "resolved||" "$(echo "$RESOLVED" | json data.status)|$(echo "$RESOLVED" | json data.permissions.can_start_work)|$(echo "$RESOLVED" | json data.permissions.can_resolve)"
expect "a resolved concern cannot be changed" 409 "$(status_code worker '{"status":"in_progress","expected_status":"resolved"}')"
expect "the history has two private notes and one resolution entry" "2|1" "$(dbq "echo App\Models\ConcernStatusHistory::where('concern_id', ${A_ID})->where('is_public', false)->whereIn('new_status', ['in_progress', 'resolved'])->count().'|'.App\Models\ConcernStatusHistory::where('concern_id', ${A_ID})->where('is_resolution', true)->count();")"
TRACK_A="$(track "$REF_A")"
expect "resident sees the resolution remark" "resolved|5|The damaged post was replaced and the light works again.|1" "$(echo "$TRACK_A" | json data.status)|$(echo "$TRACK_A" | jcount data.timeline)|$(echo "$TRACK_A" | json data.timeline.4.remarks)|$(echo "$TRACK_A" | json data.timeline.4.is_resolution)"
expect "resident sees the interim in-progress wording" "The responsible office has started working on your concern." "$(echo "$TRACK_A" | json data.timeline.3.remarks)"
expect "resident never sees internal notes or staff names" 0 "$(echo "$TRACK_A" | grep -ci 'internal only\|warehouse\|Isolated Field Worker')"

# ----------------------------------------------------- no category: manual classification
DETAIL_B="$(as reviewer "$BASE/api/v1/staff/concerns/${B_ID}")"
AI_B="$(echo "$DETAIL_B" | json data.ai_recommendation.ai_id)"
expect "no matching category is shown as uncertain without a suggestion" "completed||1" "$(echo "$DETAIL_B" | json data.ai_recommendation.result_status)|$(echo "$DETAIL_B" | json data.ai_recommendation.has_suggestion)|$(echo "$DETAIL_B" | json data.ai_recommendation.uncertain)"
expect "no destination is configured for the manual category" 0 "$(as reviewer "$BASE/api/v1/staff/concerns/${B_ID}/routing-options?category_id=${SAFETY}" | jcount data.destinations)"
expect "an unconfigured office cannot be assigned" 422 "$(code reviewer -X POST -H 'Content-Type: application/json' -d "{\"ai_id\":${AI_B},\"category_id\":${SAFETY},\"office_id\":${OFFICE_ID},\"personnel_id\":${WORKER_PERSONNEL}}" "$BASE/api/v1/staff/concerns/${B_ID}/review")"
MANUAL_B="$(send reviewer POST "/api/v1/staff/concerns/${B_ID}/review" "{\"ai_id\":${AI_B},\"category_id\":${SAFETY}}")"
expect "the category is confirmed without remarks or a destination" "for_review|Public Safety||" "$(echo "$MANUAL_B" | json data.status)|$(echo "$MANUAL_B" | json data.category)|$(echo "$MANUAL_B" | json data.office)|$(echo "$MANUAL_B" | json data.ai_recommendation.review_outcome)"

# ------------------------------------------------------------ re-analysis and stale IDs
FIRST_C="$(as reviewer "$BASE/api/v1/staff/concerns/${C_ID}" | json data.ai_recommendation.ai_id)"
expect "re-analysis is queued" 202 "$(code reviewer -X POST "$BASE/api/v1/staff/concerns/${C_ID}/ai-analysis")"
work
expect "re-analysis adds a second row without another status entry" "2|1" "$(dbq "echo App\\Models\\AiClassification::where('concern_id', ${C_ID})->count().'|'.App\\Models\\ConcernStatusHistory::where('concern_id', ${C_ID})->where('new_status', 'for_review')->count();")"
expect "the earlier suggestion can no longer be confirmed" 409 "$(code reviewer -X POST -H 'Content-Type: application/json' -d "{\"ai_id\":${FIRST_C},\"category_id\":${SANITATION}}" "$BASE/api/v1/staff/concerns/${C_ID}/review")"
LATEST_C="$(as reviewer "$BASE/api/v1/staff/concerns/${C_ID}" | json data.ai_recommendation.ai_id)"
expect "the latest suggestion can be confirmed" for_review "$(send reviewer POST "/api/v1/staff/concerns/${C_ID}/review" "{\"ai_id\":${LATEST_C},\"category_id\":${SANITATION}}" | json data.status)"

# ---------------------------------------------------------- manual review without AI
REF_D="$(submit 'Pedro Lim' 'Purok 5' 'Stray dogs gather near the school gate every morning.' | json data.reference_no)"
D_ID="$(id_of "$REF_D")"
expect "manual review works before any analysis" for_review "$(send reviewer POST "/api/v1/staff/concerns/${D_ID}/review" "{\"ai_id\":null,\"category_id\":${SAFETY}}" | json data.status)"
work
expect "the analysis queued earlier is skipped for a classified concern" 0 "$(dbq "echo App\\Models\\AiClassification::where('concern_id', ${D_ID})->count();")"

# ---------------------------------------------------------------- list and dashboard
expect "awaiting-review filter excludes the assigned concern" 3 "$(as reviewer "$BASE/api/v1/staff/concerns?awaiting_review=1" | jcount data)"
expect "list shows the AI suggestion beside the confirmed category" "Infrastructure|Infrastructure|1" "$(as reviewer "$BASE/api/v1/staff/concerns?search=${REF_A}" | php -r '$r = json_decode(stream_get_contents(STDIN), true)["data"][0]; echo $r["ai_category"]."|".$r["category"]."|".($r["confirmed"] ? 1 : 0);')"
expect "administrator sign-in" 200 "$(sign_in admin admin@isolated.test "$ADMIN_PW")"
expect "administrators see the AI readiness flag" 1 "$(as admin "$BASE/api/v1/staff/overview" | json data.ai_service_configured)"
expect "other staff do not" "" "$(as reviewer "$BASE/api/v1/staff/overview" | json data.ai_service_configured)"

# ------------------------------------------------------------- logs and isolation proof
kill "$SERVER_PID" 2>/dev/null; wait "$SERVER_PID" 2>/dev/null; SERVER_PID=""
expect "analyses were logged" 1 "$([ "$(grep -c 'Concern AI analysis recorded' "$WORK/worker.log")" -ge 4 ] && echo 1 || echo 0)"
expect "logs contain no resident text or contact details" 0 "$(cat "$WORK/server.log" "$WORK/worker.log" | grep -ci 'streetlight\|karaoke\|09171234567\|maria@isolated\|Maria Santos')"
snapshot > "$WORK/storage-after.txt"
if diff -q "$WORK/storage-before.txt" "$WORK/storage-after.txt" >/dev/null; then
  pass "real backend/storage unchanged"
else
  fail "real backend/storage changed:"; diff "$WORK/storage-before.txt" "$WORK/storage-after.txt"
fi

echo
if [ "$FAILED" -eq 0 ]; then echo "All isolated AI review checks passed."; else echo "Some isolated AI review checks FAILED."; fi
exit "$FAILED"
