#!/usr/bin/env bash
#
# Shared setup for the MANUAL browser verification scripts in this folder.
# Sourced by phase6-review-stack.sh and phase7-event-request-stack.sh after
# they set API_PORT and UI_PORT. Not part of the automated suite.
#
# Safety:
# - The Laravel server uses a scratch SQLite database and temporary uploads in
#   a new temp folder; the script refuses to continue unless artisan is
#   connected to that file. barangayassist_db is never used.
# - The live development servers' ports (8000, 5173) are refused.
# - Test accounts exist only in the scratch database, with random passwords
#   generated for each run (UI_ADMIN_PW, UI_REVIEWER_PW, UI_WORKER_PW).
# - Cleanup stops only a process LISTENING on this script's own ports whose
#   command line names that port; nothing else is ever stopped.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/../../../.." && pwd)"
WORK="$(mktemp -d)"
OUT="${SCREENSHOT_DIR:-$(mktemp -d)}"
API_PID=""
mkdir -p "$WORK/uploads" "$WORK/views" "$OUT"

stop_port() {
  local port="$1" pid cmd
  for pid in $(netstat -ano | awk -v p=":$port" '$2 ~ p"$" && $4 == "LISTENING" {print $5}' | sort -u); do
    cmd="$(powershell -NoProfile -Command "(Get-CimInstance Win32_Process -Filter 'ProcessId=$pid').CommandLine" 2>/dev/null | tr -d '\r')"
    case "$cmd" in
      *"$port"*) taskkill //F //T //PID "$pid" >/dev/null 2>&1 ;;
      *) echo "Not stopping PID $pid on port $port: its command line does not name the port." >&2 ;;
    esac
  done
}

cleanup() {
  [ -n "$API_PID" ] && kill "$API_PID" 2>/dev/null
  stop_port "$UI_PORT"
  stop_port "$API_PORT"
  rm -rf "$WORK"
}
trap cleanup EXIT

for port in $API_PORT $UI_PORT; do
  case "$port" in 8000|5173) echo "Refusing: port $port belongs to the live development servers." >&2; exit 2 ;; esac
  if curl -s -o /dev/null "http://127.0.0.1:$port"; then echo "Port $port is busy; refusing to start." >&2; exit 2; fi
done

# Scratch environment for every artisan call and the Laravel server below.
export APP_ENV=testing APP_URL="http://127.0.0.1:$API_PORT" DB_CONNECTION=sqlite DB_DATABASE="$WORK/database.sqlite" \
  UPLOADS_ROOT="$WORK/uploads" UPLOAD_DISK=uploads CACHE_STORE=database SESSION_DRIVER=database QUEUE_CONNECTION=database \
  LOG_CHANNEL=stderr VIEW_COMPILED_PATH="$WORK/views" SANCTUM_STATEFUL_DOMAINS="localhost:$UI_PORT,127.0.0.1:$UI_PORT" \
  AI_PROVIDER="${AI_PROVIDER:-}" AI_API_KEY= AI_EXTERNAL_CALLS_ENABLED=false
export UI_ADMIN_PW UI_REVIEWER_PW UI_WORKER_PW
UI_ADMIN_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
UI_REVIEWER_PW="$(php -r 'echo bin2hex(random_bytes(12));')"
UI_WORKER_PW="$(php -r 'echo bin2hex(random_bytes(12));')"

cd "$ROOT/backend" || exit 2
touch "$DB_DATABASE"
case "$DB_DATABASE" in "$WORK"/*) ;; *) echo "Refusing: DB_DATABASE is not inside the temp folder." >&2; exit 2 ;; esac
CONN="$(php artisan tinker --execute='echo DB::connection()->getDriverName()."|".basename(DB::connection()->getDatabaseName());' 2>/dev/null | tr -d '\r\n')"
[ "$CONN" = "sqlite|database.sqlite" ] || { echo "Refusing: artisan is not connected to the scratch database ($CONN)." >&2; exit 2; }

php artisan migrate --force --no-interaction >/dev/null && php artisan db:seed --force --no-interaction >/dev/null || { echo "Scratch database setup failed." >&2; exit 1; }

# Creates the three test accounts in the scratch database.
create_accounts() {
  php artisan tinker --execute="
\$role = fn (\$k) => App\Models\Role::where('role_key', \$k)->value('role_id');
App\Models\User::create(['role_id' => \$role('administrator'), 'full_name' => 'UI Test Admin', 'email' => 'admin@ui.test', 'password_hash' => '${UI_ADMIN_PW}', 'account_status' => 'active']);
App\Models\User::create(['role_id' => \$role('authorized_personnel'), 'full_name' => '$1', 'email' => 'reviewer@ui.test', 'password_hash' => '${UI_REVIEWER_PW}', 'account_status' => 'active']);
App\Models\User::create(['role_id' => \$role('assigned_personnel'), 'full_name' => 'UI Field Worker', 'email' => 'worker@ui.test', 'password_hash' => '${UI_WORKER_PW}', 'account_status' => 'active']);
" >/dev/null || { echo "Test accounts could not be created." >&2; exit 1; }
}

# Starts the scratch Laravel server and a second Vite dev server proxying to it.
start_stack() {
  (cd "$ROOT/backend/public" && exec php -S "127.0.0.1:$API_PORT" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) >"$WORK/api.log" 2>&1 &
  API_PID=$!
  (cd "$ROOT/frontend" && VITE_API_TARGET="http://127.0.0.1:$API_PORT" exec npx vite --port "$UI_PORT" --strictPort) >"$WORK/ui.log" 2>&1 &
  for _ in $(seq 1 100); do curl -s -o /dev/null "http://127.0.0.1:$UI_PORT" && curl -s -o /dev/null "http://127.0.0.1:$API_PORT/up" && break; sleep 0.3; done
}
