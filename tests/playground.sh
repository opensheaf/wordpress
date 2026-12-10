#!/bin/sh
# The tests: those without WordPress (tests/run.php), then the end-to-end
# tests (tests/integration.mjs) against WordPress in WordPress Playground,
# with the plugin mounted and its data folder outside WordPress's folder.
#
#   tests/playground.sh [WORK]
#
# Needs Node 20 or later; PHP and WordPress come from npm (php-wasm and
# Playground, pinned below). With OPENSHEAF_JS set to a clone of
# opensheaf-js (its packages installed), its WordPressStorage is tested
# against the plugin too. WORK (default: a new folder under $TMPDIR)
# holds the data folder, the passwords made, and the server's log.
set -eu
here=$(cd "$(dirname "$0")/.." && pwd)
work=${1:-$(mktemp -d "${TMPDIR:-/tmp}/opensheaf-wp.XXXXXX")}
port=${PORT:-9481}
version=3.1.64
mkdir -p "$work/data" "$work/out" "$work/tmp"

npx --yes "@php-wasm/cli@$version" -v >/dev/null
OPENSHEAF_TEST_TMP="$work/tmp" npx --yes "@php-wasm/cli@$version" "$here/tests/run.php"

npx --yes "@wp-playground/cli@$version" server --port "$port" --php 8.3 --workers "${WORKERS:-1}" \
  --blueprint "$here/tests/playground/blueprint.json" \
  --mount="$here:/wordpress/wp-content/plugins/opensheaf" \
  --mount="$work/data:/opensheaf-data" --mount="$work/out:/out" \
  --define OPENSHEAF_DATA_DIR /opensheaf-data \
  --define WP_ENVIRONMENT_TYPE local > "$work/server.log" 2>&1 &
server=$!
trap 'kill $server 2>/dev/null' EXIT
until grep -q 'Ready!' "$work/server.log" 2>/dev/null; do
  kill -0 $server 2>/dev/null || { cat "$work/server.log"; exit 1; }
  sleep 2
done
node "$here/tests/integration.mjs" "http://127.0.0.1:$port" "$work/out/creds.json"
