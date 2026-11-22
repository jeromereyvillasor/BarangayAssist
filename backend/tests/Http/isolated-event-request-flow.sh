#!/usr/bin/env bash
#
# Isolated end-to-end HTTP check for Phase 7 (barangay event requests).
#
# Starts a throwaway Laravel server on a scratch SQLite database and exercises
# all nine event request endpoints over real HTTP with cookies and CSRF:
# submission (with real uploads), tracking, requester updates, the staff list,
# detail, document downloads, decisions, and internal notes, plus every role,
# CSRF, validation, privacy, session, and rate-limit rule.
#
# Isolation: same guarantees as isolated-concern-flow.sh. Database, uploads,
# cache, sessions, and compiled views live in a temp directory; logs go to
# stderr; backend/storage is snapshotted before and after. No queue worker runs.
#
# Usage (Git Bash):   bash backend/tests/Http/isolated-event-request-flow.sh
set -uo pipefail

BACKEND="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$BACKEND"
PORT="${PORT:-8017}"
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
json() { php -r '$v = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $v = is_array($v) ? ($v[$k] ?? null) : null; } echo $v === null ? "" : (is_scalar($v) ? (is_bool($v) ? ($v ? "true" : "false") : $v) : json_encode($v));' "$1"; }
jcount() { php -r '$v = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $v = is_array($v) ? ($v[$k] ?? null) : null; } echo is_array($v) ? count($v) : -1;' "$1"; }
winpath() { cygpath -m "$1" 2>/dev/null || echo "$1"; }
snapshot() { find storage -type f ! -name .gitignore -printf '%P %s %T@\n' | sort; }
dbq() { php artisan tinker --execute="$1" 2>/dev/null | tr -d '\r\n'; }

# One cookie jar per browser session ("public" is the requester).
xsrf() { php -r 'echo urldecode($argv[1]);' "$(grep XSRF-TOKEN "$1" | awk '{print $7}')"; }
as() { local jar="$WORK/$1.cookies"; shift; curl -s -c "$jar" -b "$jar" -H 'Accept: application/json' -H 'X-Requested-With: XMLHttpRequest' -H "Referer: ${BASE}/" -H "X-XSRF-TOKEN: $(xsrf "$jar" 2>/dev/null)" "$@"; }
code() { local who="$1"; shift; as "$who" -o /dev/null -w '%{http_code}' "$@"; }
send() { local who="$1" method="$2" path="$3" body="$4"; shift 4; as "$who" -X "$method" -H 'Content-Type: application/json' -d "$body" "$@" "$BASE$path"; }
sign_in() { as "$1" -o /dev/null "$BASE/sanctum/csrf-cookie"; code "$1" -X POST -H 'Content-Type: application/json' -d "{\"email\":\"$2\",\"password\":\"$3\"}" "$BASE/api/v1/auth/login"; }
track() { send public POST /api/v1/public/event-requests/track "{\"reference_no\":\"$1\",\"contact_number\":\"${2:-09171234567}\"}"; }
headers() { as reviewer -s -o /dev/null -D - "$BASE$1" | tr -d '\r'; }

DATE="$(php -r 'date_default_timezone_set("Asia/Manila"); echo date("Y-m-d", strtotime("+14 days"));')"
SOON="$(php -r 'date_default_timezone_set("Asia/Manila"); echo date("Y-m-d", strtotime("+1 day"));')"
# Event request fields as curl -F arguments; extra arguments override or add fields.
submit() {
  local title="$1"; shift
  as public -X POST -F barangay_id=28 -F 'organizer_name=Isolated Youth Organization' -F 'contact_number=0917 123 4567' \
    -F 'contact_email=organizer@isolated.test' -F "event_title=${title}" -F 'event_type=Sports or recreational activity' \
    -F 'purpose=A basketball league for the youth of Purok 3 to promote sports and community spirit.' -F "proposed_date=${DATE}" \
    -F 'proposed_start_time=08:00' -F 'proposed_end_time=17:00' -F 'proposed_venue=Barangay covered court' -F 'expected_attendees=120' \
    "$@" "$BASE/api/v1/public/event-requests"
}

