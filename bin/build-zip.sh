#!/usr/bin/env bash
#
# Builds dist/flux-importer-<version>.zip: the package submitted to wordpress.org and attached to a GitHub release.
#
#   bin/build-zip.sh
#
# The zip holds one folder, flux-importer/, built from the files git tracks on the paths listed below, so nothing
# ignored, untracked or outside them slips in (an untracked file there stops the build: commit or remove it):
#
# - the plugin's PHP (fluximporter.php, uninstall.php, src/, includes/), readme.txt, LICENSE, and docs/hooks.md as HOOKS.md;
# - assets/ (the admin's unminified JavaScript sources, its CSS and its fonts), without __tests__ folders or the
#   developers' notes (Markdown);
# - build/ from `npm run build`, and languages/ when it exists;
# - vendor/ from `composer install --no-dev --no-scripts`, with Strauss run from its phar (Strauss is a dev package,
#   so the Composer script that runs it in development can't run here) and the autoloader dumped classmap-
#   authoritative, and vendor-prefixed/, the scoped league/commonmark and its dependencies.
#
# Everything else stays out: tests/ (with the browser walk's mu-plugins), docs/, spikes/, node_modules/, dotfiles and
# the development config. bin/check-zip.sh then checks the zip.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

# Strauss 0.22.2, the version composer.lock pins, from its GitHub release. The checksum is of that release's phar.
strauss_version='0.22.2'
strauss_sha256='ac19dc525f595959bf1b4c5371dc8072e00eefe3051b9691a3cddaa204fd5542'

version="$(sed -n 's/^ \* Version:[[:space:]]*//p' fluximporter.php | tr -d '[:space:]')"
if [ -z "$version" ]; then
    echo "build-zip: no Version header in fluximporter.php" >&2
    exit 1
fi

# Only tracked files go in the zip: stop before touching dist/ if anything untracked sits where it packs from.
packed=(fluximporter.php uninstall.php readme.txt LICENSE composer.json composer.lock package.json webpack.config.js
    src includes assets languages)
untracked="$(git ls-files --others --exclude-standard -- "${packed[@]}")"
if [ -n "$untracked" ]; then
    echo "build-zip: untracked files where the zip packs from; commit or remove them:" >&2
    echo "$untracked" >&2
    exit 1
fi

dist="$root/dist"
stage="$dist/build"
pkg="$stage/flux-importer"
zipfile="$dist/flux-importer-$version.zip"
rm -rf "$stage" "$zipfile"
mkdir -p "$pkg" "$dist/cache"

echo "Building flux-importer $version"

# 1. The admin bundles.
npm run build

# 2. The files the plugin needs at runtime, the sources of its bundles and how they are built.
git ls-files -z -- "${packed[@]}" \
    | grep -zv '/__tests__/' \
    | grep -zv '^assets/.*\.md$' \
    | xargs -0 -I{} cp --parents {} "$pkg/"
cp -R build "$pkg/build"
cp docs/hooks.md "$pkg/HOOKS.md"

# 3. Runtime dependencies only, scoped by Strauss, with a classmap-authoritative autoloader.
strauss="$dist/cache/strauss-$strauss_version.phar"
if [ ! -f "$strauss" ]; then
    curl -fsSL -o "$strauss.part" \
        "https://github.com/BrianHenryIE/strauss/releases/download/$strauss_version/strauss.phar"
    mv "$strauss.part" "$strauss"
fi
if ! echo "$strauss_sha256  $strauss" | sha256sum -c --status; then
    echo "build-zip: $strauss does not match its pinned checksum" >&2
    exit 1
fi
(
    cd "$pkg"
    composer install --no-dev --no-scripts --no-interaction --no-progress --prefer-dist
    php "$strauss"
    composer dump-autoload --no-dev --classmap-authoritative --no-interaction
)

# The JSONata fork isn't scoped (its namespace already is the plugin's): keep only its code and licence.
jsonata="$pkg/vendor/fluximporter/jsonata-php"
find "$jsonata" -mindepth 1 -maxdepth 1 ! -name src ! -name LICENSE ! -name README.md ! -name composer.json \
    -exec rm -rf {} +
rm -rf "$pkg/vendor/bin"
# Strauss writes class aliases from the original names for development; nothing loads them, and the zip must not
# declare an unprefixed function.
rm -f "$pkg/vendor/composer/autoload_aliases.php"

# 4. No dotfiles, and Composer's files only as documentation of the dependencies.
find "$pkg" -name '.*' -exec rm -rf {} +

# 5. The zip, with flux-importer/ at its root.
(
    cd "$stage"
    if command -v zip >/dev/null 2>&1; then
        zip -qrX "$zipfile" flux-importer
    else
        python3 -m zipfile -c "$zipfile" flux-importer
    fi
)

echo "Built $zipfile ($(du -h "$zipfile" | cut -f1))"
