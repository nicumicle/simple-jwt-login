#!/usr/bin/env bash
# Lint the plugin's admin JS (ESLint) and CSS (Stylelint).
# Usage: bash scripts/lint-assets/lint.sh [--fix]   (composer run lint-assets)
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
assets="$(cd "$here/../../simple-jwt-login/assets" && pwd)"
fix=()
[ "${1:-}" = "--fix" ] && fix=(--fix)

if ! command -v node >/dev/null 2>&1; then
    echo "Node.js is required to lint JS/CSS (https://nodejs.org)." >&2
    exit 1
fi
[ -d "$here/node_modules" ] || (cd "$here" && npm install --no-audit --no-fund --no-package-lock)

status=0
# With --config, ESLint's base path is the cwd: run from the assets folder.
cd "$assets"
echo "== JS (simple-jwt-login/assets/js)"
"$here/node_modules/.bin/eslint" --config "$here/eslint.config.mjs" "${fix[@]}" --max-warnings 0 \
    --ignore-pattern '**/*.min.js' js || status=1

echo "== CSS (simple-jwt-login/assets/css)"
"$here/node_modules/.bin/stylelint" --config "$here/.stylelintrc.json" "${fix[@]}" \
    --ignore-pattern '**/*.min.css' 'css/**/*.css' || status=1

[ "$status" -eq 0 ] && echo "All clean."
exit "$status"
