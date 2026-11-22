#!/usr/bin/env bash
#
# MANUAL VERIFICATION SCRIPT: fresh deployment rehearsal (migrations, base seeders,
# migration M2's guard, DemoRoutingSeeder, full rollback) on the temporary MySQL
# database barangayassist_fresh_check. Not part of the automated suite.
#
# Creates the temporary database (refuses if it already exists), runs the checks,
# and always drops it again (only after its exact name is checked).
# barangayassist_db is never used; backend/.env is never edited. The demo password
# is random and never printed. See backend/tests/Manual/README.md.
#
# Usage (Git Bash, MySQL running):  bash backend/tests/Manual/mysql/run-fresh-install-check.sh
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
SCRIPT="$HERE/fresh-install-check.php"
cd "$HERE/../../.." || exit 2

[ -f bootstrap/cache/config.php ] && { echo "Refusing: a cached Laravel config would ignore the environment overrides." >&2; exit 2; }
UPLOADS="$(mktemp -d)"
DEMO_PASSWORD="$(php -r 'echo bin2hex(random_bytes(12));')"
export APP_ENV=staging DB_CONNECTION=mysql DB_DATABASE=barangayassist_fresh_check DEMO_PASSWORD DEMO_RESET_PASSWORD= \
  UPLOADS_ROOT="$(cygpath -m "$UPLOADS" 2>/dev/null || echo "$UPLOADS")" \
  CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync LOG_CHANNEL=stderr AI_PROVIDER= AI_API_KEY= AI_EXTERNAL_CALLS_ENABLED=false

php "$SCRIPT" create || { rm -rf "$UPLOADS"; exit 2; }
trap 'php "$SCRIPT" drop; rm -rf "$UPLOADS"' EXIT
php "$SCRIPT" run
