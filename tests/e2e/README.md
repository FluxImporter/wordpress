# Browser end-to-end walk

`run.mjs` drives the whole product through a real WordPress admin in Chromium:
create an importer from an uploaded JSON file, add a filter, map fields, save,
publish, run the import, then edit the saved importer and confirm the change and
the filter both survive a reload.

It starts on the Imports home (`admin.php?page=flux-importer`) at 1280 and 782
px wide, opening each tab and checking that the page never scrolls sideways.
Until each tab's slice adds its REST route, every tab shows its empty state.

It exists because the unit suites cannot see a whole class of defect. Everything
here was green in Jest and PHPUnit while the product was broken:

- WordPress allows neither `.json` nor `.xml` uploads, so the File source only
  ever accepted CSV. The stub `wp_check_filetype()` mapped all three.
- `wp_handle_upload()` is not loaded during a REST request, so every upload that
  got past the mime gate fataled. The stub always defined it.
- `remove_submenu_page()` during `admin_menu` makes the edit page answer 403
  rather than hiding it. The unit test asserted the call happened — which was
  the thing breaking the page.

## Running it

The site must be a real WordPress install with this plugin active.

```bash
# 1. Point the install at this working copy and swap out anything that
#    registers the same top-level menu slug.
ln -sfn "$PWD" /path/to/wordpress/wp-content/plugins/flux-importer-dev
cd /path/to/wordpress
wp plugin activate flux-importer-dev

# 2. A user to log in as.
wp user create e2ebot e2ebot@example.test --role=administrator \
   --user_pass='E2eBot!Pass123'

# 3. Build the assets — the walk exercises the built bundles, not the sources.
cd -
npm run build

# 4. Go.
node tests/e2e/run.mjs
```

Screenshots land in `tests/e2e/shots/` (gitignored), one per step plus one per
failure, and `report.json` carries the step results and any console errors,
page errors or failing `wp-json` requests.

## Environment

| Variable | Default | Why you might set it |
|---|---|---|
| `WP_BASE` | `https://test.test` | A different local site |
| `WP_USER` / `WP_PASS` | `e2ebot` / `E2eBot!Pass123` | A different login |
| `CHROME_PATH` | Playwright's own | The installed browser build does not match the installed `playwright` version |

The hostname in `WP_BASE` is mapped to `127.0.0.1` with Chromium's
`--host-resolver-rules`, so a `.test` domain works without touching
`/etc/hosts`. TLS errors are ignored, which local certificates need.

On a machine missing `libasound.so.2`, Chromium will not start; point
`LD_LIBRARY_PATH` at a directory containing a copy rather than installing it
system-wide.

## Writing steps

**Scope every locator to the plugin's React root** — `#flux-importer-imports`,
`#flux-importer-create`, `#flux-importer-edit` or `#flux-importer-run`.
Unscoped text matches hit the WordPress admin sidebar: an early version of this
walk clicked `text=Post`, navigated to the posts list, and silently "passed"
several later steps while testing the wrong page entirely.

Assert on something the product had to compute. `getByText` against a search
page that echoes your search term back in its heading will pass whether or not
the import worked.

## Cleaning up

The walk creates importers named `E2E Products <timestamp>`, uploads
`fixture-products.json`, and imports posts titled after the fixture's records.
Remove them, restore whatever plugin you deactivated, and delete the user.
