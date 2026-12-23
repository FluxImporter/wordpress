#!/usr/bin/env bash
#
# Copy the shared fixtures (docs/shared/fixtures/ in the emdash repo) at one merged commit into
# tests/Fixtures/shared/, and the shared presets (docs/shared/presets/) at the same commit into
# tests/Fixtures/shared-presets/, and record that commit in tests/Fixtures/shared/SOURCE. A commit from before the
# presets existed leaves tests/Fixtures/shared-presets/ out.
#
# Usage: bin/sync-shared-fixtures.sh <emdash-sha>
#
# The sha must be the full 40 characters. EMDASH_REPO overrides the repository to fetch from (a URL or a local path).
# CI re-runs this at SOURCE's sha and fails if tests/Fixtures/shared/ or tests/Fixtures/shared-presets/ differs, so
# never edit the copies by hand: change the fixtures or presets in the emdash repo, merge, then sync to the merge commit.

set -euo pipefail

sha="${1:-}"
if [[ ! "$sha" =~ ^[0-9a-f]{40}$ ]]; then
	echo "usage: $0 <emdash-sha> (the full 40-character commit sha)" >&2
	exit 2
fi

repo="${EMDASH_REPO:-https://github.com/FluxImporter/emdash.git}"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
dest="$root/tests/Fixtures/shared"
presets="$root/tests/Fixtures/shared-presets"

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

git -C "$work" init -q
git -C "$work" fetch -q --depth 1 "$repo" "$sha"

if ! git -C "$work" cat-file -e "FETCH_HEAD:docs/shared/fixtures" 2>/dev/null; then
	echo "error: $sha in $repo has no docs/shared/fixtures/" >&2
	exit 1
fi

rm -rf "$dest"
mkdir -p "$dest"
git -C "$work" archive --format=tar "FETCH_HEAD:docs/shared/fixtures" | tar -x -C "$dest"
printf '%s\n' "$sha" > "$dest/SOURCE"

rm -rf "$presets"
if git -C "$work" cat-file -e "FETCH_HEAD:docs/shared/presets" 2>/dev/null; then
	mkdir -p "$presets"
	git -C "$work" archive --format=tar "FETCH_HEAD:docs/shared/presets" | tar -x -C "$presets"
fi

echo "Synced $(find "$dest" -type f ! -name SOURCE | wc -l | tr -d ' ') fixture files from $repo at $sha"
if [[ -d "$presets" ]]; then
	echo "Synced $(find "$presets" -type f | wc -l | tr -d ' ') preset files from $repo at $sha"
fi
