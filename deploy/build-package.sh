#!/usr/bin/env bash
#
# Builds an upload-ready BarangayAssist package (Laravel + built React app) for a
# single-origin host such as Hostinger. Nothing is uploaded or deployed.
#
#   <OUT>/barangayassist/          upload this folder to ~/barangayassist on the host
#     app/ bootstrap/ config/ database/ public/ resources/ routes/ storage/ vendor/ artisan composer.*
#     public/index.html, public/assets/   the built React application
#   <OUT>/env.production.example   placeholders only; becomes ~/barangayassist/.env on the host
#   <OUT>/PACKAGE_MANIFEST.txt     what is inside, what was excluded, and the source commit
#
# Excluded: .env files, node_modules, tests, phpunit.xml, the Laragon-only
# backend/.htaccess, logs, sessions, cached views, private uploads, SQLite files,
# database backups, and Composer dev packages.
#
# Safe to run repeatedly: <OUT> is replaced only if it holds a previous package
# (marker file .barangayassist-package); any other existing folder is refused.
# Reads the repository, writes only <OUT>. Touches no database and no .env file.
#
# Usage (Git Bash):
#   bash deploy/build-package.sh                     # OUT = $HOME/barangayassist-deploy
#   bash deploy/build-package.sh --out DIR
#   bash deploy/build-package.sh --skip-frontend-build   # reuse frontend/dist
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
BACKEND="$ROOT/backend"
OUT="${HOME}/barangayassist-deploy"
FRONTEND_BUILD=1
while [ $# -gt 0 ]; do
  case "$1" in
    --out) OUT="${2:?--out needs a folder}"; shift 2 ;;
    --skip-frontend-build) FRONTEND_BUILD=0; shift ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done

case "$(cd "$(dirname "$OUT")" 2>/dev/null && pwd)/$(basename "$OUT")/" in
  "$ROOT"/*) echo "Refusing: --out must be outside the repository ($ROOT), so no build output is added to it." >&2; exit 2 ;;
esac
if [ -e "$OUT" ]; then
  [ -f "$OUT/.barangayassist-package" ] || { echo "Refusing: $OUT exists and is not a previous BarangayAssist package." >&2; exit 2; }
  rm -rf -- "${OUT:?}"
fi
APP="$OUT/barangayassist"
mkdir -p "$APP"
touch "$OUT/.barangayassist-package"

command -v composer >/dev/null || { echo "Composer is required." >&2; exit 2; }
[ -d "$BACKEND/vendor" ] || { echo "Run composer install in backend first." >&2; exit 2; }

echo "1/5 Frontend build"
if [ "$FRONTEND_BUILD" = 1 ]; then (cd "$ROOT/frontend" && npm run build); fi
[ -f "$ROOT/frontend/dist/index.html" ] || { echo "frontend/dist/index.html is missing." >&2; exit 2; }

echo "2/5 Copy the Laravel application"
(cd "$BACKEND" && tar -cf - \
  --exclude='./.env' --exclude='./.env.*' --exclude='./.htaccess' \
  --exclude='./node_modules' --exclude='./tests' --exclude='./phpunit.xml' \
  --exclude='./.phpunit.cache' --exclude='./.phpunit.result.cache' \
  --exclude='./storage' --exclude='./bootstrap/cache/*.php' \
  --exclude='./database/*.sqlite' --exclude='./database/*.sqlite-*' \
  --exclude='./public/index.html' --exclude='./public/assets' --exclude='./public/favicon.svg' \
  --exclude='./public/.spa-sync-manifest' --exclude='./public/.gitignore' --exclude='./public/hot' \
  --exclude='./public/storage' --exclude='*.log' \
  .) | (cd "$APP" && tar -xf -)

# storage/: the folder structure and placeholder files only (no logs, sessions, uploads).
(cd "$BACKEND" && find storage -type d) | while IFS= read -r dir; do mkdir -p "$APP/$dir"; done
(cd "$BACKEND" && find storage -name .gitignore -type f) | while IFS= read -r file; do cp -- "$BACKEND/$file" "$APP/$file"; done

echo "3/5 Built React application into public/"
bash "$ROOT/deploy/sync-frontend.sh" --skip-build --target "$APP/public"
rm -f -- "$APP/public/.spa-sync-manifest"

echo "4/5 Production dependencies (composer install --no-dev)"
(cd "$APP" && composer install --no-dev --optimize-autoloader --no-interaction --no-progress)

echo "5/5 Checks"
fail=0
for forbidden in .env tests node_modules phpunit.xml .htaccess vendor/phpunit vendor/laravel/pint vendor/fakerphp storage/logs/laravel.log; do
  if [ -e "$APP/$forbidden" ]; then echo "  FAIL: $forbidden is in the package" >&2; fail=1; fi
done
for required in artisan public/index.php public/.htaccess public/index.html bootstrap/app.php vendor/autoload.php storage/framework/sessions storage/framework/views storage/framework/cache storage/logs storage/app/private; do
  if [ ! -e "$APP/$required" ]; then echo "  FAIL: $required is missing" >&2; fail=1; fi
done
if find "$APP" \( -name '*.sql' -o -name '*.sqlite' -o -name '.env' -o -name '*.log' \) -print -quit | grep -q .; then
  echo "  FAIL: a database dump, SQLite file, .env, or log file is in the package" >&2; fail=1
fi
if find "$APP/storage/app" -type f ! -name .gitignore -print -quit | grep -q .; then
  echo "  FAIL: storage/app contains files (uploads must never be packaged)" >&2; fail=1
fi
[ "$fail" = 0 ] || { echo "Package checks failed; do not upload $OUT." >&2; exit 1; }

cp -- "$ROOT/deploy/env.production.example" "$OUT/env.production.example"

COMMIT="$(git -C "$ROOT" rev-parse --short HEAD 2>/dev/null || echo unknown)"
DIRTY="$(git -C "$ROOT" status --porcelain 2>/dev/null | wc -l | tr -d ' ')"
{
  echo "BarangayAssist deployment package"
  echo "Built:            $(date '+%Y-%m-%d %H:%M:%S %z')"
  echo "Source commit:    $COMMIT (uncommitted changes in the working tree: $DIRTY)"
  echo "PHP required:     8.4 or later (locked Symfony 8 packages need >= 8.4.1)"
  echo "Frontend entry:   $(grep -o 'assets/index-[^"]*\.js' "$APP/public/index.html" | head -1)"
  echo "Files:            $(find "$APP" -type f | wc -l | tr -d ' ')"
  echo "Size:             $(du -sh "$APP" | cut -f1)"
  echo
  echo "Upload:           the barangayassist/ folder to ~/barangayassist on the host (outside public_html)."
  echo "Web root:         point the (sub)domain document root at ~/barangayassist/public."
  echo "Configure:        copy env.production.example to ~/barangayassist/.env and fill it in ON THE HOST."
  echo "Never upload:     .env from this computer, database-backups/, node_modules/, tests/, backend/.htaccess."
  echo "Guide:            docs/DEPLOYMENT.md"
} > "$OUT/PACKAGE_MANIFEST.txt"

[ "$DIRTY" = 0 ] || echo "Warning: the working tree has $DIRTY uncommitted changes; deploy committed code for a reproducible release."
echo "Package ready: $OUT"
cat "$OUT/PACKAGE_MANIFEST.txt"
