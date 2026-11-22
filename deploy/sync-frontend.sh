#!/usr/bin/env bash
#
# Builds the React application and copies it into backend/public, so Laravel serves
# the frontend and the API from one origin (routes/web.php, SpaController).
#
# Safe to run repeatedly:
#   - only the files listed in backend/public/.spa-sync-manifest (from the previous
#     sync) are removed before copying the new build;
#   - it refuses to overwrite any other file in backend/public (index.php,
#     .htaccess, robots.txt, favicon.ico, ...);
#   - by default it writes into backend/public (local production-like check);
#     deploy/build-package.sh passes --target with the package's public folder, so
#     packaging never adds build output to the repository. If you sync into
#     backend/public, keep the copied files out of Git (see docs/DEPLOYMENT.md).
#
# Touches no database and no .env file.
#
# Usage (Git Bash or a Linux shell, from anywhere):
#   bash deploy/sync-frontend.sh                       # npm run build, copy into backend/public
#   bash deploy/sync-frontend.sh --skip-build          # copy the existing frontend/dist
#   bash deploy/sync-frontend.sh --target DIR [--skip-build]   # copy into another Laravel public folder
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
FRONTEND="$ROOT/frontend"
DIST="$FRONTEND/dist"
PUBLIC="$ROOT/backend/public"
BUILD=1
while [ $# -gt 0 ]; do
  case "$1" in
    --skip-build) BUILD=0; shift ;;
    --target) PUBLIC="${2:?--target needs a folder}"; shift 2 ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done
MANIFEST="$PUBLIC/.spa-sync-manifest"

if [ "$BUILD" = 1 ]; then
  echo "Building the frontend (npm run build: type check + Vite production build)..."
  (cd "$FRONTEND" && npm run build)
fi

[ -f "$DIST/index.html" ] || { echo "Refusing: $DIST/index.html not found. Run the build first." >&2; exit 2; }
[ -f "$PUBLIC/index.php" ] || { echo "Refusing: $PUBLIC does not look like Laravel's public folder." >&2; exit 2; }

# Entries managed by the previous sync.
declare -A managed=()
if [ -f "$MANIFEST" ]; then
  while IFS= read -r entry; do [ -n "$entry" ] && managed["$entry"]=1; done < "$MANIFEST"
fi

# Never overwrite a file this script did not create.
for path in "$DIST"/* "$DIST"/.[!.]*; do
  [ -e "$path" ] || continue
  name="$(basename "$path")"
  if [ -e "$PUBLIC/$name" ] && [ -z "${managed[$name]:-}" ]; then
    echo "Refusing: backend/public/$name exists and was not created by this script." >&2
    exit 2
  fi
done

# Remove the previous build (only manifest entries, only inside backend/public).
for name in "${!managed[@]}"; do
  case "$name" in */*|.|..|'') echo "Refusing: unexpected manifest entry '$name'." >&2; exit 2 ;; esac
  rm -rf -- "${PUBLIC:?}/$name"
done

: > "$MANIFEST"
for path in "$DIST"/* "$DIST"/.[!.]*; do
  [ -e "$path" ] || continue
  name="$(basename "$path")"
  cp -R -- "$path" "$PUBLIC/$name"
  echo "$name" >> "$MANIFEST"
done

echo "Synced frontend/dist into $PUBLIC: $(tr '\n' ' ' < "$MANIFEST")"
echo "Entry script: $(grep -o 'assets/index-[^"]*\.js' "$PUBLIC/index.html" | head -1)"
