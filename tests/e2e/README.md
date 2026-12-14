# Browser end-to-end walk

`run.mjs` drives the plugin through a real WordPress admin in Chromium: the
Settings screen (General's Last import column saved and reloaded, and no chunk
size; the range error on the AI tab's Instructions; AI agent access on the Advanced
tab, which is off until turned on, lists the 8 agent tools once on, stays on
after a reload and is turned off again, at 1280 and 390 px; the AI tab with no
provider connected to WordPress (it points to Settings → Connectors and offers no
key) and with the walk's stub provider connected; reset), then the New import wizard
(`admin.php?page=flux-importer&view=new`). The Imports screen has no
`fluxImporterMain`, so the walk reads the REST root and nonce from the Settings
page and adds `window.__fluxRest()` to every page for its own REST calls.

In the wizard it uploads a semicolon CSV on Source (Delimiter `;`, the sample
reads 3 records and 3 keys), adds the custom field `price` as a number on Map,
ticks Save as template, and goes on to Preview: the dry run plans 3 to create.
Run import shows Import complete with 3 created and View the entries. It then
opens the wizard again on the saved template (`?template=<id>`), uploads the same
file and loads the template: Preview and Run both say "No changes" (3 unchanged,
"3 records were already up to date."). Each step is taken at 1280 and 390 px
(named after `FLUX_E2E_SCHEME`) with no sideways scroll, and every form control
shown at 1280 px must still show at 390 px. It then holds the AI provider's
answer (`page.route`), goes Back to Source and to Map again, and expects the
suggestions by name with Next: Preview enabled.

The AI goes through WordPress 7.0's AI Client only. The must-use
`flux-e2e-ai-stub.php` registers the suite's stub provider
(`tests/Support/StubAiProvider.php`) with it, so prompts go through core's real
builder and nothing leaves the site; the walk sets its mode over
`POST flux-e2e/v1/ai`: `off` (not connected), `fail` (connected, every prompt
answers 503, so the wizard falls back to name matching) or `map`. In `map`, the
stub answers a mapping suggestion when the prompt is EmDash's (its system
instruction, a JSON schema, the payload between `<import_data>` tags), and Map
says "Suggestions by AI and name matching.": Key `sku`, Title `name` and Order
`price` (a number) carry the AI badge, Author stays empty, and the note says 2
suggestions named fields that do not exist and 1 option was dropped (screenshots
at 1280 and 390 px); the route names the provider `wordpress` and the model
`flux-stub-model`. The stub goes back to `fail` afterwards and `off` at the end.
Setting a mode also clears the plugin's hourly AI call count (the stub does it,
for the walk only), since every walk spends several calls and a few walks in one
hour would reach the limit of 30. The stub needs WordPress 7.0 or later.

It pauses a dry run over
REST while holding its first step, expects the "paused" lead with no "No
changes" and Run import held, then Try again to finish it. Over REST it then checks the rules
the wizard relies on: a template of format version 2 and a taken name are
refused, a real run without a finished dry run is refused, and `templateId` with
`template` together is refused.

On the Jobs tab, Roll back on the import's row opens the rollback dialog: its
dry rollback counts 3 to delete (screenshots at 1280 and 390 px, with no
sideways scroll), and Roll back 3 entries starts the rollback. The walk holds the
dialog's own steps back, sees "You can close this. The rollback keeps running
and shows in Jobs.", closes the dialog (focus returns to the row) and calls
`wp-cron.php` until the scheduler's tick has finished the rollback in the
background. The rows then say Rolled back and Rollback of (3 deleted), the posts
are in the Trash, and a second rollback is refused. The walk deletes the posts
for good at its end, so it can run twice in a row. WordPress's cron must be on
(no `DISABLE_WP_CRON`).

It then imports a post with media: the feed mu-plugin serves two PNGs, one
mapped to `post_thumbnail` (with its alt) and one in `portableText` HTML by a
relative `src` resolved against the mapping's `baseUrl`. The walk checks the
featured image, the content's `wp-image-<id>`, and takes the post editor and the
media library at 1280 and 390 px (named after `FLUX_E2E_SCHEME`). The rollback
dialog's dry rollback counts 3 to delete, and the rollback trashes the post and
deletes both images.

