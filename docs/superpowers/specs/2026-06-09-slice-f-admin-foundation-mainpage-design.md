# Slice F — Admin Frontend Foundation + MainPage — Design

**Date:** 2026-06-09
**Branch:** `slice-f-admin-foundation-mainpage` (based on `main`, which includes A + B1 + B2 + C + D + E)
**Source of truth:** `RECREATE_PROMPT.md` §14 (Admin UI — React). This doc covers only the foundation slice and the MainPage; later slices implement the wizard (`flux-importer-create`/`-edit`), run page (`flux-importer-run`), and settings page (`flux-importer-settings`).

## Scope

Stand up the JavaScript build chain and ship the MainPage list view as the first usable WP admin surface. After this slice the user can: open Flux Importer in WP admin, see their importers as a list, delete any of them. Create/Edit/Run buttons exist as anchor stubs whose target pages 404 until later slices register them.

The admin menu in this slice has **one** entry — `flux-importer`. The other four slugs from §14 land with their respective slices (wizard / run / settings) so the menu never points to an unbuilt page.

**New files (`src/`):**

- `src/Admin/MenuRegistrar.php` — `admin_menu` hook callback; registers `flux-importer` via `add_menu_page` (icon `dashicons-download`, capability `manage_options`, position `25`)
- `src/Admin/AssetEnqueuer.php` — `admin_enqueue_scripts` hook callback; reads `build/main.asset.php` + `build/shared.asset.php` for deps/version, enqueues main/shared JS + main/shared CSS only on the `toplevel_page_flux-importer` screen, calls `wp_localize_script` to expose `fluxImporterMain = { restUrl, restNonce, isDev }`
- `src/Admin/MainPageController.php` — the `add_menu_page` render callback; echoes `<div id="flux-importer-main"></div>` (plus a no-JS fallback message)

**New PHP tests (`tests/Unit/Admin/`):**

- `MenuRegistrarTest.php` — asserts `add_menu_page` invoked with the expected slug/icon/capability via `$GLOBALS['wp_test_calls']`
- `AssetEnqueuerTest.php` — asserts script + style enqueue calls + localized data shape; asserts no-op on unrelated admin screens

**Modified (`src/`):**

- `src/Plugin.php` — construct `MenuRegistrar`, `AssetEnqueuer`, `MainPageController` via the container, wire `MenuRegistrar->register()` to `admin_menu` and `AssetEnqueuer->enqueue($hook)` to `admin_enqueue_scripts`

**New JS / build artifacts (project root + `assets/`):**

