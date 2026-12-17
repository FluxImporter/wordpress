# wordpress.org checklist

Run before every submission to wordpress.org and before every release tag. Each item says how it was checked and
what it found, for the zip `dist/flux-importer-0.1.0.zip` built by `bin/build-zip.sh` on 2026-12-08 from the branch
`wordpress-org-packaging` (WordPress Task 24).

## Before submitting to wordpress.org

In this order (owner Ruling 65: the site comes before the submission, because the plugin header's Plugin URI and the
directory listing point at fluximporter.com/wordpress/):

- [ ] **Put your wordpress.org username in `readme.txt`'s `Contributors`** (it is the placeholder
  `REPLACE-WITH-WPORG-USERNAME`), and the author name you want in the plugin header, by pull request.
- [ ] **Make one real AI call through WordPress's AI Client** on WordPress 7.0 or later: connect a provider under
  Settings > Connectors, then run Detect with AI and the Map step's suggestions. The WordPress suite and the browser
  walk check the calls against the real AI Client with no provider connected and with a stub provider registered in
  it (`tests/Support/StubAiProvider.php`), and the unit suite with a stand-in builder; none reaches a real provider.
- [ ] **Merge the site's WordPress pull requests**: the WordPress page and docs section that replace "coming soon"
  (Task 24b) and "WordPress agent access docs" (fluximporter-site #24). Merging deploys
  https://www.fluximporter.com/wordpress/.
- [ ] **Set the version and build the zip** as below (`bin/set-version.sh`, with the `docs/hooks.md` check, then
  `bin/build-zip.sh && bin/check-zip.sh` on a clean `main`), and submit that zip at https://wordpress.org/plugins/developers/add/ asking for the slug
  `flux-importer`.

## Which commit each release is tagged at

- **v1.0.0 is tagged at `f4fc5c6`** (2026-12-17), the `main` merge the resubmitted zip was built from (sha256
  `f9b891e5e0daa72b63522052155f13ce5389eb76787a63bb002e9a48b76410d5`). The first submission (2026-12-09) came back
  from review; the fixes for it and the published-date work (once planned as 1.0.1) are all in 1.0.0, whose readme.txt
  has a single `= 1.0.0 =` Changelog entry. The GitHub release v1.0.0 carries the zip the Release workflow built from
  that tag, the same plugin code (only Composer's generated autoloader files differ), so WordPress Pro buyers can
  install the free plugin before it is listed.
- **When wordpress.org approves 1.0.0,** fill SVN `trunk` and `tags/1.0.0` from that same code (the resubmitted zip).
  Don't add anything to it.
- **If wordpress.org asks for changes,** don't move the v1.0.0 tag: make them on `main` and release 1.0.1 as below,
  then submit that.
- **1.0.1 and later are released from `main`.** Run `bin/set-version.sh 1.0.1` on a branch, add a `= 1.0.1 =` entry at
  the top of readme.txt's Changelog, merge it by pull request, then tag `v1.0.1` at that merge.
- **The release check refuses a mismatch.** `.github/workflows/release.yml` fails unless the tag, the Version header,
  `FLUX_IMPORTER_VERSION`, readme.txt's Stable tag and readme.txt's first Changelog entry all name the same version.
  `bin/set-version.sh` warns when the first Changelog entry is another version.

## Before tagging a release

- [ ] **Turn GitHub Actions back on.** It is off in this private repo while it is developed (owner Ruling 48, it bills
  minutes): `gh workflow enable CI` and `gh workflow enable Release`.
- [ ] **Run the full CI matrix** on `main`: Actions → CI → Run workflow (`workflow_dispatch`). It runs PHP 8.1 and 8.3,
  the real-WordPress suite on 6.5, 6.9.12 and latest, the multisite suite, and the shared-fixtures check. Every job
  must pass.
- [ ] **Check the commit you tag** against "Which commit each release is tagged at" above: v1.0.0 is done (at
  `f4fc5c6`); every later version at the `main` merge that set it.
- [ ] **Set the version** with `bin/set-version.sh <version>` (the Version header, `FLUX_IMPORTER_VERSION`, readme.txt's
  Stable tag and package.json), make its Changelog entry the first one in readme.txt, and merge that by pull request.
  Skip this for v1.0.0, whose commit already says 1.0.0.
- [ ] **Check the version `docs/hooks.md` names.** It says the hooks are "stable from 1.0.0" and that the development
  versions' hooks were removed "before 1.0.0", which is true once the first release is 1.0.0. If the first release
  has another number, change both to it in the same pull request as the version.
- [ ] **Push the tag** `v<version>`. `.github/workflows/release.yml` refuses a tag that doesn't match the version or
  whose readme.txt Changelog starts with another version, builds the zip, runs `bin/check-zip.sh` on it and attaches
  it to the tag's GitHub release.

## The zip

- [x] **Build and check.** `bin/build-zip.sh && bin/check-zip.sh`. The build installs runtime dependencies only
  (`composer install --no-dev --no-scripts`), runs Strauss 0.22.2 from its phar (checksum pinned in the script),
  dumps a classmap-authoritative autoloader and packs `vendor-prefixed/`. The check unpacks the zip and runs
  `ShippedDependenciesTest` against it (4 tests, 1,290 assertions: every runtime package autoloads under
  `FluxImporter\`, the scoped copies declare only prefixed names) and converts Markdown through the scoped
  league/commonmark with no unscoped copy reachable. Result: passed, 964 entries, 1.7 MiB (1,774,748 bytes).
- [x] **Nothing that mustn't ship.** `unzip -l dist/flux-importer-*.zip | grep -cE 'tests/|node_modules/|spikes/'`
  gives `0`. `tests/` holds the browser walk's mu-plugins, among them the AI stub that connects a stub provider to
  WordPress's AI Client. `docs/` and dotfiles are out too (`bin/check-zip.sh` fails on any).
- [x] **`docs/hooks.md` ships as `HOOKS.md`.** Plugin Check warns `unexpected_markdown_file` for it; the warning is
  accepted because the hooks reference is meant to ship with the plugin.

## Plugin Check

- [x] **No errors.** `wp plugin check flux-importer` (Plugin Check 2.2.0) on the zip installed in a fresh site:
  0 errors on WordPress 6.5.15 with PHP 8.1, and 0 errors on WordPress 7.2 with PHP 8.3. After the first review
  (2026-12-14), the resubmitted zip again: 0 errors on WordPress 7.2 and on 6.5.15, both with PHP 8.1 (wp-env), with
  the same warnings on both, listed below. After the review's fix round 1 (URL fetches through the HTTP API's own
  hooks, one cURL option call left), the same: 0 errors and the same warnings on 7.2 and on 6.5.15. After the second
  review (2026-12-16; agents kept away from users, roles checked on rollback), on clean installs with `WP_DEBUG` and
  `WP_DEBUG_LOG` on: 0 errors and the same warnings on 7.2 and on 6.5.15, and nothing in `debug.log` but the plugin's
  own schedule messages from the walk.

  Fixed (they were errors):

  - `wp_function_not_compatible_with_requires_wp`: `mb_chr()` is a WordPress function (a polyfill) only from 7.1. The
    XLSX and XML readers use `Utf8::chr()` instead.
  - `missing_direct_file_access_protection`: `includes/class-autoloader.php` exits without `ABSPATH`.
  - `plugin_header_nonexistent_domain_path` (a warning): `languages/flux-importer.pot` now exists
    (`npm run makepot`).

  Annotated as false positives, each with its reason in the code:

  - `WordPress.Security.EscapeOutput.ExceptionNotEscaped` (375 in 46 files): exception messages leave as JSON (REST),
    plain text (WP-CLI, `error_log`, the plain-text run emails) or text in the React screens, never as HTML. Escaping
    them would put `&quot;` into API messages and break parity with EmDash's messages. The two places that show a
    message in HTML (the database-update notice and the post's Import box) pass it through `esc_html()`.
  - `WordPress.WP.AlternativeFunctions.file_system_operations_*` (27 in 9 files) and `rename_rename` (1): source files,
    downloads, XLSX parts and run logs can be larger than memory and are streamed in chunks; `WP_Filesystem` reads and
    writes whole files only. Every path is inside the plugin's own folders under uploads or a temporary file.
  - `WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters` (4): lookups of an entry by its
    import key, and of a reference by its slug, must see exactly the rows in the database, whatever other plugins'
    query filters add or hide.

  Warnings left, with why:

  - `PluginCheck.Security.DirectDB.UnescapedDBParameter` (41): the plugin's own tables. Table names are
    `$wpdb->prefix` plus a constant, and every value goes through `$wpdb->prepare()` before the query; the check can't
    follow a prepared statement held in a variable.
  - `Squiz.PHP.DiscouragedFunctions.Discouraged` (6, `set_time_limit()`): raised only for a step that needs it (the
    CSV log download, a fetch step, a scheduler tick, AI calls through the AI Client, uninstall under WP-CLI), always
    checked with `function_exists()`.
  - `WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound` (4): hook names built from the plugin's own
    constants (`flux_importer/...`, `flux-importer/...`).
  - `WordPress.WP.EnqueuedResourceParameters.MissingVersion` (1): an inline-only style registered with no file
    (`wp_register_style( $handle, false )`), so there is nothing to version.
  - `unexpected_markdown_file` (1): `HOOKS.md`, above.

## Security and the directory's rules

- [x] **Every REST route has a `permission_callback`.** `BaseEndpoint::registerRoute()` is the only caller of
  `register_rest_route()` and defaults it to `manage_options`, the capability the admin screens ask for too; no
  filter changes it (Task 24d). The only `__return_true` callbacks are the two routes that check their own token, so
  a crontab line or another system can call them without a WordPress login:
  - the cron endpoint `POST flux-importer/v1/cron`, which needs the `X-Flux-Cron-Token` header (`CronEndpoint`);
  - the schedule trigger `POST flux-importer/v1/schedules/trigger`, which needs a schedule's `X-Flux-Trigger-Token`
    (`TriggerEndpoint`, Task 29).

  The agent route `POST flux-importer/v1/agent/<tool>` keeps the default `manage_options` check, and the tool checks it
  again; the abilities' `permission_callback` is the same check. Since the second review, agents never touch users:
  every agent tool refuses a template that imports users, or a job of one (`users_not_for_agents`), and such templates
  and their schedules aren't listed to agents (`AgentTools`, tested through the service, the route and the abilities).
  The route is behind the Agent access switch too, off by default (403 `agent_access_off`); only WP-CLI is outside it.
  A schedule's webhook trigger never starts a schedule that imports users (`trigger_users_refused`).
- [x] **No import or rollback changes a user above the runner (second review).** A user who can manage the site or
  its users (any of `LinkResolver::REFUSED_CAPABILITIES` or a `manage_network*` capability, through a role or granted
  directly), a user whose role on the site the runner couldn't give (`get_editable_roles()`), or a super admin on a
  network, is never changed; a rollback puts a role back only with `promote_user` and a role they may give, and a blank
  role cell leaves an existing user's roles as they are (`UserPermissions`, `RecordWriter`).
- [x] **Escaping, sanitising and nonces.** `composer style:check` runs the full WordPress standard (Itineris),
  including `WordPress.Security.EscapeOutput`, `ValidatedSanitizedInput` and `NonceVerification`: no errors. Plugin
  Check's security checks: no errors (above). The only non-REST form action is "Re-import this post"
  (`admin-post.php?action=flux_importer_reimport`), which checks its nonce with `check_admin_referer()` and
  `manage_options`. Everything else goes through the REST API with its nonce.
- [x] **Prefixes.** Classes are namespaced `FluxImporter\`; the scoped libraries are `FluxImporter\Vendor\`, with the
  global function `fluximporter_vendor_trigger_deprecation`. There are no other global functions or classes.
  Constants are `FLUX_IMPORTER_*` and `FLUXIMPORTER_*`. Options are `flux_importer_*`; transients
  `flux_importer_reimport_*` and `flux_importer_retention_ran`; hooks `flux_importer/...`, `flux_importer_...` and
  `flux-importer/...`; the cron hook `flux_importer_tick`; tables `{prefix}fluximporter_*`; post and user meta
  `_flux_importer_*`; script and style handles `flux-importer-*`. One older name is only read: the version-6 migration
  reads `_flux_unique_value`, the meta key of the plugin's own pre-rewrite releases, to move it to `_flux_importer_key`.
- [x] **No remote assets, no request at activation, no telemetry.** The fonts are bundled
  (`assets/admin/fonts/`, OFL); `build/` and the CSS load nothing from another host (the only absolute URL in them is
  P19's pricing link). Activation creates the tables and schedules the tick, and makes no request
  (`Activator::activate`). The plugin calls only the services the readme's External services section lists, each only
  after an administrator sets it up.
- [x] **No `Update URI` header, and no Pro code or licence calls** in the free plugin: `grep -ri "licen[cs]e\|update uri"`
  over `src/` and `fluximporter.php` finds only the GPL header. The free plugin offers extension points
  (`flux_importer/source_providers`, `flux_importer/source_setups`) that Flux Importer Pro uses; it contains no Pro
  code.
- [x] **Upsells: only P19's line, and notices.** The one mention of Pro is the Sources tab's empty state, "FTP, FTPS,
  SFTP and SQL Server sources come with Flux Importer Pro.", linking to fluximporter.com/pricing, and it is hidden
  while a provider adds kinds. The plugin shows two admin notices, neither promotional, and both can be dismissed:
  the database-update error (`is-dismissible`; being an error that needs action, it shows again on the next screen
  until an update succeeds) and a one-time inline error in the post's Import box after a refused re-import (shown
  once, then deleted).
- [x] **`uninstall.php`** removes every `fluximporter_` table, the `flux_importer_*` options and transients, the
  scheduled `flux_importer_tick` events, the plugin's settings keys, the rollback's user-meta mark and
  `uploads/flux-importer/`; on a network it visits every site (Task 32). Checked on both fresh installs below, after
  the browser walk had filled the tables, options, events and uploads.
- [x] **Bundled libraries are GPL-compatible and keep their licence files.** The JSONata fork
  (`vendor/fluximporter/jsonata-php/LICENSE`, MIT); league/commonmark (BSD-3-Clause), league/config (BSD-3-Clause),
  nette/schema and nette/utils (BSD-3-Clause or GPL-2.0 or GPL-3.0), dflydev/dot-access-data (MIT),
  psr/event-dispatcher (MIT) and symfony/deprecation-contracts (MIT), each with its licence in `vendor-prefixed/`; the
  fonts' OFL texts in `assets/admin/fonts/`. `bin/check-zip.sh` fails if any is missing.
- [x] **The text domain is `flux-importer` everywhere.** `npm run makepot` writes 917 strings for `flux-importer`;
  the same scan with `--ignore-domain` finds the same 917, so no string uses another domain. make-pot warns about 13
  strings that carry different translator comments in different places (harmless: translators see every comment).
- [x] **Multisite (Task 32).** Task 32's multisite checks pass: network activation, a new site, a deleted site, and
  uninstall on a network. `npm run test:wp:multisite` on WordPress 7.2: OK, 22 tests, 293 assertions; the whole
  single-site suite on the network's main site: OK, 573 tests, 6,020 assertions. After the first review (user
  imports checked against the network's rules): OK, 24 tests, 322 assertions, and the whole single-site suite on the
  network's main site OK, 647 tests, 6,829 assertions. After fix round 1 (a new user must also pass the network's
  sign-up rules, `wpmu_validate_user_signup()`): OK, 25 tests, 337 assertions; the single-site suite on the network's
  main site OK, 651 tests, 6,838 assertions. After the second review (super admins never changed): OK, 26 tests, 357
  assertions; the single-site suite on the network's main site OK, 657 tests, 6,985 assertions.

## Fresh installs and the browser walk

Each run destroys the wp-env site, starts it with `WP_ENV_CORE` and `WP_ENV_PHP_VERSION`, installs the zip with
`wp plugin install <zip> --activate`, runs Plugin Check, converts Markdown through the plugin's `PortableTextHtml`,
runs the whole browser walk (`tests/e2e/run.mjs`), then deactivates and uninstalls the plugin and looks for anything
it left.

- [x] **WordPress 6.5.15, PHP 8.1** (wp-env, `WP_ENV_CORE` and `WP_ENV_PHP_VERSION`). Activation created the 8 tables
  (database version 19) and the 5-minute `flux_importer_tick`; Plugin Check 0 errors; Markdown converted
  (`<h1>Hello <em>world</em></h1>` and the list). **Browser walk: 39 of 39 steps passed.** Without credentials,
  `agent/list_templates`, `cron`, `schedules/trigger` and `templates` all answer 401. Uninstall left 0 tables, 0
  options or transients, 0 tick events, 0 rollback marks and no `uploads/flux-importer/`.
- [x] **WordPress 7.2, PHP 8.3.** wp-env couldn't build its PHP 8.3 image on this machine (package downloads stall
  inside Docker builds), so this site ran on the official `wordpress:php8.3` and `wordpress:cli-php8.3` images with
  MariaDB, WordPress 7.2's files and the same mu-plugins, `WP_ENVIRONMENT_TYPE` `local`. Same checks as above:
  WordPress 7.2 and PHP 8.3.37 for both the site and WP-CLI; activation created the 8 tables and the tick; Plugin
  Check 0 errors; Markdown converted. **Browser walk: 39 of 39 steps passed.** The same four routes answer 401
  without credentials, and uninstall left nothing (0 tables, options, transients, tick events or rollback marks, no
  `uploads/flux-importer/`).

The walk ran on the zip built from this branch; on 7.2 it first failed 3 steps on walk-side selectors (7.2's
featured-image control and tab text), fixed in `tests/e2e/run.mjs`, and on 6.5 it first found a real block-layout bug
(an invalid media-text block), fixed in `PlaceholderFiller`. The 6.5 run above is the walk before the 7.2 selector
changes, which only add 7.2's selectors.

## wordpress.org assets

`.wordpress-org/` holds what goes in the plugin's SVN `assets/` folder (next to `trunk/`, never inside it), in the sizes
wordpress.org's [plugin assets page](https://developer.wordpress.org/plugins/wordpress-org/plugin-assets/) names:

- `icon-128x128.png`, `icon-256x256.png` and `icon.svg`: the fluximporter mark (`Logo.astro` on fluximporter.com);
- `banner-772x250.png` and `banner-1544x500.png`: the site's dark dot-grid hero with the mark, the wordmark and
  "Import CSV, JSON, XML and Excel into WordPress." in Space Grotesk (`flux.css` colours, the bundled OFL font);
- `screenshot-1.png` to `screenshot-6.png`, in the order of readme.txt's Screenshots captions: the Jobs tab, the
  wizard's Map step, a dry run's Preview, the Schedules tab, the rollback dialog and Settings > Advanced with Agent
  access on. They were taken on WordPress 7.2 with PHP 8.3, on a site with demo content (a furniture shop's product
  catalog of 24 products through the wizard, its December update through WP-CLI, 8 team members as users, a supplier
  feed on a nightly schedule), with none of the walk's mu-plugins.

## Known and accepted

- **Settings `queue.redis_host`, `queue.redis_port` and `queue.redis_password`** (and the `FLUXIMPORTER_REDIS_*`
  constants) are kept for clean-up only. Nothing queues imports in Redis, so Settings no longer offers them (Task 24
  fix round 1), but Reset and uninstall still remove a password an earlier build saved. Remove them in a later release.
- **Setting `general.chunk_size`** is kept for clean-up only, the same way (Task 24d). A job's steps are bounded by
  time (`StepBudget`), so nothing read it; Settings > General no longer offers it. Remove it with the Redis keys.
- **The edit lock is read, not held** (Task 24d). An import checks `wp_check_post_lock()` on its plan before any
  download and again on the plan it writes, then writes at once. Someone who opens the post in the moments between
  that last check and `wp_update_post()` isn't seen; WordPress has no lock the import could take. An image downloaded
  for a record that is then `locked` stays in the Media Library, and the next run reuses it instead of downloading it
  again.

- The **"How imports work"** link of the Jobs empty state (Task 14) waits for the WordPress docs on fluximporter.com.
- **`SiteLocked`** (Task 14) is built and tested but not wired: the WordPress plugin has no site-lock route.
- **A WordPress upgrade from 7.1 or earlier to 7.2** changes how kses writes HTML (attribute order, `&#39;`), so the
  first import after the upgrade can update entries whose HTML has more than one attribute on a tag, once.