It then imports two posts from a block layout (a `blocks` mapping): it builds a
synced pattern with the editor's own block API (`wp.blocks.createBlock` and
`serialize`, so the markup is what this WordPress's blocks save) holding
placeholders in a heading, an image (with a link and a caption), a paragraph
with a link, a button, a media-text, a cover, a quote, a pullquote, a details
and a table, and checks `GET layouts` counts its 3 image placeholders. The
import goes through the wizard: Author stays unmapped (the feed's `author` column is a
byline for the citation, not a user; name matching never suggests Author, and the Map
step says so), Value for Content set to A block layout, the
pattern picked in Block layout (its placeholders listed), saved as a template.
Preview shows the content as readable text, not block markup, and Run creates
2. One record has every value; the
other has none of the optional ones (no images, caption, citation or summary,
a relative link). The walk checks the filled, escaped text and the three
imported images of the first, that the second has no caption, citation, image
or relative link and reads "Details", opens both in the block editor with every
block valid, and takes each at 1280 and 390 px (named after
`FLUX_E2E_SCHEME`). It deletes the posts, the images, the pattern and the
template at its end.

It then opens the Imports home (`admin.php?page=flux-importer`) at 1280 and 782
px wide: each tab, its count against the route's `total`, New import pointing
into the wizard, and no sideways scroll. Jobs and Templates show what the run
made; Sources and Schedules show their empty states. The Sources empty state reads "No sources yet" with no Pro line
while a provider adds kinds (the e2e provider mu-plugin), and "No URL sources yet" with the pricing link otherwise. It then adds a URL source
through the Sources tab's dialog, checks the route lists it and the summary
counts it, checks a second source by the same name is refused, and deletes it
through the route. It then adds a source of a connector kind: `tests/e2e/mu-plugins/flux-e2e-provider.php`
adds the kind `e2e-files` with a form, as Flux Importer Pro adds its connectors (`GET sources/kinds`
lists it, never `url`). In the Sources dialog it picks the kind, sees the form's notice, has `22.5`
refused as a port, and saves the source; the route keeps the password only as the name of a `secret`
credential. The table shows "E2E files · host · path" (1280 and 782 px), and Edit shows the stored
password as Saved with Replace, never its value (782 px). In the wizard's Saved tab it uses the source:
the format proposed from the path's extension waits for "Yes, it is CSV" (Next: Map is held by "Confirm
the format"), then Next reaches Map, at 1280 and 782 px with no sideways scroll. The source and its
credential are deleted at the end. It then adds a header credential under the Sources tab's
Credentials (Task 24c; the value typed into a password input, and found nowhere on the page or in the route's
answer afterwards), adds a URL source that sends it and fetches it: `/?flux_e2e_keyed=<prefix>` in the feed mu-plugin
answers 401 without the header. The wizard imports that source with Create missing terms ticked in the Categories
row's Details, and the record's category, which the site lacks, is created and set on the post (Sources tab and
Details at 1280 and 782 px). Replace sends a new value (the feed then wants only it, and Fetch now works); Delete
names the source that uses it, and the sources' table then reads "<name> (missing)". The posts, the category, the
source and the credential are deleted at the end. Both dialogs are taken at 1280 and 782 px too, and the step names
the WordPress version the front page's generator tag reports; with `FLUX_E2E_EXPECT_WP=6.5.15` it fails on any other
(a new install turns on major core auto-updates, so an older wp-env site updates itself once WP-Cron runs: set
`AUTOMATIC_UPDATER_DISABLED` in its `wp-config.php` first). Then Options → Advanced → Owner (Task 24c fix round 1): a
template saved over REST with an owner, typed again in the wizard, is named as a clash; a malformed owner holds Next;
a new one is saved as the template's `rules.owner` and stamped on the 2 posts the run creates (`GET owners/entries`);
and that template loaded again and saved under yet another owner says its entries keep the old one (1280 and 782 px).
The posts, both templates and the source are deleted at the end. It then schedules the walk's template on a new source
through the Schedules tab's New schedule dialog (daily at 06:00 UTC, as drafts),
checks the route and the table show it, pauses it with its Active switch and
deletes it through its menu. It then schedules the walk's feed with two addresses under Notifications and
"After every run" (a bad address is refused in words; screenshots at 1280 px, and Edit reading the setting back at
390 px). `tests/e2e/mu-plugins/flux-e2e-mail.php` keeps every `wp_mail()` in an option instead of sending it: Run
now emails each address its summary (the source by name and host only, a link to the job), and the Run log says who
was emailed and that it shows 1 run. Its Open link reaches the run's row on the Jobs tab, whose Download log saves
`fluximporter-<id>.csv`: the log's header and the 2 created records, with no Download failed records. The feed then answers 404: the first failed launch alerts each address once, the second alerts no one,
and the Run log lists the one alert (at 390 px). It then schedules a 3-record feed with "Fail the run when the source has fewer
than this many records" set to 50 (0 is refused), runs it and checks the job failed with `TOO_FEW_RECORDS`
having written nothing; the Jobs tab shows why and offers no Resume. It edits the schedule at 390 px, clears
the setting and checks the route drops it, then sets 50 on the wizard's Map step: the dry run reports the same
problem and Run import stays disabled. It then gives a schedule a webhook trigger in its Edit dialog (at 1280 and
390 px): Create shows the token once and focuses it, Rotate shows a new one, Revoke asks first and focuses Create, and
the reopened dialog shows the URL without the token. With `curl` (no login), a wrong and a missing token get the same
401, the token with a JSON body gets 202 and a second call 429 with `Retry-After`; the tick then runs one job (2
created). The paused schedule answers 429 until the minute is over, then 409 `schedule_paused`; resumed, with a real
import of its template unfinished, it answers 409 `schedule_busy` and nothing is queued. It then imports a saved
source's fetch of 3 records, gives the feed a fourth, and on the Jobs tab (at 1280 and 390 px) uses "Dry run the whole
file again" on the import's row: the dry run reads the staged 3 records, opens in its plan ("No changes"), and Run import
imports it. A new fetch removes the button. Over REST, `onlyKey` re-imports the fourth record alone (1 created), a key
no record has fails `KEY_NOT_FOUND`, which the plan says in words with Run import held, and `reuseStaged` on a real run
is refused 400. It then imports two posts from a saved source with a template named with markup (`info <b>`, which
must show as text) and checks the posts list has no Last import column until Settings ticks Posts under "Show a Last
import column". The list then reads "Today HH:MM UTC · Created" with the template in the tooltip, at 1280 and 782 px
(under the row's toggle). The post's Import box reads the same line, its record key and a link to the run log, in the
block editor at 1280 and 782 px and in the classic editor (`tests/e2e/mu-plugins/flux-e2e-classic.php` turns the block
editor off for a request with `flux_e2e_classic`). "Re-import this post" opens the Jobs tab on a dry run of that record
alone (`onlyKey`, "No changes", Run import enabled, `plan=` gone from the address); Run import imports it and the box
then says "Unchanged". It then fetches the feed with semicolons
(`&sep=semicolon`) From a URL in the wizard, chooses Delimiter `;`, checks the
saved source keeps it, saves and runs the template, then schedules it on that
source and runs the schedule: its run reads the same 2 records (2 unchanged,
none failed). It then pages through a JSON API (the feed mu-plugin's `/flux-e2e-pages/<prefix>.json?page=N`, two
records a page): on the wizard's Source step the saved source offers Pages (A page number; a Most pages of 0 is refused,
emptied it is fine; at 1280 and 390 px), the sample stays page 1 (2 records), the dry run and the import read all 5, and
the source's last fetch read 4 pages. A schedule of the saved template on that source, run once a sixth record arrives,
fetches every page again (1 created, 5 unchanged). On the Templates tab it exports the walk's template
through its menu and reads the download back, imports the shared EmDash posts
template through Import a template and checks the row says Needs re-mapping.
"Re-map it in the wizard" opens the wizard on it: after an upload and Load
template, Fields to re-map asks Import as first (nothing chosen, Next held by
"Choose what each record becomes"), then Map is blocked until each field and
taxonomy is re-mapped to a WordPress target; Preview then runs a dry run of 1 record, and the route says
the template no longer needs re-mapping. The walk deletes it through its menu. It then maps the Published date
(`publishedAt`) from a CSV's `date_gmt` column: name matching picks it, the Date (`post_date`) row isn't listed, and
the value's lack of a timezone shows the hint until Timezone is UTC (at 1280 and 390 px). The dry run shows
"Published date: — → 2024-03-01T09:30:00.000Z", the post is published with that `date_gmt`, the classic editor's
Publish box shows the same date in the site's timezone, and the rollback moves the post to the Trash. The retired
Create, Run and Edit screens must no longer mount. However the walk ends, a `finally` deletes the
posts its import created (its real job's `created` rows, through the core REST
API), so it runs again on the same site.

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