- `package.json`, `package-lock.json` (pins `@wordpress/scripts`, `tailwindcss`, `postcss`, `autoprefixer`, plus implicit dev deps from `@wordpress/scripts`)
- `webpack.config.js` — extends `@wordpress/scripts/config/webpack.config.js`; defines multi-entry (`main`, `shared`); injects `postcss-loader` into the CSS chain so Tailwind can run
- `postcss.config.js` — Tailwind + Autoprefixer
- `tailwind.config.js` — `content: ['./assets/admin/**/*.{js,jsx}']`, `important: '.flux-importer-app'` (so Tailwind utilities don't bleed into WP admin chrome and WP admin's own styles don't break the app body)
- `assets/admin/css/main.css` — Tailwind input (`@tailwind base; @tailwind components; @tailwind utilities;`)
- `assets/admin/css/shared.css` — shared Tailwind input (currently identical body; placeholder for future shared component styles)
- `assets/admin/js/shared/restClient.js` — wrapper over `apiFetch` reading `fluxImporterMain.restUrl`/`restNonce`; throws normalized `{code, message, status}` errors on non-2xx
- `assets/admin/js/shared/useImporters.js` — React hook; `GET fluximporter/importers`; exposes `{importers, isLoading, error, refetch, deleteImporter(id)}`; optimistic delete with rollback on failure
- `assets/admin/js/shared/formatters.js` — pretty labels for `entity_type` / `source_type`, status → Tailwind color class mapping per §14 UI rules
- `assets/admin/js/main/index.js` — entry; reads `#flux-importer-main` and `createRoot(...).render(<MainPage />)` inside `<div className="flux-importer-app">…</div>`
- `assets/admin/js/main/MainPage.jsx` — top-level component; composes header + list + delete dialog + notices area
- `assets/admin/js/main/components/PageHeader.jsx` — title + "Create new" button → `admin.php?page=flux-importer-create` (stub link)
- `assets/admin/js/main/components/ImporterList.jsx` — branches between EmptyState / ImporterTable / loading skeleton / error state
- `assets/admin/js/main/components/ImporterTable.jsx` — renders the table chrome
- `assets/admin/js/main/components/ImporterRow.jsx` — one row: name + description, chips for source_type / entity_type / status, action buttons (Run stub link, Edit stub link, Delete trigger)
- `assets/admin/js/main/components/EmptyState.jsx` — zero-importers CTA
- `assets/admin/js/main/components/DeleteConfirmDialog.jsx` — confirmation modal, name confirmation
- `assets/admin/js/__tests__/restClient.test.js`
- `assets/admin/js/__tests__/useImporters.test.js`
- `assets/admin/js/__tests__/ImporterRow.test.jsx`
- `assets/admin/js/__tests__/EmptyState.test.jsx`

**Config / hygiene:**

- `.eslintrc.js` — extends `plugin:@wordpress/eslint-plugin/recommended`
- `.stylelintrc.json` — extends `@wordpress/stylelint-config`
- `.gitignore` — add `build/`, `node_modules/`
- `phpcs.xml` — extend coverage to `src/Admin/` (no exclusion)
- `phpstan.neon` — pick up `src/Admin/` (already covered by `src/` glob, sanity-check)

## Decisions (not in `RECREATE_PROMPT.md`)

### Build toolchain: `@wordpress/scripts`

The official WP-maintained webpack preset. Handles JSX, Sass, hot-reload, externals (React from `window.wp.element`), and the `*.asset.php` dependency-extraction that lets PHP enqueue with correct `@wordpress/*` deps without us hand-maintaining a dependency list. Tailwind is bolted on via PostCSS — `@wordpress/scripts` accepts a custom `postcss.config.js` and runs it.

Trade-off: `@wordpress/scripts` has opinions about file layout (entries default to `src/index.js`). We override via a thin `webpack.config.js` that extends the preset and sets `entry: { main: '...', shared: '...' }`.

### Tailwind scoping: `important: '.flux-importer-app'`

WP admin loads `wp-admin.css` with aggressive defaults (link colors, `box-sizing`, button resets). Tailwind's `@tailwind base` (preflight) collides with these in both directions. Scoping Tailwind by `important: '.flux-importer-app'` makes every utility class win specificity-wise inside `.flux-importer-app`, and leaves the rest of WP admin untouched. We wrap the React root in `<div className="flux-importer-app">`.

### One menu slug this slice

`flux-importer` registers in F. The other four (`flux-importer-create`, `flux-importer-edit`, `flux-importer-run`, `flux-importer-settings`) register in their respective slices. This avoids menu items that lead to "page not found" while keeping each slice's diff focused.

Edit / Run buttons on MainPage rows still render as anchor links to `admin.php?page=flux-importer-create&importer_id=...` etc. — they 404 until the wizard / run slices land. This is acceptable because: (a) users won't click them from the menu (the menu doesn't surface those slugs yet); (b) the row buttons telegraph that more is coming without us shipping disabled UI.

### REST client: `apiFetch` wrapper, not a fresh `fetch` abstraction

`@wordpress/api-fetch` already handles nonce middleware, base URL configuration, and 401 redirect-to-login. The `restClient.js` wrapper exists only to (a) ensure `fluxImporterMain.restNonce` is the nonce used, (b) prepend `/wp/v2/fluximporter/`, and (c) normalize error shape to `{code, message, status}` so React components don't branch on `apiFetch`'s native error variants.

### JS tests: Jest preconfigured by `@wordpress/scripts`

`@wordpress/scripts test-unit-js` runs Jest with babel + jsdom preconfigured. Tests live under `assets/admin/js/__tests__/`. We don't introduce Vitest or a parallel test runner; the @wordpress/scripts overhead is already paid.

### Asset enqueue: only on our screen, never globally

`AssetEnqueuer::enqueue($hook)` returns early unless `$hook === 'toplevel_page_flux-importer'`. WP admin enqueues run on every admin pageload; loading our bundle on every screen would cost ~150KB per pageview for users who never visit our plugin.

### Tooling pin policy

Pin `@wordpress/scripts` to a specific minor (e.g. `^27.0.0`). Trust `package-lock.json` for transitive dep stability. No Dependabot config this slice — manual upgrades.

### Localization payload

