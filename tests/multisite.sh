#!/bin/sh
# The plugin refuses to be activated on a multisite network
# (opensheaf.github.io#83): users, and their application passwords, are
# shared by the network's sites, where it could not confine them.
#
#   tests/multisite.sh [WORK]
set -eu
here=$(cd "$(dirname "$0")/.." && pwd)
work=${1:-$(mktemp -d "${TMPDIR:-/tmp}/opensheaf-ms.XXXXXX")}
mkdir -p "$work/out"
rm -f "$work/out/result.txt"
# A network needs a site address without a port; nothing is served.
npx --yes "@wp-playground/cli@3.1.64" run-blueprint --site-url=http://network.test \
  --blueprint="$here/tests/playground/multisite.json" \
  --mount="$here:/wordpress/wp-content/plugins/opensheaf" --mount="$work/out:/out" > "$work/multisite.log" 2>&1
node -e '
const r = JSON.parse(require("fs").readFileSync(process.argv[1], "utf8"));
if (!r.multisite || r.active || r.result !== "exception") { console.error("multisite:", r); process.exit(1); }
console.log("multisite: activation refused");' "$work/out/result.txt"