The site must be a real WordPress install with this plugin active, and not a production one: the walk's mu-plugins
are test doubles that do nothing when `wp_get_environment_type()` is `production` (wp-env's sites are `local`; set
`WP_ENVIRONMENT_TYPE` to `local` or `development` in `wp-config.php` elsewhere).

```bash
# 1. Point the install at this working copy and swap out anything that
#    registers the same top-level menu slug.
ln -sfn "$PWD" /path/to/wordpress/wp-content/plugins/flux-importer-dev
cd /path/to/wordpress
wp plugin activate flux-importer-dev

# 2. A user to log in as.
wp user create e2ebot e2ebot@example.test --role=administrator \
   --user_pass='E2eBot!Pass123'

# 3. The AI stub (a provider for WordPress 7.0's AI Client that answers on the
#    site; it loads tests/Support/StubAiProvider.php from this plugin); the feed; the mail
#    catcher, so the run emails are kept, never sent; the classic-editor switch;
#    and the fake connector kind.
cp tests/e2e/mu-plugins/flux-e2e-*.php /path/to/wordpress/wp-content/mu-plugins/

# 4. Build the assets — the walk exercises the built bundles, not the sources.
cd -
npm run build

# 5. Go.
FLUX_E2E_ACK_SETTINGS_RESET=1 node tests/e2e/run.mjs
```

