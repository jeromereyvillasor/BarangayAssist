#!/usr/bin/env bash
#
# Isolated end-to-end HTTP check for Phase 4 (citizen concerns).
#
# Starts a throwaway Laravel server on a scratch SQLite database and runs the
# real HTTP flow with cookies and CSRF: submission, validation, tracking, staff
# sign-in, list, detail, and the protected photo download.
#
# Isolation guarantees:
#   - Database:  a new SQLite file in a temp directory (never barangayassist_db).
#   - Uploads:   UPLOADS_ROOT points into the temp directory.
#   - Cache, sessions, rate limits: stored in the scratch SQLite database.
#   - Logs: stderr. Compiled views: temp directory.
#   - backend/storage is snapshotted before and after; any change fails the run.
#
# Usage (Git Bash, from anywhere):   bash backend/tests/Http/isolated-concern-flow.sh
# Optional: PORT=8011 bash backend/tests/Http/isolated-concern-flow.sh
set -uo pipefail

BACKEND="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$BACKEND"
PORT="${PORT:-8010}"
BASE="http://127.0.0.1:${PORT}"
WORK="$(mktemp -d)"
JAR="$WORK/cookies.txt"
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
# curl is a native Windows program: give it Windows-style paths for uploaded files.
winpath() { cygpath -m "$1" 2>/dev/null || echo "$1"; }
snapshot() { find storage -type f ! -name .gitignore -printf '%P %s %T@\n' | sort; }
xsrf() { php -r 'echo urldecode($argv[1]);' "$(grep XSRF-TOKEN "$JAR" | awk '{print $7}')"; }
req() { curl -s -c "$JAR" -b "$JAR" -H 'Accept: application/json' -H 'X-Requested-With: XMLHttpRequest' -H "Referer: ${BASE}/" "$@"; }

if curl -s -o /dev/null "$BASE" 2>/dev/null; then
  echo "Port ${PORT} is already in use. Set PORT to a free port." >&2
  exit 2
fi

# ---------------------------------------------------------------- environment
export APP_URL="$BASE"
export DB_CONNECTION=sqlite
export DB_DATABASE="$WORK/database.sqlite"
export UPLOADS_ROOT="$WORK/uploads"
export UPLOAD_DISK=uploads
export CACHE_STORE=database
export SESSION_DRIVER=database
export QUEUE_CONNECTION=sync
export LOG_CHANNEL=stderr
export VIEW_COMPILED_PATH="$WORK/views"
export SANCTUM_STATEFUL_DOMAINS="127.0.0.1:${PORT}"
# No external AI: synthetic descriptions must never reach Anthropic, whatever .env says.
export AI_PROVIDER=
export AI_API_KEY=
export AI_EXTERNAL_CALLS_ENABLED=false
mkdir -p "$UPLOADS_ROOT" "$VIEW_COMPILED_PATH"
touch "$DB_DATABASE"

