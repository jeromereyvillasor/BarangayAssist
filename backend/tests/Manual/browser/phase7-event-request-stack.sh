#!/usr/bin/env bash
#
# MANUAL VERIFICATION SCRIPT: Phase 7 browser check (barangay event requests).
# Not part of the automated suite; run it by hand when those screens change.
# See backend/tests/Manual/README.md.
#
# Isolated stack only (see stack-common.sh): Laravel :8016 on scratch SQLite with
# temporary uploads, Vite :5183, headless Edge. No queue worker is needed.
#
# Usage (Git Bash):  bash backend/tests/Manual/browser/phase7-event-request-stack.sh
# Optional: EDGE_PATH (msedge.exe location), SCREENSHOT_DIR (default: a new temp folder).
set -uo pipefail
API_PORT=8016
UI_PORT=5183
# shellcheck source=stack-common.sh
source "$(dirname "$0")/stack-common.sh"

create_accounts 'UI Event Reviewer'
DATE="$(php -r 'date_default_timezone_set("Asia/Manila"); echo date("Y-m-d", strtotime("+12 days"));')"
# Fixture (scratch database only): one request on the same date as the one the browser submits.
php artisan tinker --execute="
app(App\Services\EventRequests\EventRequestSubmissionService::class)->submit(['barangay_id' => 28, 'organizer_name' => 'UI Senior Citizens Group', 'contact_number' => '09181234567', 'contact_email' => null, 'event_title' => 'UI Senior Citizens Assembly', 'event_type' => 'Community assembly or meeting', 'event_type_other' => null, 'purpose' => 'Quarterly assembly of the senior citizens of the barangay.', 'proposed_date' => '$DATE', 'proposed_start_time' => '13:00', 'proposed_end_time' => '15:00', 'proposed_venue' => 'Barangay hall', 'expected_attendees' => 40], []);
" >/dev/null || { echo "Fixtures could not be created." >&2; exit 1; }

# Sample documents for the upload test (test data only).
php -r '$i = imagecreatetruecolor(320, 200); imagefill($i, 0, 0, imagecolorallocate($i, 23, 63, 53)); imagepng($i, $argv[1]);' "$WORK/venue-photo.png"
printf '%%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\ntrailer << /Root 1 0 R >>\n%%%%EOF\n' > "$WORK/endorsement-letter.pdf"

start_stack
node "$HERE/phase7-event-request-check.mjs" "$(cygpath -w "$OUT")" "$UI_PORT" "$(cygpath -w "$WORK/venue-photo.png")" "$(cygpath -w "$WORK/endorsement-letter.pdf")" "$DATE"
STATUS=$?
echo "stored uploads in the scratch folder: $(find "$WORK/uploads" -type f | wc -l)"
echo "Screenshots: $OUT"
exit $STATUS