`wp_localize_script('flux-importer-main', 'fluxImporterMain', [...])` with exactly:
- `restUrl` — `rest_url('wp/v2/fluximporter/')`
- `restNonce` — `wp_create_nonce('wp_rest')`
- `isDev` — `defined('WP_DEBUG') && WP_DEBUG`

No user data, no settings, no importer count baked in — those are REST roundtrips. Keeps the localized payload tiny and avoids stale data after long-lived admin sessions.

### Hidden `flux-importer-edit` submenu — deferred

§14 lists `flux-importer-edit` as a hidden submenu. Hidden submenus in WP are usually registered via `add_submenu_page(null, ...)`. We defer this to the wizard slice, since the wizard is what consumes the `?importer_id=` param.

## Acceptance

- `npm install && npm run build` produces `build/main.js`, `build/main.css`, `build/main.asset.php`, `build/shared.js`, `build/shared.css`, `build/shared.asset.php`
- `npm run start` watches for changes and rebuilds incrementally
- After plugin activation, **Flux Importer** appears in the WP admin sidebar with the `dashicons-download` icon
- Clicking it navigates to MainPage; the list renders all importers from `GET wp/v2/fluximporter/importers`
- Deleting a row removes it from the list with a success snackbar; failure restores the row with an error snackbar
- The EmptyState renders when zero importers exist, with a "Create new importer" CTA
- All user-facing strings are wrapped in `__('…', 'flux-importer')`
- No `console.*` in built JS
- Tailwind utilities only apply inside `.flux-importer-app` — verified by loading MainPage and confirming WP admin chrome (sidebar, top bar) is visually unchanged
- PHP gates: `composer test`, `composer phpstan`, `composer style:check` all green
- JS gates: `npm run lint:js`, `npm run lint:css`, `npm test` all green
- The asset bundle does NOT load on unrelated admin pages (verified by `AssetEnqueuerTest::test_returns_early_on_other_screens`)

## Out of Scope (explicit)

- All other admin pages: `flux-importer-create`, `flux-importer-edit`, `flux-importer-run`, `flux-importer-settings`
- The wizard, the run page, the settings page, the AI Copilot chat panel
- Search, filter, sort on the importer list — single flat list this slice
- Pagination on the importer list — assume small N; revisit when a real-world tester reports >100 importers
- Bulk actions / checkbox column
- A log viewer or last-run indicator on rows. Surfacing "when did this last run" needs either a new REST endpoint (`GET importers/{id}/latest-log` or `?include=last_run`) or N+1 client-side lookups, neither of which fits this slice's scope. Deferred to the run-page or log-viewer slice.
- User preferences (saved sort order, view density, etc.)
- HMR / dev-server beyond `npm run start`'s incremental rebuild
- Localized error messages with retry hints — failure snackbars carry the REST error `message` as-is

## Risks / Open Questions

- **Tailwind preflight + WP admin collision.** Mitigated by `important: '.flux-importer-app'` plus the React root wrapper. If preflight still causes regressions we can disable `corePlugins.preflight` and re-enable only the resets we want. Verify visually on first build.
- **`*.asset.php` deps when WP core is older than the bundled `@wordpress/element` version.** `@wordpress/scripts` writes the deps it sees; if a user's WP doesn't ship a matching version, the asset still loads (WP doesn't gate on version match). Low risk on a 6.4+ floor.
- **REST nonce expiry on long admin sessions.** `wp_create_nonce('wp_rest')` is fixed at page-render time. After a few hours, deletes start failing 403. Documented; revisit in a later UX-polish slice via `heartbeat` API nonce refresh.
- **MainPage list payload size.** `GET importers` returns full importer rows including `field_mapping` JSON. For users with 50+ importers this is wasteful when the list only needs `id, name, status, source_type, entity_type, created_at`. Acceptable for now; if it bites we can either add a `?fields=` filter on the endpoint or build a `list_summary` shape. Out of scope this slice.
- **`@wordpress/scripts` upgrade churn.** Pinning to `^27.0.0` lets minors land freely (which is the @wordpress/scripts release pattern). Major upgrades will need code review of preset config breakage. Acceptable trade-off.
- **JSX file extension and ESLint.** `.jsx` files are conventional but some teams use `.js` everywhere. We adopt `.jsx` for files that contain JSX so `import()` extension hints and ESLint react rules apply unambiguously. ESLint preset accepts both.
