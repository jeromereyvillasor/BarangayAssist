#!/usr/bin/env bash
#
# MANUAL VERIFICATION SCRIPT: runs assignment-integrity.php on the temporary MySQL
# database barangayassist_p8_assignment. Not part of the automated suite.
#
# Verifies migration M2 (the one-current-assignment guard) and assignment concurrency
# with separate processes. Creates the temporary database (refuses if it already
# exists), runs the checks, and always drops it again (only after its exact name is
# checked). barangayassist_db is never used; backend/.env is never edited. See
# backend/tests/Manual/README.md.
#
# Usage (Git Bash, MySQL running):  bash backend/tests/Manual/mysql/run-assignment-integrity.sh
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
SCRIPT="$HERE/assignment-integrity.php"
cd "$HERE/../../.." || exit 2

[ -f bootstrap/cache/config.php ] && { echo "Refusing: a cached Laravel config would ignore the environment overrides." >&2; exit 2; }
UPLOADS="$(mktemp -d)"
export DB_DATABASE=barangayassist_p8_assignment UPLOADS_ROOT="$(cygpath -m "$UPLOADS" 2>/dev/null || echo "$UPLOADS")" \
  CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync LOG_CHANNEL=stderr AI_PROVIDER= AI_API_KEY= AI_EXTERNAL_CALLS_ENABLED=false

php "$SCRIPT" create || { rm -rf "$UPLOADS"; exit 2; }
trap 'php "$SCRIPT" drop; rm -rf "$UPLOADS"' EXIT
php "$SCRIPT" run
