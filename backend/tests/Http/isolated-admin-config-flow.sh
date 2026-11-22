#!/usr/bin/env bash
#
# Isolated end-to-end HTTP check for Phase 5 (administrative configuration).
#
# Starts a throwaway Laravel server on a scratch SQLite database and runs the
# configuration workflow over real HTTP with cookies and CSRF: offices, staff
# accounts, personnel, routing destinations, categories, and barangays, plus
# the authorization rules for non-administrators.
#
# Isolation: same guarantees as isolated-concern-flow.sh. Database, uploads,
# cache, sessions, and compiled views live in a temp directory; logs go to
# stderr; backend/storage is snapshotted before and after.
#
# Usage (Git Bash):   bash backend/tests/Http/isolated-admin-config-flow.sh
set -uo pipefail

BACKEND="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$BACKEND"
PORT="${PORT:-8011}"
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

# One cookie jar per signed-in user.
xsrf() { php -r 'echo urldecode($argv[1]);' "$(grep XSRF-TOKEN "$1" | awk '{print $7}')"; }
as() { local jar="$WORK/$1.cookies"; shift; curl -s -c "$jar" -b "$jar" -H 'Accept: application/json' -H 'X-Requested-With: XMLHttpRequest' -H "Referer: ${BASE}/" -H "X-XSRF-TOKEN: $(xsrf "$jar" 2>/dev/null)" "$@"; }
code() { local who="$1"; shift; as "$who" -o /dev/null -w '%{http_code}' "$@"; }
send() { local who="$1" method="$2" path="$3" body="$4"; as "$who" -X "$method" -H 'Content-Type: application/json' -d "$body" "$BASE$path"; }
sign_in() { as "$1" -o /dev/null "$BASE/sanctum/csrf-cookie"; code "$1" -X POST -H 'Content-Type: application/json' -d "{\"email\":\"$2\",\"password\":\"$3\"}" "$BASE/api/v1/auth/login"; }

if curl -s -o /dev/null "$BASE" 2>/dev/null; then
  echo "Port ${PORT} is already in use. Set PORT to a free port." >&2
  exit 2
fi

export APP_URL="$BASE" DB_CONNECTION=sqlite DB_DATABASE="$WORK/database.sqlite" UPLOADS_ROOT="$WORK/uploads" UPLOAD_DISK=uploads \
  CACHE_STORE=database SESSION_DRIVER=database QUEUE_CONNECTION=sync LOG_CHANNEL=stderr VIEW_COMPILED_PATH="$WORK/views" \
  SANCTUM_STATEFUL_DOMAINS="127.0.0.1:${PORT}" AI_PROVIDER= AI_API_KEY= AI_EXTERNAL_CALLS_ENABLED=false