case "$DB_DATABASE" in
  "$WORK"/*) ;;
  *) echo "Refusing to run: DB_DATABASE is not inside the temp directory." >&2; exit 2 ;;
esac

# Belt and braces: confirm the effective classifier is the "not configured" one before any submission.
CLASSIFIER="$(php artisan tinker --execute='echo get_class(app(App\Services\Ai\Contracts\ConcernClassifier::class));' 2>/dev/null | tr -d '\r\n')"
[ "$CLASSIFIER" = 'App\Services\Ai\UnconfiguredClassifier' ] || { echo "Refusing to run: an AI classifier is active ($CLASSIFIER)." >&2; exit 2; }

snapshot > "$WORK/storage-before.txt"

echo "Scratch directory: $WORK"
php artisan migrate --force --no-interaction >/dev/null || { echo "migrate failed" >&2; exit 1; }
php artisan db:seed --force --no-interaction >/dev/null || { echo "db:seed failed" >&2; exit 1; }

PASSWORD="$(php -r 'echo bin2hex(random_bytes(12));')"
php artisan tinker --execute="App\Models\User::create(['role_id' => App\Models\Role::where('role_key', 'authorized_personnel')->value('role_id'), 'full_name' => 'Isolated Test Reviewer', 'email' => 'reviewer@isolated.test', 'password_hash' => '${PASSWORD}', 'account_status' => 'active']);" >/dev/null

# A JPEG carrying an EXIF segment with a fake GPS marker.
php -r '$i = imagecreatetruecolor(320, 240); ob_start(); imagejpeg($i, null, 90); $j = ob_get_clean();
$t = "SECRET-GPS-14.1021N-121.4843E\0";
$tiff = "MM".pack("n", 42).pack("N", 8).pack("n", 1).pack("nnNN", 0x010E, 2, strlen($t), 26).pack("N", 0).$t;
$a = "Exif\0\0".$tiff; file_put_contents($argv[1], substr($j, 0, 2)."\xFF\xE1".pack("n", strlen($a) + 2).$a.substr($j, 2));' "$WORK/photo.jpg"
printf 'not an image' > "$WORK/fake.jpg"

# PHP's built-in server receives this script's environment directly. Laravel's
# router script treats the working directory as the public root, so start it there.
(cd public && exec php -S "127.0.0.1:${PORT}" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) >"$WORK/server.log" 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 50); do curl -s -o /dev/null "$BASE/up" && break; sleep 0.2; done

# Refuse to continue against a server that is not answering with the API's JSON.
HEALTH="$(curl -s "$BASE/api/v1/health")"
if [ "$(echo "$HEALTH" | json data.api)" != "ok" ]; then
  echo "The isolated server did not start correctly. Response: ${HEALTH:0:300}" >&2
  echo "Server log:" >&2; tail -20 "$WORK/server.log" >&2
  exit 1
fi
if [ "$(echo "$HEALTH" | json data.database)" != "connected" ]; then
  echo "The isolated server could not reach its scratch database." >&2
  exit 1
fi

# ----------------------------------------------------------------- the checks
expect "health check" 200 "$(req -o /dev/null -w '%{http_code}' "$BASE/api/v1/health")"
expect "submission without CSRF token is refused" 419 \
  "$(req -o /dev/null -w '%{http_code}' -F barangay_id=1 -F submitter_name=X "$BASE/api/v1/public/concerns")"

req -o /dev/null "$BASE/sanctum/csrf-cookie"

BODY="$(req -H "X-XSRF-TOKEN: $(xsrf)" \
  -F barangay_id=28 -F submitter_name='Maria Santos' -F contact_number='+63 917 123 4567' -F contact_email='maria@isolated.test' \
  -F location='Purok 3, near the basketball court' -F description='The streetlight near the basketball court has been out for three nights.' \
  -F category_id=1 -F status=resolved -F "photo=@$(winpath "$WORK/photo.jpg");type=image/jpeg" "$BASE/api/v1/public/concerns")"
REF="$(echo "$BODY" | json data.reference_no)"
expect "submission accepted with status submitted" submitted "$(echo "$BODY" | json data.status)"
if [[ "$REF" =~ ^BA-C-[0-9]{4}-[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{8}$ ]]; then pass "reference number format ($REF)"; else fail "reference number format ($REF)"; fi
expect "submission response does not echo personal data" "" "$(echo "$BODY" | grep -o 'Maria\|09171234567')"

expect "invalid phone and short description rejected" 422 "$(req -o /dev/null -w '%{http_code}' -H "X-XSRF-TOKEN: $(xsrf)" \
  -F barangay_id=28 -F submitter_name='Juan Cruz' -F contact_number=12345 -F location='Purok 1' -F description='Too short' "$BASE/api/v1/public/concerns")"
FAKE="$(req -H "X-XSRF-TOKEN: $(xsrf)" -F barangay_id=28 -F submitter_name='Juan Cruz' -F contact_number=09181234567 \
  -F location='Purok 1' -F description='Garbage has not been collected for a week now.' -F "photo=@$(winpath "$WORK/fake.jpg");type=image/jpeg" "$BASE/api/v1/public/concerns")"
expect "disguised image rejected with a single message" '["The photo must be a JPG, PNG, or WebP image."]' "$(echo "$FAKE" | json errors.photo)"

LOWER_REF="$(echo "$REF" | tr 'A-Z' 'a-z')"
TRACK="$(req -H "X-XSRF-TOKEN: $(xsrf)" -H 'Content-Type: application/json' \
  -d "{\"reference_no\":\" ${LOWER_REF} \",\"contact_number\":\"0917-123-4567\"}" "$BASE/api/v1/public/concerns/track")"
expect "tracking works with a lowercase reference and dashed number" "$REF" "$(echo "$TRACK" | json data.reference_no)"
expect "tracking never shows the submitter" "" "$(echo "$TRACK" | grep -o 'Maria\|09171234567\|maria@')"
expect "category stays empty until staff review" "" "$(echo "$TRACK" | json data.category)"

WRONG="$(req -w ' %{http_code}' -H "X-XSRF-TOKEN: $(xsrf)" -H 'Content-Type: application/json' \
  -d "{\"reference_no\":\"${REF}\",\"contact_number\":\"09998887777\"}" "$BASE/api/v1/public/concerns/track")"
UNKNOWN="$(req -w ' %{http_code}' -H "X-XSRF-TOKEN: $(xsrf)" -H 'Content-Type: application/json' \
  -d '{"reference_no":"BA-C-2026-ZZZZZZZZ","contact_number":"09171234567"}' "$BASE/api/v1/public/concerns/track")"
expect "wrong number and unknown reference give identical 404s" "$WRONG" "$UNKNOWN"
expect "not-found status" 404 "${WRONG##* }"

expect "staff list requires sign-in" 401 "$(req -o /dev/null -w '%{http_code}' "$BASE/api/v1/staff/concerns")"
expect "staff sign-in" 200 "$(req -o /dev/null -w '%{http_code}' -H "X-XSRF-TOKEN: $(xsrf)" -H 'Content-Type: application/json' \
  -d "{\"email\":\"reviewer@isolated.test\",\"password\":\"${PASSWORD}\"}" "$BASE/api/v1/auth/login")"

LIST="$(req "$BASE/api/v1/staff/concerns")"
expect "staff list shows the concern" 1 "$(echo "$LIST" | json meta.total)"
expect "staff list omits contact details" "" "$(echo "$LIST" | grep -o '09171234567')"

ID="$(echo "$LIST" | json data.0.concern_id)"
DETAIL="$(req "$BASE/api/v1/staff/concerns/${ID}")"
expect "staff detail shows the contact number" 09171234567 "$(echo "$DETAIL" | json data.submitter.contact_number)"
URL="$(echo "$DETAIL" | json data.attachments.0.url)"

HEADERS="$(req -D - -o "$(winpath "$WORK/downloaded.jpg")" "${BASE}${URL}")"
expect "photo download" 200 "$(echo "$HEADERS" | head -1 | awk '{print $2}')"
expect "photo served with nosniff" 1 "$(echo "$HEADERS" | grep -ci '^x-content-type-options: nosniff')"
expect "downloaded photo has no GPS marker" 0 "$(grep -c 'SECRET-GPS' "$WORK/downloaded.jpg")"
expect "downloaded photo has no EXIF segment" 0 "$(grep -c 'Exif' "$WORK/downloaded.jpg")"
expect "photo stored in the scratch uploads root" 1 "$(find "$UPLOADS_ROOT" -type f | wc -l | tr -d ' ')"
expect "no public /storage route" 404 "$(req -o /dev/null -w '%{http_code}' "$BASE/storage/concerns/${ID}/x.jpg")"

expect "sign-out" 200 "$(req -o /dev/null -w '%{http_code}' -X POST -H "X-XSRF-TOKEN: $(xsrf)" "$BASE/api/v1/auth/logout")"
expect "photo download refused after sign-out" 401 "$(req -o /dev/null -w '%{http_code}' "${BASE}${URL}")"

# ------------------------------------------------------------- isolation proof
kill "$SERVER_PID" 2>/dev/null; wait "$SERVER_PID" 2>/dev/null; SERVER_PID=""
snapshot > "$WORK/storage-after.txt"
if diff -q "$WORK/storage-before.txt" "$WORK/storage-after.txt" >/dev/null; then
  pass "real backend/storage unchanged"
else
  fail "real backend/storage changed:"
  diff "$WORK/storage-before.txt" "$WORK/storage-after.txt"
fi

echo
if [ "$FAILED" -eq 0 ]; then echo "All isolated HTTP checks passed."; else echo "Some isolated HTTP checks FAILED."; fi
exit "$FAILED"
