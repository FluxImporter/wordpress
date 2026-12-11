#!/usr/bin/env bash
#
# Sets the plugin's version everywhere a release checks it:
#
#   bin/set-version.sh 1.0.0
#
# the Version header and FLUX_IMPORTER_VERSION in fluximporter.php, readme.txt's Stable tag, and package.json. Add the
# version's Changelog entry to readme.txt yourself. The release workflow refuses a tag that doesn't match all four.
set -euo pipefail

version="${1:-}"
if ! printf '%s' "$version" | grep -qE '^[0-9]+\.[0-9]+\.[0-9]+$'; then
    echo "usage: bin/set-version.sh <major.minor.patch>" >&2
    exit 1
fi

cd "$(dirname "${BASH_SOURCE[0]}")/.."

sed -i -E "s/^( \* Version:[[:space:]]*).*/\1$version/" fluximporter.php
sed -i -E "s/^define\('FLUX_IMPORTER_VERSION', '[^']*'\);/define('FLUX_IMPORTER_VERSION', '$version');/" fluximporter.php
sed -i -E "s/^(Stable tag:[[:space:]]*).*/\1$version/" readme.txt
sed -i -E "0,/\"version\": \"[^\"]*\"/s//\"version\": \"$version\"/" package.json

grep -n "Version:\|FLUX_IMPORTER_VERSION'" fluximporter.php
grep -n "^Stable tag:" readme.txt
grep -n '"version"' package.json | head -n 1
if ! grep -qF "= $version =" readme.txt; then
    echo "readme.txt has no Changelog entry \"= $version =\" yet." >&2
fi
first="$(awk '/^== Changelog ==/ { c = 1; next } c && /^= .* =[[:space:]]*$/ { sub(/^= /, ""); sub(/ =[[:space:]]*$/, ""); print; exit }' readme.txt)"
if [ "$first" != "$version" ]; then
    echo "readme.txt's first Changelog entry is \"= $first =\": the release check refuses a tag until \"= $version =\" is first." >&2
fi