mkdir -p "$UPLOADS_ROOT" "$VIEW_COMPILED_PATH"
touch "$DB_DATABASE"
case "$DB_DATABASE" in "$WORK"/*) ;; *) echo "Refusing to run: DB_DATABASE is not inside the temp directory." >&2; exit 2 ;; esac

snapshot > "$WORK/storage-before.txt"
echo "Scratch directory: $WORK"
php artisan migrate --force --no-interaction >/dev/null || { echo "migrate failed" >&2; exit 1; }
php artisan db:seed --force --no-interaction >/dev/null || { echo "db:seed failed" >&2; exit 1; }

ADMIN_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
REVIEWER_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
STAFF_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
php artisan tinker --execute="
\$role = fn (\$k) => App\Models\Role::where('role_key', \$k)->value('role_id');
App\Models\User::create(['role_id' => \$role('administrator'), 'full_name' => 'Isolated Test Admin', 'email' => 'admin@isolated.test', 'password_hash' => '${ADMIN_PW}', 'account_status' => 'active']);
App\Models\User::create(['role_id' => \$role('authorized_personnel'), 'full_name' => 'Isolated Test Reviewer', 'email' => 'reviewer@isolated.test', 'password_hash' => '${REVIEWER_PW}', 'account_status' => 'active']);
" >/dev/null

(cd public && exec php -S "127.0.0.1:${PORT}" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) >"$WORK/server.log" 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 50); do curl -s -o /dev/null "$BASE/up" && break; sleep 0.2; done
if [ "$(curl -s "$BASE/api/v1/health" | json data.database)" != "connected" ]; then
  echo "The isolated server did not start correctly." >&2; tail -20 "$WORK/server.log" >&2; exit 1
fi

# ------------------------------------------------------------------ access rules
expect "signed-out admin request is a JSON 401" 401 "$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: text/html' "$BASE/api/v1/admin/offices")"
expect "authorized personnel sign-in" 200 "$(sign_in reviewer reviewer@isolated.test "$REVIEWER_PW")"
expect "authorized personnel cannot open configuration" 403 "$(code reviewer "$BASE/api/v1/admin/offices")"
expect "authorized personnel cannot create offices" 403 "$(code reviewer -X POST -H 'Content-Type: application/json' -d '{"office_name":"Test Office"}' "$BASE/api/v1/admin/offices")"
expect "administrator sign-in" 200 "$(sign_in admin admin@isolated.test "$ADMIN_PW")"
expect "lookups load" 36 "$(as admin "$BASE/api/v1/admin/lookups" | php -r 'echo count(json_decode(stream_get_contents(STDIN), true)["data"]["barangays"]);')"
expect "configuration request without CSRF token is refused" 419 "$(curl -s -o /dev/null -w '%{http_code}' -c "$WORK/admin.cookies" -b "$WORK/admin.cookies" -H 'Accept: application/json' -H "Referer: ${BASE}/" -X POST -H 'Content-Type: application/json' -d '{"office_name":"No Token Office"}' "$BASE/api/v1/admin/offices")"

# ---------------------------------------------------------------------- offices
MUNI="$(send admin POST /api/v1/admin/offices '{"office_name":"Test Municipal Office","description":"Isolated test data"}')"
MUNI_ID="$(echo "$MUNI" | json data.office_id)"
expect "municipal office created" municipal "$(echo "$MUNI" | json data.level)"
expect "duplicate municipal office rejected (NULL barangay)" 422 "$(code admin -X POST -H 'Content-Type: application/json' -d '{"office_name":"test municipal office"}' "$BASE/api/v1/admin/offices")"
BRGY_OFFICE="$(send admin POST /api/v1/admin/offices '{"office_name":"Test Barangay Office","barangay_id":28}')"
BRGY_OFFICE_ID="$(echo "$BRGY_OFFICE" | json data.office_id)"
expect "barangay office created" Poblacion "$(echo "$BRGY_OFFICE" | json data.barangay.barangay_name)"

# ---------------------------------------------------------------- staff accounts
ADMIN_ID="$(as admin "$BASE/api/v1/auth/me" | json data.user_id)"
STAFF="$(send admin POST /api/v1/admin/users "{\"full_name\":\"Isolated Field Worker\",\"email\":\"Worker@Isolated.test\",\"role\":\"assigned_personnel\",\"password\":\"${STAFF_PW}\",\"password_confirmation\":\"${STAFF_PW}\"}")"
STAFF_ID="$(echo "$STAFF" | json data.user_id)"
expect "staff account created with a lower-cased email" worker@isolated.test "$(echo "$STAFF" | json data.email)"
expect "account response has no password data" "" "$(echo "$STAFF" | grep -o 'password\|\$2y\$')"
expect "web cannot create an administrator" 422 "$(code admin -X POST -H 'Content-Type: application/json' -d "{\"full_name\":\"X Admin\",\"email\":\"x@isolated.test\",\"role\":\"administrator\",\"password\":\"${STAFF_PW}\",\"password_confirmation\":\"${STAFF_PW}\"}" "$BASE/api/v1/admin/users")"
expect "web cannot promote staff to administrator" 422 "$(code admin -X PATCH -H 'Content-Type: application/json' -d '{"role":"administrator"}' "$BASE/api/v1/admin/users/${STAFF_ID}")"
expect "administrator cannot edit their own account on the web" 403 "$(code admin -X PATCH -H 'Content-Type: application/json' -d '{"account_status":"inactive"}' "$BASE/api/v1/admin/users/${ADMIN_ID}")"

# ---------------------------------------------------------------------- personnel
PERSON="$(send admin POST /api/v1/admin/personnel "{\"user_id\":${STAFF_ID},\"office_id\":${MUNI_ID},\"position\":\"Test field worker\"}")"
PERSON_ID="$(echo "$PERSON" | json data.personnel_id)"
expect "staff linked to the municipal office" "Test Municipal Office" "$(echo "$PERSON" | json data.office.office_name)"
expect "duplicate personnel link rejected" 422 "$(code admin -X POST -H 'Content-Type: application/json' -d "{\"user_id\":${STAFF_ID},\"office_id\":${MUNI_ID},\"position\":\"Again\"}" "$BASE/api/v1/admin/personnel")"

# ------------------------------------------------------------- routing destinations
# Automatic routing: municipality-wide rules only, municipal offices only, one active rule per category.
RULE="$(send admin POST /api/v1/admin/routing-destinations "{\"category_id\":1,\"office_id\":${MUNI_ID},\"personnel_id\":${PERSON_ID}}")"
RULE_ID="$(echo "$RULE" | json data.routing_id)"
expect "municipality-wide routing rule created" "all_barangays|" "$(echo "$RULE" | json data.scope)|$(echo "$RULE" | json data.legacy)"
expect "duplicate rule for the same office rejected" 422 "$(code admin -X POST -H 'Content-Type: application/json' -d "{\"category_id\":1,\"office_id\":${MUNI_ID}}" "$BASE/api/v1/admin/routing-destinations")"
SECOND_ID="$(send admin POST /api/v1/admin/offices '{"office_name":"Test Second Municipal Office"}' | json data.office_id)"
expect "a second active rule for the category is rejected" 422 "$(code admin -X POST -H 'Content-Type: application/json' -d "{\"category_id\":1,\"office_id\":${SECOND_ID}}" "$BASE/api/v1/admin/routing-destinations")"
expect "barangay-specific rules are no longer accepted" 422 "$(code admin -X POST -H 'Content-Type: application/json' -d "{\"category_id\":2,\"office_id\":${MUNI_ID},\"barangay_id\":28}" "$BASE/api/v1/admin/routing-destinations")"
expect "barangay offices are not routing destinations" 422 "$(code admin -X POST -H 'Content-Type: application/json' -d "{\"category_id\":2,\"office_id\":${BRGY_OFFICE_ID}}" "$BASE/api/v1/admin/routing-destinations")"
PREVIEW="$(as admin "$BASE/api/v1/admin/routing-destinations/preview?category_id=1&barangay_id=28")"
expect "preview shows the one municipal route and ignores the barangay" "1|Test Municipal Office|Isolated Field Worker" "$(echo "$PREVIEW" | jcount data)|$(echo "$PREVIEW" | json data.0.office.office_name)|$(echo "$PREVIEW" | json data.0.default_personnel.full_name)"
expect "preview without a barangay gives the same route" "Test Municipal Office" "$(as admin "$BASE/api/v1/admin/routing-destinations/preview?category_id=1" | json data.0.office.office_name)"
expect "coverage marks the category as routed" "routed|1" "$(as admin "$BASE/api/v1/admin/routing-destinations/coverage" | php -r 'foreach (json_decode(stream_get_contents(STDIN), true)["data"] as $c) { if ($c["category_id"] === 1) echo $c["routing_status"]."|".($c["covered"] ? 1 : 0); }')"
expect "the rule can be deactivated and the second office takes over" "inactive|201" "$(send admin PATCH "/api/v1/admin/routing-destinations/${RULE_ID}" '{"status":"inactive"}' | json data.status)|$(code admin -X POST -H 'Content-Type: application/json' -d "{\"category_id\":1,\"office_id\":${SECOND_ID}}" "$BASE/api/v1/admin/routing-destinations")"
expect "reactivating the first rule is refused while the second is active" 422 "$(code admin -X PATCH -H 'Content-Type: application/json' -d '{"status":"active"}' "$BASE/api/v1/admin/routing-destinations/${RULE_ID}")"

# ---------------------------------------------------- categories and barangays
CAT_ID="$(send admin POST /api/v1/admin/categories '{"category_name":"Isolated Test Category"}' | json data.category_id)"
expect "category deactivated" inactive "$(send admin PATCH "/api/v1/admin/categories/${CAT_ID}" '{"status":"inactive"}' | json data.status)"
expect "barangay deactivated" inactive "$(send admin PATCH /api/v1/admin/barangays/36 '{"status":"inactive"}' | json data.status)"
expect "inactive barangay hidden from the public form" 35 "$(curl -s -H 'Accept: application/json' "$BASE/api/v1/public/barangays" | php -r 'echo count(json_decode(stream_get_contents(STDIN), true)["data"]);')"

# --------------------------------------- password reset and deactivation end sessions
expect "assigned personnel sign-in" 200 "$(sign_in staff worker@isolated.test "$STAFF_PW")"
expect "assigned personnel cannot open configuration" 403 "$(code staff "$BASE/api/v1/admin/personnel")"
expect "authorized personnel session active before the reset" 200 "$(code reviewer "$BASE/api/v1/staff/overview")"
NEW_STAFF_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
expect "administrator resets the staff password" 1 "$(send admin POST "/api/v1/admin/users/${STAFF_ID}/password" "{\"password\":\"${NEW_STAFF_PW}\",\"password_confirmation\":\"${NEW_STAFF_PW}\"}" | json data.password_reset)"
expect "the reset account's existing session is signed out" 401 "$(code staff "$BASE/api/v1/staff/overview")"
expect "another user's session is unaffected by the reset" 200 "$(code reviewer "$BASE/api/v1/staff/overview")"
expect "the administrator's own session is unaffected" 200 "$(code admin "$BASE/api/v1/admin/lookups")"
expect "the old password no longer works" 422 "$(sign_in staff worker@isolated.test "$STAFF_PW")"
expect "the new password works" 200 "$(sign_in staff worker@isolated.test "$NEW_STAFF_PW")"
expect "administrator deactivates the staff account" inactive "$(send admin PATCH "/api/v1/admin/users/${STAFF_ID}" '{"account_status":"inactive"}' | json data.account_status)"
expect "the deactivated account's session is signed out" 401 "$(code staff "$BASE/api/v1/staff/overview")"
expect "the deactivated account cannot sign in again" 403 "$(sign_in staff worker@isolated.test "$NEW_STAFF_PW")"
expect "records cannot be deleted" 405 "$(code admin -X DELETE "$BASE/api/v1/admin/offices/${MUNI_ID}")"

# ------------------------------------------------- routing does not depend on the barangay
expect "administrator deactivates Poblacion" inactive "$(send admin PATCH /api/v1/admin/barangays/28 '{"status":"inactive"}' | json data.status)"
expect "municipality-wide routing is the same for that barangay" "Test Second Municipal Office" "$(as admin "$BASE/api/v1/admin/routing-destinations/preview?category_id=1&barangay_id=28" | json data.0.office.office_name)"
expect "staff barangay list still includes the inactive barangay" inactive "$(as reviewer "$BASE/api/v1/staff/barangays" | php -r 'foreach (json_decode(stream_get_contents(STDIN), true)["data"] as $b) { if ($b["barangay_id"] === 28) echo $b["status"]; }')"
expect "status filters reject unsupported values" 422 "$(code admin "$BASE/api/v1/admin/offices?status=locked")"

# ------------------------------------------------------------- isolation proof
kill "$SERVER_PID" 2>/dev/null; wait "$SERVER_PID" 2>/dev/null; SERVER_PID=""
snapshot > "$WORK/storage-after.txt"
if diff -q "$WORK/storage-before.txt" "$WORK/storage-after.txt" >/dev/null; then
  pass "real backend/storage unchanged"
else
  fail "real backend/storage changed:"; diff "$WORK/storage-before.txt" "$WORK/storage-after.txt"
fi

echo
if [ "$FAILED" -eq 0 ]; then echo "All isolated configuration checks passed."; else echo "Some isolated configuration checks FAILED."; fi
exit "$FAILED"
