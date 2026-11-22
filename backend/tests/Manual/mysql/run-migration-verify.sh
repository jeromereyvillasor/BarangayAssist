#!/usr/bin/env bash
#
# MANUAL VERIFICATION SCRIPT: runs verify-event-history-migration.php on the temporary
# MySQL database barangayassist_p7_verify. Not part of the automated suite.
#
# Creates the temporary database (refuses if it already exists), verifies, and always
# drops it again (only after its exact name is checked). barangayassist_db is never used;
# backend/.env is never edited. See backend/tests/Manual/README.md.
#
# Usage (Git Bash, MySQL running):  bash backend/tests/Manual/mysql/run-migration-verify.sh
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
SCRIPT="$HERE/verify-event-history-migration.php"
cd "$HERE/../../.." || exit 2

[ -f bootstrap/cache/config.php ] && { echo "Refusing: a cached Laravel config would ignore the environment overrides." >&2; exit 2; }
export DB_DATABASE=barangayassist_p7_verify CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync LOG_CHANNEL=stderr AI_PROVIDER= AI_API_KEY= AI_EXTERNAL_CALLS_ENABLED=false

php "$SCRIPT" create || exit $?
trap 'php "$SCRIPT" drop' EXIT
php "$SCRIPT" verify