Against wp-env instead (`npx wp-env start`; the plugin is active there):

```bash
npx wp-env run cli sh -c "mkdir -p wp-content/mu-plugins && cp wp-content/plugins/<this-folder>/tests/e2e/mu-plugins/flux-e2e-*.php wp-content/mu-plugins/"
WP_BASE=http://localhost:8888 WP_USER=admin WP_PASS=password FLUX_E2E_ACK_SETTINGS_RESET=1 node tests/e2e/run.mjs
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
| `FLUX_E2E_SCHEME` | `default` | Names the screenshots after the admin colour scheme (`midnight`) |
| `FLUX_E2E_ONLY` | every step | Runs only the named steps, comma-separated (`connector-kinds`), after signing in |

The hostname in `WP_BASE` is mapped to `127.0.0.1` with Chromium's
`--host-resolver-rules`, so a `.test` domain works without touching
`/etc/hosts`. TLS errors are ignored, which local certificates need.

On a machine missing `libasound.so.2`, Chromium will not start; point
`LD_LIBRARY_PATH` at a directory containing a copy rather than installing it
system-wide.

## Writing steps

**Scope every locator to the plugin's React root** — `#flux-importer-imports`
or `#flux-importer-settings`.
Unscoped text matches hit the WordPress admin sidebar: an early version of this
walk clicked `text=Post`, navigated to the posts list, and silently "passed"
several later steps while testing the wrong page entirely.

Assert on something the product had to compute. `getByText` against a search
page that echoes your search term back in its heading will pass whether or not
the import worked.

## Cleaning up

The walk saves a template named `E2E Semicolons <timestamp>`, uploads
`fixture-semicolons.csv`, and imports three posts titled `Semicolon …`; it
resets the plugin's settings at the end. Remove the posts, the template and the
upload, restore whatever plugin you deactivated, and delete the user.
