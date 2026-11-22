#!/usr/bin/env bash
#
# MANUAL VERIFICATION SCRIPT: runs event-request-concurrency.php on the temporary MySQL
# database barangayassist_p7_concurrency. Not part of the automated suite.
#
# Uses the database cache store (so the duplicate lock uses a real cache_locks table) and a
# temporary uploads folder. Creates the temporary database (refuses if it already exists),
# runs the tests, and always drops it and the uploads folder again. barangayassist_db is
# never used; backend/.env is never edited. See backend/tests/Manual/README.md.
#
# Usage (Git Bash, MySQL running):  bash backend/tests/Manual/mysql/run-concurrency.sh
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
SCRIPT="$HERE/event-request-concurrency.php"
cd "$HERE/../../.." || exit 2

[ -f bootstrap/cache/config.php ] && { echo "Refusing: a cached Laravel config would ignore the environment overrides." >&2; exit 2; }
UPLOADS="$(mktemp -d)"
export DB_DATABASE=barangayassist_p7_concurrency UPLOADS_ROOT="$(cygpath -m "$UPLOADS" 2>/dev/null || echo "$UPLOADS")" \
  CACHE_STORE=database SESSION_DRIVER=array QUEUE_CONNECTION=sync LOG_CHANNEL=stderr AI_PROVIDER= AI_API_KEY= AI_EXTERNAL_CALLS_ENABLED=false

php "$SCRIPT" create || { rm -rf "$UPLOADS"; exit 2; }
trap 'php "$SCRIPT" drop; echo "files left in the temporary uploads folder: $(find "$UPLOADS" -type f | wc -l)"; rm -rf "$UPLOADS"' EXIT
php "$SCRIPT" run
