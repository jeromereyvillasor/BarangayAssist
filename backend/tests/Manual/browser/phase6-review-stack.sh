#!/usr/bin/env bash
#
# MANUAL VERIFICATION SCRIPT: Phase 6 browser check (AI-assisted classification
# review and initial assignment). Not part of the automated suite; run it by
# hand when those screens change. See backend/tests/Manual/README.md.
#
# Isolated stack only (see stack-common.sh): Laravel :8014 on scratch SQLite with
# APP_ENV=testing and the test-only fake classifier, Vite :5182, headless Edge.
#
# Usage (Git Bash):  bash backend/tests/Manual/browser/phase6-review-stack.sh
# Optional: EDGE_PATH (msedge.exe location), SCREENSHOT_DIR (default: a new temp folder).
set -uo pipefail
API_PORT=8014
UI_PORT=5182
export AI_PROVIDER=fake
# shellcheck source=stack-common.sh
source "$(dirname "$0")/stack-common.sh"

create_accounts 'UI Test Reviewer'
# Fixtures (scratch database only): one office, its personnel, one routing rule, two concerns.
php artisan tinker --execute="
\$worker = App\Models\User::where('email', 'worker@ui.test')->first();
\$office = App\Models\Office::create(['office_name' => 'Test Municipal Office']);
\$person = App\Models\Personnel::create(['user_id' => \$worker->user_id, 'office_id' => \$office->office_id, 'position' => 'Test field worker']);
App\Models\RoutingDestination::create(['category_id' => App\Models\ConcernCategory::where('category_name', 'Infrastructure')->value('category_id'), 'office_id' => \$office->office_id, 'personnel_id' => \$person->personnel_id]);
// A legacy barangay-specific rule and a barangay office, as older data may contain them (never used for routing).
\$brgyOffice = App\Models\Office::create(['office_name' => 'Test Barangay Office', 'barangay_id' => 28]);
App\Models\RoutingDestination::create(['category_id' => App\Models\ConcernCategory::where('category_name', 'Environment')->value('category_id'), 'office_id' => \$brgyOffice->office_id, 'barangay_id' => 28]);
\$svc = app(App\Services\Concerns\ConcernSubmissionService::class);
foreach ([['UI Resident A', 'Purok 3', 'The streetlight post is a broken infrastructure hazard near the court.'], ['UI Resident B', 'Purok 1', 'Loud karaoke every night until two in the morning.']] as [\$n, \$l, \$d]) {
  \$svc->submit(['barangay_id' => 28, 'submitter_name' => \$n, 'contact_number' => '09171234567', 'contact_email' => null, 'location' => \$l, 'description' => \$d], null);
}
" >/dev/null || { echo "Fixtures could not be created." >&2; exit 1; }
# The queued analyses run on the scratch database only (connection checked in stack-common.sh).
php artisan queue:work database --stop-when-empty --sleep=0 --no-interaction >/dev/null 2>&1
echo "fixtures: $(php artisan tinker --execute='echo App\Models\AiClassification::count()." analyses, ".DB::table("jobs")->count()." jobs left";' 2>/dev/null | tr -d '\r\n')"

start_stack
node "$HERE/phase6-review-check.mjs" "$(cygpath -w "$OUT")" "$UI_PORT"
STATUS=$?
grep -ci 'streetlight\|karaoke\|09171234567' "$WORK/api.log" | sed 's/^/resident text lines in API log: /'
echo "Screenshots: $OUT"
exit $STATUS
