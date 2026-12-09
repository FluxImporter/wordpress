#!/usr/bin/env bash
#
# Checks a zip that bin/build-zip.sh built, unpacked, as WordPress would install it:
#
#   bin/check-zip.sh [dist/flux-importer-<version>.zip]
#
# - nothing from tests/ (the browser walk's mu-plugins among them), node_modules/ or spikes/, no docs/ and no dotfiles;
# - the files the plugin needs are there, and the bundled libraries keep their licences;
# - the shipped-dependencies checks (tests/Unit/ShippedDependenciesTest.php) pass against the unpacked plugin;
# - Markdown converts through the scoped league/commonmark, and no unscoped copy is reachable.
#
# Needs the development install (`composer install`) for PHPUnit.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

zipfile="${1:-}"
if [ -z "$zipfile" ]; then
    zipfile="$(ls -t dist/flux-importer-*.zip 2>/dev/null | head -n 1 || true)"
fi
if [ -z "$zipfile" ] || [ ! -f "$zipfile" ]; then
    echo "check-zip: no zip; run bin/build-zip.sh first" >&2
    exit 1
fi

fail() {
    echo "check-zip: $*" >&2
    exit 1
}

echo "Checking $zipfile"

listing="$(unzip -Z1 "$zipfile")"

excluded="$(printf '%s\n' "$listing" | grep -cE 'tests/|node_modules/|spikes/' || true)"
[ "$excluded" = 0 ] || fail "$excluded entries from tests/, node_modules/ or spikes/"
if printf '%s\n' "$listing" | grep -qE '(^|/)\.[^/]+'; then
    fail "dotfiles: $(printf '%s\n' "$listing" | grep -E '(^|/)\.[^/]+' | head -n 5 | tr '\n' ' ')"
fi
if printf '%s\n' "$listing" | grep -qE '^flux-importer/docs/'; then
    fail "docs/ is in the zip"
fi
if printf '%s\n' "$listing" | grep -qvE '^flux-importer/'; then
    fail "an entry outside flux-importer/"
fi

unpacked="$root/dist/check"
rm -rf "$unpacked"
mkdir -p "$unpacked"
unzip -q "$zipfile" -d "$unpacked"
plugin="$unpacked/flux-importer"

for file in fluximporter.php uninstall.php readme.txt LICENSE HOOKS.md \
    vendor/autoload.php vendor-prefixed/autoload.php \
    build/imports-home.js build/imports-wizard.js build/settings.js \
    assets/admin/js/imports/home.js assets/admin/css/theme.css \
    vendor/fluximporter/jsonata-php/LICENSE vendor-prefixed/league/commonmark/LICENSE \
    assets/admin/fonts/OFL-Inter.txt assets/admin/fonts/OFL-SpaceGrotesk.txt assets/admin/fonts/OFL-JetBrainsMono.txt; do
    [ -f "$plugin/$file" ] || fail "missing $file"
done
for package in "$plugin"/vendor-prefixed/*/*/; do
    case "$package" in */composer/*) continue ;; esac
    ls "$package" | grep -qi '^licen[cs]e' || fail "no licence file in ${package#"$plugin"/}"
done

echo "Shipped dependencies:"
FLUX_IMPORTER_PACKAGE_ROOT="$plugin" vendor/bin/phpunit --no-coverage --filter ShippedDependenciesTest

echo "Markdown through the scoped league/commonmark:"
php -d display_errors=stderr -r '
    $plugin = $argv[1];
    require $plugin . "/vendor/autoload.php";
    require $plugin . "/vendor-prefixed/autoload.php";
    if (class_exists("League\\CommonMark\\CommonMarkConverter")) {
        fwrite(STDERR, "an unscoped League\\CommonMark is autoloadable\n");
        exit(1);
    }
    if (! class_exists("FluxImporter\\Template\\PortableTextHtml")) {
        fwrite(STDERR, "the plugin classmap does not load FluxImporter\\Template\\PortableTextHtml\n");
        exit(1);
    }
    $converter = new FluxImporter\Vendor\League\CommonMark\CommonMarkConverter(
        ["html_input" => "allow", "allow_unsafe_links" => false],
    );
    $html = trim($converter->convert("# Hello *world*\n\n- [a link](https://example.com)\n")->getContent());
    $expected = "<h1>Hello <em>world</em></h1>\n<ul>\n<li><a href=\"https://example.com\">a link</a></li>\n</ul>";
    if ($expected !== $html) {
        fwrite(STDERR, "unexpected HTML:\n" . $html . "\n");
        exit(1);
    }
    echo "OK\n";
' "$plugin"

echo "check-zip: $zipfile passed ($(printf '%s\n' "$listing" | wc -l | tr -d ' ') entries, $(du -h "$zipfile" | cut -f1))"