if curl -s -o /dev/null "$BASE" 2>/dev/null; then
  echo "Port ${PORT} is already in use. Set PORT to a free port." >&2
  exit 2
fi

export APP_URL="$BASE" DB_CONNECTION=sqlite DB_DATABASE="$WORK/database.sqlite" UPLOADS_ROOT="$WORK/uploads" UPLOAD_DISK=uploads \
  CACHE_STORE=database SESSION_DRIVER=database QUEUE_CONNECTION=database LOG_CHANNEL=stderr VIEW_COMPILED_PATH="$WORK/views" \
  SANCTUM_STATEFUL_DOMAINS="127.0.0.1:${PORT}" EVENT_SUBMIT_MAX=100 EVENT_TRACK_PER_MINUTE=100 EVENT_RESUBMIT_MAX=100 \
  AI_PROVIDER= AI_API_KEY= AI_EXTERNAL_CALLS_ENABLED=false
mkdir -p "$UPLOADS_ROOT" "$VIEW_COMPILED_PATH"
touch "$DB_DATABASE"
case "$DB_DATABASE" in "$WORK"/*) ;; *) echo "Refusing to run: DB_DATABASE is not inside the temp directory." >&2; exit 2 ;; esac
[ "$(dbq 'echo DB::connection()->getDriverName()."|".basename(DB::connection()->getDatabaseName());')" = "sqlite|database.sqlite" ] || { echo "Refusing: not the scratch database." >&2; exit 2; }

snapshot > "$WORK/storage-before.txt"
echo "Scratch directory: $WORK"
php artisan migrate --force --no-interaction >/dev/null || { echo "migrate failed" >&2; exit 1; }
php artisan db:seed --force --no-interaction >/dev/null || { echo "db:seed failed" >&2; exit 1; }

ADMIN_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
REVIEWER_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
WORKER_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
RESIDENT_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
php artisan tinker --execute="
\$role = fn (\$k) => App\Models\Role::where('role_key', \$k)->value('role_id');
App\Models\User::create(['role_id' => \$role('administrator'), 'full_name' => 'Isolated Test Admin', 'email' => 'admin@isolated.test', 'password_hash' => '${ADMIN_PW}', 'account_status' => 'active']);
App\Models\User::create(['role_id' => \$role('authorized_personnel'), 'full_name' => 'Isolated Event Reviewer', 'email' => 'reviewer@isolated.test', 'password_hash' => '${REVIEWER_PW}', 'account_status' => 'active']);
App\Models\User::create(['role_id' => \$role('assigned_personnel'), 'full_name' => 'Isolated Field Worker', 'email' => 'worker@isolated.test', 'password_hash' => '${WORKER_PW}', 'account_status' => 'active']);
App\Models\User::create(['role_id' => \$role('resident'), 'full_name' => 'Isolated Resident', 'email' => 'resident@isolated.test', 'password_hash' => '${RESIDENT_PW}', 'account_status' => 'active']);
" >/dev/null

# Test files (test data only).
php -r '$i = imagecreatetruecolor(320, 200); imagefill($i, 0, 0, imagecolorallocate($i, 23, 63, 53)); imagepng($i, $argv[1]);' "$WORK/venue.png"
printf '%%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\ntrailer << /Root 1 0 R >>\n%%%%EOF\n' > "$WORK/letter.pdf"
printf '%%PDF-1.4\n1 0 obj << /Type /Catalog /OpenAction 2 0 R >> endobj\n2 0 obj << /S /JavaScript /JS (app.alert(1)) >> endobj\n%%%%EOF\n' > "$WORK/script.pdf"
printf 'just some text pretending to be a PDF\n' > "$WORK/fake.pdf"
head -c 6000000 /dev/zero | tr '\0' 'a' | { printf '%%PDF-1.4\n'; cat; } > "$WORK/large.pdf"
PNG="documents[]=@$(winpath "$WORK/venue.png");type=image/png"
PDF="documents[]=@$(winpath "$WORK/letter.pdf");type=application/pdf"

start_server() {
  (cd public && exec php -S "127.0.0.1:${PORT}" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) >>"$WORK/server.log" 2>&1 &
  SERVER_PID=$!
  for _ in $(seq 1 50); do curl -s -o /dev/null "$BASE/up" && break; sleep 0.2; done
}
start_server
[ "$(curl -s "$BASE/api/v1/health" | json data.database)" = "connected" ] || { echo "The isolated server did not start correctly." >&2; tail -20 "$WORK/server.log" >&2; exit 1; }

# ------------------------------------------------------------------ 1. event types
TYPES="$(curl -s -H 'Accept: application/json' "$BASE/api/v1/public/event-types")"
expect "GET /api/v1/public/event-types lists 7 interim types ending with Other" "7|Other" "$(echo "$TYPES" | jcount data)|$(echo "$TYPES" | json data.6)"

# ------------------------------------------------------------------ 2. submission
expect "submission without a CSRF token is refused" 419 "$(curl -s -o /dev/null -w '%{http_code}' -c "$WORK/nocsrf.cookies" -b "$WORK/nocsrf.cookies" -H 'Accept: application/json' -H "Referer: ${BASE}/" -X POST -F event_title=x "$BASE/api/v1/public/event-requests")"
as public -o /dev/null "$BASE/sanctum/csrf-cookie"
EMPTY="$(as public -X POST -F barangay_id= "$BASE/api/v1/public/event-requests")"
expect "empty submission returns 422 with field errors" "422-shape" "$( [ "$(echo "$EMPTY" | json success)" = "false" ] && [ -n "$(echo "$EMPTY" | json errors.event_title.0)" ] && [ -n "$(echo "$EMPTY" | json errors.contact_number.0)" ] && echo 422-shape)"
SUB="$(submit 'Isolated Youth Basketball League' -F "$PNG" -F "$PDF")"
REF="$(echo "$SUB" | json data.reference_no)"
expect "valid submission with two documents returns only reference, status, and time" "submitted|reference_no,status,submitted_at" "$(echo "$SUB" | json data.status)|$(echo "$SUB" | php -r 'echo implode(",", array_keys(json_decode(stream_get_contents(STDIN), true)["data"] ?? []));')"
expect "reference number has the BA-E-YYYY-XXXXXXXX format" 1 "$(php -r 'echo preg_match("/^BA-E-\d{4}-[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{8}$/", $argv[1]);' "$REF")"
expect "both documents were stored privately in the scratch uploads folder" 2 "$(find "$UPLOADS_ROOT/event-requests" -type f | wc -l)"
expect "duplicate open request is refused" "422|$(echo "An open event suggestion with this title and date already exists for this mobile number. Track it with the reference number you received.")" "$(submit '  isolated youth BASKETBALL league ' -o /dev/null -w '%{http_code}')|$(submit 'Isolated Youth Basketball League' | json errors.event_title.0)"
expect "PDF with JavaScript is refused" "documents.0" "$(submit 'Script PDF event' -F "documents[]=@$(winpath "$WORK/script.pdf");type=application/pdf" | php -r 'echo implode(",", array_keys(json_decode(stream_get_contents(STDIN), true)["errors"] ?? []));')"
expect "text file named .pdf is refused" 422 "$(submit 'Fake PDF event' -F "documents[]=@$(winpath "$WORK/fake.pdf");type=application/pdf" -o /dev/null -w '%{http_code}')"
expect "four documents are refused" "documents" "$(submit 'Four documents event' -F "$PNG" -F "$PNG" -F "$PDF" -F "$PDF" | php -r 'echo implode(",", array_keys(json_decode(stream_get_contents(STDIN), true)["errors"] ?? []));')"
expect "a 6 MB document is refused" 422 "$(submit 'Large document event' -F "documents[]=@$(winpath "$WORK/large.pdf");type=application/pdf" -o /dev/null -w '%{http_code}')"
expect "a date closer than the lead time is refused" "Choose a date at least 3 days from today." "$(submit 'Too soon event' -F "proposed_date=${SOON}" | json errors.proposed_date.0)"
expect "no file from a refused submission is left behind" 2 "$(find "$UPLOADS_ROOT/event-requests" -type f | wc -l)"
MASS="$(submit 'Mass assignment probe event' -F status=approved -F user_id=1 -F reference_no=BA-E-2026-AAAAAAAA | json data.reference_no)"
expect "submitted status, owner, and reference cannot be chosen by the requester" "submitted||1" "$(dbq "echo App\Models\EventRequest::where('reference_no', '$MASS')->value('status');")|$(dbq "echo App\Models\EventRequest::where('reference_no', '$MASS')->value('user_id');")|$( [ "$MASS" != 'BA-E-2026-AAAAAAAA' ] && echo 1)"
expect "an oversized title is refused" 422 "$(submit "$(printf 'T%.0s' $(seq 1 300))" -o /dev/null -w '%{http_code}')"
TRAVERSAL="$(submit 'Traversal file name event' -F "documents[]=@$(winpath "$WORK/letter.pdf");type=application/pdf;filename=../../../evil.pdf" | json data.reference_no)"
expect "a path-traversal file name is stored under a UUID and shown cleaned" "1|evil.pdf" "$(dbq "echo (int) preg_match('#^event-requests/\d+/[0-9a-f-]{36}\.pdf\$#', App\Models\EventRequestAttachment::latest('attachment_id')->value('file_path'));")|$(track "$TRAVERSAL" | json data.documents.0.name)"
REF2="$(submit 'Isolated Coastal Clean-up' -F 'event_type=Clean-up or environmental activity' -F "$PDF" | json data.reference_no)"

# ------------------------------------------------------------------ 3. tracking
TRACK="$(track "$REF")"
expect "tracking with reference and mobile number works" "submitted|2" "$(echo "$TRACK" | json data.status)|$(echo "$TRACK" | jcount data.documents)"
expect "public view has no contact details, organizer, IDs, paths, or download links" 0 "$(echo "$TRACK" | grep -c '09171234567\|organizer@isolated\|Isolated Youth Organization\|event_request_id\|file_path\|attachments/\|event-requests/')"
expect "wrong mobile number and unknown reference give the same 404" "404|404|same" "$(send public POST /api/v1/public/event-requests/track "{\"reference_no\":\"$REF\",\"contact_number\":\"09999999999\"}" -o /dev/null -w '%{http_code}')|$(send public POST /api/v1/public/event-requests/track '{"reference_no":"BA-E-2026-ZZZZZZZZ","contact_number":"09171234567"}' -o /dev/null -w '%{http_code}')|$( [ "$(track "$REF" 09999999999 | json message)" = "$(track BA-E-2026-ZZZZZZZZ | json message)" ] && echo same)"
expect "an update is refused while the request is not For Revision" 409 "$(as public -X POST -F "reference_no=$REF" -F 'contact_number=09171234567' -F 'response_note=Trying to update too early.' -o /dev/null -w '%{http_code}' "$BASE/api/v1/public/event-requests/resubmit")"

# ------------------------------------------------------------------ 4. staff access
ID="$(dbq "echo App\\Models\\EventRequest::where('reference_no', '$REF')->value('event_request_id');")"
ID2="$(dbq "echo App\\Models\\EventRequest::where('reference_no', '$REF2')->value('event_request_id');")"
ATT_PNG="$(dbq "echo App\\Models\\EventRequestAttachment::where('event_request_id', $ID)->where('mime_type', 'image/png')->value('attachment_id');")"
ATT_PDF="$(dbq "echo App\\Models\\EventRequestAttachment::where('event_request_id', $ID)->where('mime_type', 'application/pdf')->value('attachment_id');")"
ATT_OTHER="$(dbq "echo App\\Models\\EventRequestAttachment::where('event_request_id', $ID2)->value('attachment_id');")"
STAFF_URLS="/api/v1/staff/event-requests /api/v1/staff/event-requests/$ID /api/v1/staff/event-requests/$ID/attachments/$ATT_PDF"
for url in $STAFF_URLS; do
  expect "signed-out GET $url is a JSON 401" 401 "$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: text/html' "$BASE$url")"
done
expect "signed-out decision and note are 401" "401|401" "$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' -X POST "$BASE/api/v1/staff/event-requests/$ID/decision")|$(curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' -X POST "$BASE/api/v1/staff/event-requests/$ID/notes")"
expect "resident accounts cannot sign in to the staff workspace" 403 "$(sign_in resident resident@isolated.test "$RESIDENT_PW")"
expect "assigned personnel sign-in" 200 "$(sign_in worker worker@isolated.test "$WORKER_PW")"
for url in $STAFF_URLS; do
  expect "assigned personnel: GET $url is 403" 403 "$(code worker "$BASE$url")"
done
expect "assigned personnel cannot decide or add notes" "403|403" "$(code worker -X POST -H 'Content-Type: application/json' -d '{"action":"approve","expected_history_id":1}' "$BASE/api/v1/staff/event-requests/$ID/decision")|$(code worker -X POST -H 'Content-Type: application/json' -d '{"note":"Not allowed"}' "$BASE/api/v1/staff/event-requests/$ID/notes")"

expect "authorized personnel sign-in" 200 "$(sign_in reviewer reviewer@isolated.test "$REVIEWER_PW")"
LIST="$(as reviewer "$BASE/api/v1/staff/event-requests")"
expect "staff list shows all requests without contact details" "4|0" "$(echo "$LIST" | json meta.total)|$(echo "$LIST" | grep -c '09171234567\|organizer@isolated')"
expect "list filters: search, barangay, awaiting decision" "1|4|4" "$(as reviewer "$BASE/api/v1/staff/event-requests?search=clean-up" | json meta.total)|$(as reviewer "$BASE/api/v1/staff/event-requests?barangay_id=28" | json meta.total)|$(as reviewer "$BASE/api/v1/staff/event-requests?awaiting_decision=1" | json meta.total)"
expect "SQL-like search input is treated as text" "200|0" "$(code reviewer "$BASE/api/v1/staff/event-requests?search=%27%20OR%201%3D1%20--")|$(as reviewer "$BASE/api/v1/staff/event-requests?search=%27%20OR%201%3D1%20--" | json meta.total)"
expect "invalid list filter is a 422" 422 "$(code reviewer "$BASE/api/v1/staff/event-requests?status=published")"
DETAIL="$(as reviewer "$BASE/api/v1/staff/event-requests/$ID")"
LATEST="$(echo "$DETAIL" | json data.latest_history_id)"
expect "detail shows organizer contacts, documents, and five allowed actions" "09171234567|2|5|true" "$(echo "$DETAIL" | json data.organizer.contact_number)|$(echo "$DETAIL" | jcount data.attachments)|$(echo "$DETAIL" | jcount data.allowed_actions)|$(echo "$DETAIL" | json data.can_add_note)"
expect "same-date panel lists the other requests on that date" "3|1" "$(echo "$DETAIL" | jcount data.same_date)|$(echo "$DETAIL" | php -r 'echo (int) in_array($argv[1], array_column(json_decode(stream_get_contents(STDIN), true)["data"]["same_date"], "reference_no"), true);' "$REF2")"

# ------------------------------------------------------------------ 5. downloads
H_PNG="$(headers "/api/v1/staff/event-requests/$ID/attachments/$ATT_PNG")"
H_PDF="$(headers "/api/v1/staff/event-requests/$ID/attachments/$ATT_PDF")"
expect "image is served inline with safe headers" "200|inline|nosniff|sandbox|no-store" "$(echo "$H_PNG" | head -1 | awk '{print $2}')|$(echo "$H_PNG" | grep -i '^content-disposition' | grep -o 'inline')|$(echo "$H_PNG" | grep -io 'nosniff')|$(echo "$H_PNG" | grep -i '^content-security-policy' | grep -o 'sandbox')|$(echo "$H_PNG" | grep -i '^cache-control' | grep -o 'no-store')"
expect "PDF is served as an attachment with safe headers" "200|attachment|nosniff|sandbox" "$(echo "$H_PDF" | head -1 | awk '{print $2}')|$(echo "$H_PDF" | grep -i '^content-disposition' | grep -o 'attachment')|$(echo "$H_PDF" | grep -io 'nosniff')|$(echo "$H_PDF" | grep -i '^content-security-policy' | grep -o 'sandbox')"
expect "a document of another request cannot be fetched through this request" 404 "$(code reviewer "$BASE/api/v1/staff/event-requests/$ID/attachments/$ATT_OTHER")"

# ------------------------------------------------------------------ 6. decisions and notes
expect "decision without a CSRF token is refused" 419 "$(curl -s -o /dev/null -w '%{http_code}' -c "$WORK/reviewer.cookies" -b "$WORK/reviewer.cookies" -H 'Accept: application/json' -H "Referer: ${BASE}/" -X POST -H 'Content-Type: application/json' -d "{\"action\":\"start_review\",\"expected_history_id\":$LATEST}" "$BASE/api/v1/staff/event-requests/$ID/decision")"
expect "unknown action and rejection without a reason are 422" "422|422" "$(code reviewer -X POST -H 'Content-Type: application/json' -d "{\"action\":\"publish\",\"expected_history_id\":$LATEST}" "$BASE/api/v1/staff/event-requests/$ID/decision")|$(code reviewer -X POST -H 'Content-Type: application/json' -d "{\"action\":\"reject\",\"expected_history_id\":$LATEST}" "$BASE/api/v1/staff/event-requests/$ID/decision")"
expect "a stale expected_history_id is refused" 409 "$(code reviewer -X POST -H 'Content-Type: application/json' -d "{\"action\":\"start_review\",\"expected_history_id\":$((LATEST - 1))}" "$BASE/api/v1/staff/event-requests/$ID/decision")"
STARTED="$(send reviewer POST "/api/v1/staff/event-requests/$ID/decision" "{\"action\":\"start_review\",\"expected_history_id\":$LATEST}")"
expect "start review moves the request to For Review" for_review "$(echo "$STARTED" | json data.status)"
NOTED="$(send reviewer POST "/api/v1/staff/event-requests/$ID/notes" '{"note":"Isolated check: the covered court is free on that date."}')"
expect "internal note is stored as not public and keeps the status" "internal_note|false|for_review" "$(echo "$NOTED" | php -r '$h = json_decode(stream_get_contents(STDIN), true)["data"]["history"]; $n = end($h); echo $n["decision"]."|".($n["is_public"] ? "true" : "false");')|$(echo "$NOTED" | json data.status)"
SEEN="$(echo "$NOTED" | json data.latest_history_id)"
REVISION="$(send reviewer POST "/api/v1/staff/event-requests/$ID/decision" "{\"action\":\"request_revision\",\"remarks\":\"Please attach the endorsement letter signed by the Purok leader.\",\"expected_history_id\":$SEEN}")"
expect "request revision moves the request to For Revision; only reject remains" "for_revision|[\"reject\"]" "$(echo "$REVISION" | json data.status)|$(echo "$REVISION" | json data.allowed_actions)"
TRACK="$(track "$REF")"
expect "requester sees the revision request but not the internal note or reviewer" "true|Please attach the endorsement letter signed by the Purok leader.|0" "$(echo "$TRACK" | json data.can_resubmit)|$(echo "$TRACK" | json data.revision_request.remarks)|$(echo "$TRACK" | grep -c 'covered court is free\|internal_note\|Isolated Event Reviewer')"

# ------------------------------------------------------------------ 7. requester update
expect "update with a wrong mobile number is a 404" 404 "$(as public -X POST -F "reference_no=$REF" -F 'contact_number=09999999999' -F 'response_note=Guessing the mobile number.' -o /dev/null -w '%{http_code}' "$BASE/api/v1/public/event-requests/resubmit")"
expect "the barangay cannot be changed in an update" "barangay_id" "$(as public -X POST -F "reference_no=$REF" -F 'contact_number=09171234567' -F 'response_note=Trying to move barangays.' -F barangay_id=1 "$BASE/api/v1/public/event-requests/resubmit" | php -r 'echo implode(",", array_keys(json_decode(stream_get_contents(STDIN), true)["errors"] ?? []));')"
UPDATED="$(as public -X POST -F "reference_no=$REF" -F 'contact_number=09171234567' -F 'response_note=The signed endorsement letter is attached.' -F expected_attendees=150 -F "$PDF" "$BASE/api/v1/public/event-requests/resubmit")"
expect "update returns the request to For Review with a change summary" "for_review|false|1" "$(echo "$UPDATED" | json data.status)|$(echo "$UPDATED" | json data.can_resubmit)|$(echo "$UPDATED" | php -r '$t = json_decode(stream_get_contents(STDIN), true)["data"]["timeline"]; echo (int) str_contains(end($t)["remarks"], "Expected attendees: 120 → 150; documents added: 1");')"
expect "a second update is refused" 409 "$(as public -X POST -F "reference_no=$REF" -F 'contact_number=09171234567' -F 'response_note=Updating once more.' -o /dev/null -w '%{http_code}' "$BASE/api/v1/public/event-requests/resubmit")"

# ------------------------------------------------------------------ 8. final decisions
expect "approval based on the view from before the update is stale" 409 "$(code reviewer -X POST -H 'Content-Type: application/json' -d "{\"action\":\"approve\",\"expected_history_id\":$SEEN}" "$BASE/api/v1/staff/event-requests/$ID/decision")"
NOW_ID="$(as reviewer "$BASE/api/v1/staff/event-requests/$ID" | json data.latest_history_id)"
APPROVED="$(send reviewer POST "/api/v1/staff/event-requests/$ID/decision" "{\"action\":\"approve\",\"remarks\":\"Approved. Coordinate with the barangay hall for the court key.\",\"expected_history_id\":$NOW_ID}")"
expect "approval is recorded and final" "approved|[]" "$(echo "$APPROVED" | json data.status)|$(echo "$APPROVED" | json data.allowed_actions)"
expect "no further decision on an approved request" 409 "$(code reviewer -X POST -H 'Content-Type: application/json' -d "{\"action\":\"reject\",\"remarks\":\"Changing my mind about this.\",\"expected_history_id\":$(echo "$APPROVED" | json data.latest_history_id)}" "$BASE/api/v1/staff/event-requests/$ID/decision")"
expect "internal notes are still allowed on a final request" 201 "$(code reviewer -X POST -H 'Content-Type: application/json' -d '{"note":"Requester picked up the court key."}' "$BASE/api/v1/staff/event-requests/$ID/notes")"
FINAL="$(track "$REF")"
expect "requester sees the final timeline with remarks but no notes or reviewer" "approved|5|0" "$(echo "$FINAL" | json data.status)|$(echo "$FINAL" | jcount data.timeline)|$(echo "$FINAL" | grep -c 'picked up\|covered court is free\|Isolated Event Reviewer\|internal_note')"
REJECT_ID="$(as reviewer "$BASE/api/v1/staff/event-requests/$ID2" | json data.latest_history_id)"
expect "a request can be rejected straight from Submitted with a reason" rejected "$(send reviewer POST "/api/v1/staff/event-requests/$ID2/decision" "{\"action\":\"reject\",\"remarks\":\"The shoreline is closed for a municipal activity that week.\",\"expected_history_id\":$REJECT_ID}" | json data.status)"
expect "the requester sees the rejection reason" "rejected|The shoreline is closed for a municipal activity that week." "$(track "$REF2" | json data.status)|$(track "$REF2" | php -r '$t = json_decode(stream_get_contents(STDIN), true)["data"]["timeline"]; echo end($t)["remarks"];')"

# ------------------------------------------------------------------ 9. sessions and roles
expect "administrator sign-in" 200 "$(sign_in admin admin@isolated.test "$ADMIN_PW")"
expect "administrators can review event requests" 200 "$(code admin "$BASE/api/v1/staff/event-requests/$ID")"
REVIEWER_ID="$(dbq "echo App\\Models\\User::where('email', 'reviewer@isolated.test')->value('user_id');")"
send admin PATCH "/api/v1/admin/users/${REVIEWER_ID}" '{"account_status":"inactive"}' >/dev/null
expect "a deactivated reviewer's session is ended" 401 "$(code reviewer "$BASE/api/v1/staff/event-requests")"
expect "a deactivated reviewer cannot sign in again" 403 "$(sign_in reviewer reviewer@isolated.test "$REVIEWER_PW")"

# ------------------------------------------------------------------ 10. rate limits and lockout (fresh limits)
kill "$SERVER_PID" 2>/dev/null; wait "$SERVER_PID" 2>/dev/null; SERVER_PID=""
dbq 'DB::table("cache")->delete(); echo "ok";' >/dev/null
export EVENT_SUBMIT_MAX=2 EVENT_TRACK_PER_MINUTE=50 EVENT_RESUBMIT_MAX=50
start_server
rm -f "$WORK/public.cookies"; as public -o /dev/null "$BASE/sanctum/csrf-cookie"
for _ in 1 2 3 4 5; do track "$REF" 09999999999 >/dev/null; done
LOCKED="$(send public POST /api/v1/public/event-requests/track "{\"reference_no\":\"$REF\",\"contact_number\":\"09171234567\"}" -D "$WORK/locked-headers.txt" -o /dev/null -w '%{http_code}')"
expect "five failures lock the reference, even for the right number, with Retry-After" "429|1" "$LOCKED|$(grep -ci '^retry-after' "$WORK/locked-headers.txt")"
expect "updates share the same lockout" 429 "$(as public -X POST -F "reference_no=$REF" -F 'contact_number=09171234567' -F 'response_note=After the lockout.' -o /dev/null -w '%{http_code}' "$BASE/api/v1/public/event-requests/resubmit")"
expect "another reference is not affected by the lockout" 200 "$(send public POST /api/v1/public/event-requests/track "{\"reference_no\":\"$REF2\",\"contact_number\":\"09171234567\"}" -o /dev/null -w '%{http_code}')"
expect "submissions are limited per IP address" "201|201|429" "$(submit 'Rate limit event one' -o /dev/null -w '%{http_code}')|$(submit 'Rate limit event two' -o /dev/null -w '%{http_code}')|$(submit 'Rate limit event three' -o /dev/null -w '%{http_code}')"

# ------------------------------------------------------------------ isolation proof
kill "$SERVER_PID" 2>/dev/null; wait "$SERVER_PID" 2>/dev/null; SERVER_PID=""
expect "the server log contains no resident contact details" 0 "$(grep -c '09171234567\|organizer@isolated' "$WORK/server.log")"
snapshot > "$WORK/storage-after.txt"
if diff -q "$WORK/storage-before.txt" "$WORK/storage-after.txt" >/dev/null; then
  pass "real backend/storage unchanged"
else
  fail "real backend/storage changed:"; diff "$WORK/storage-before.txt" "$WORK/storage-after.txt"
fi

echo
if [ "$FAILED" -eq 0 ]; then echo "All isolated event request checks passed."; else echo "Some isolated event request checks FAILED."; fi
exit "$FAILED"
