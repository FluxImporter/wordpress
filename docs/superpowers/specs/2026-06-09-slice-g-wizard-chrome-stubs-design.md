# Slice G — Wizard Chrome + 5 Step Stubs — Design

**Date:** 2026-06-09
**Branch:** `slice-g-wizard-chrome-stubs` (based on `main`; Slice F is open as PR #8 and must merge first since this slice extends `MenuRegistrar` and `AssetEnqueuer`, and adds a third webpack entry to the toolchain Slice F established).
**Source of truth:** `RECREATE_PROMPT.md` §14 (Admin UI — React, Wizard subsection). This doc only covers the wizard chrome + step stubs slice; the wizard's actual step bodies (source config, filters, destination, mapping), edit mode, and AI Copilot land in later slices.

## Scope

Stand up the `flux-importer-create` admin page with the full wizard chrome — `StepIndicator`, `StepNavigation`, central `useCreateImport` hook, header with an editable importer name + status — and 5 step components that render as "Coming soon" cards. The Save-as-Draft button creates an importer via the existing `POST importers` endpoint with `status='draft'`, and the MainPage list (Slice F) picks it up immediately. Save-and-Run is rendered as a disabled button with a tooltip ("Complete all steps to publish") because the step bodies aren't filled in yet.

After this slice the user can: click "Create new importer" on MainPage → see the wizard chrome with 5 empty steps → navigate Prev/Next freely (no step-level validation yet) → edit the importer name and description → click Save-as-Draft → land back on MainPage with the new draft importer in the list.

**New files (`src/`):**

- `src/Admin/CreateImportPageController.php` — the `add_submenu_page` render callback for `flux-importer-create`; echoes the React mount + no-JS fallback. Same shape as `MainPageController`.

**New PHP tests (`tests/Unit/Admin/`):**

- `CreateImportPageControllerTest.php` — render output asserts the mount div + `flux-importer-app` wrapper + `<noscript>` fallback.

**Modified (`src/`):**

- `src/Admin/MenuRegistrar.php` — constructor takes BOTH `MainPageController` and `CreateImportPageController`. `register()` now calls `add_menu_page` for the top-level (unchanged) AND `add_submenu_page('flux-importer', __('Create Import', 'flux-importer'), ..., 'manage_options', 'flux-importer-create', [$createController, 'render'])` for the wizard submenu.
- `src/Admin/AssetEnqueuer.php` — the screen check generalizes from a single `SCREEN_ID` constant to a `SCREENS` map: `'toplevel_page_flux-importer' => 'main', 'flux-importer_page_flux-importer-create' => 'create-import'`. The right entry-name (main or create-import) is looked up per call. Shared bundle still loads on both. The localize call still uses the `flux-importer-main` handle name on the main screen and a new `flux-importer-create-import` handle on the create screen, both with the same `fluxImporterMain` JS global (same `{restUrl, restNonce, isDev}` payload).
- `src/Plugin.php` — bind `CreateImportPageController` in `registerCoreServices()`; pass it as a second constructor arg to the `MenuRegistrar` factory.

**New JS / build artifacts:**

- `webpack.config.js` — add a third entry: `'create-import': path.resolve(__dirname, 'assets/admin/js/create-import/index.js')`.
- `assets/admin/css/create-import.css` — Tailwind input (same body as `main.css`/`shared.css`).
- `assets/admin/js/create-import/index.js` — entry; mounts `<CreateImportPage />` inside `<div className="flux-importer-app">`. Imports `'../../css/create-import.css'`.
- `assets/admin/js/create-import/CreateImportPage.jsx` — top-level component; composes header + layout + nav.
- `assets/admin/js/create-import/hooks/useCreateImport.js` — central wizard state hook (description below).
- `assets/admin/js/create-import/components/PageHeader.jsx` — editable name input (controlled), status chip ("Draft"), Save-as-Draft button (enabled when name is non-empty), Save-and-Run button (always disabled in this slice with a `title` tooltip).
- `assets/admin/js/create-import/components/WizardLayout.jsx` — two-column shell. Left column: `<StepIndicator />`. Right column: the current step's component.
- `assets/admin/js/create-import/components/StepIndicator.jsx` — 5-step left rail with current/completed/upcoming visual states; clicking a step calls `onGoToStep(n)`.
- `assets/admin/js/create-import/components/StepNavigation.jsx` — bottom bar with Previous/Next buttons. Previous disabled on step 0. Next disabled on step 4 (last step).
- `assets/admin/js/create-import/steps/ChooseSourceStep.jsx` — placeholder card: title "Choose data source" + body "Coming soon — pick where your records live".
- `assets/admin/js/create-import/steps/ConfigureSourceStep.jsx` — placeholder.
- `assets/admin/js/create-import/steps/FiltersStep.jsx` — placeholder.
- `assets/admin/js/create-import/steps/DestinationStep.jsx` — placeholder.
- `assets/admin/js/create-import/steps/MappingStep.jsx` — placeholder.

**New Jest tests:**

- `assets/admin/js/__tests__/useCreateImport.test.js` — initial state, setName updates, goToStep, saveAsDraft success + failure (mocks `restClient`).
- `assets/admin/js/__tests__/StepIndicator.test.jsx` — renders 5 steps, marks current/completed, click triggers `onGoToStep`.
- `assets/admin/js/__tests__/StepNavigation.test.jsx` — Previous disabled on step 0, Next disabled on step 4.
- `assets/admin/js/__tests__/CreateImportPage.test.jsx` — renders header + indicator + current step body + nav; clicking Next advances; Save-as-Draft triggers the POST + redirect (mocks `window.location`).
- (No separate `PageHeader.test.jsx` for the wizard header — its behavior is exercised through `CreateImportPage.test.jsx`. If the header grows, factor out then.)

**Modified PHP tests:**

- `tests/Unit/Admin/MenuRegistrarTest.php` — extended to assert the new `add_submenu_page` call with parent `flux-importer`, slug `flux-importer-create`.
- `tests/Unit/Admin/AssetEnqueuerTest.php` — extended to assert the create-import screen loads the create-import + shared bundles AND the main screen still loads only main + shared (no cross-bleed).

**Config / hygiene:**

- No new ESLint or Stylelint changes — the configs from Slice F cover the new directory.

## Decisions (not in `RECREATE_PROMPT.md`)

### Submenu, not hidden page

§14 lists `flux-importer-create` as a top-level menu slug, but for a wizard reached via a CTA from MainPage, surfacing it as a top-level menu duplicates discovery (the CTA already exists). We register it as a **submenu under Flux Importer** so the admin sidebar shows: Flux Importer → (All Importers, Create Import). The MainPage CTA remains the primary entry point; the submenu is a secondary affordance. Hidden-only would be cleaner but loses the secondary affordance for users who navigate via the sidebar.

### `useCreateImport` shape: in-memory only, no localStorage

The hook's state lives entirely in React. Refreshing the page loses progress. We do NOT serialize to localStorage in this slice — it adds a contract (versioning, migration when the schema evolves, "stale data" detection) that doesn't justify itself for a wizard that takes ~2 minutes to fill in. Future slice may revisit if user testing shows the loss is painful.

### Save-and-Run: disabled stub, not removed

Rendering Save-and-Run as a visibly disabled button (with `title="Complete all steps before publishing"`) telegraphs the eventual capability and keeps the chrome layout stable across slices. Removing it would force a layout shift when later slices re-introduce it.

### AI Copilot panel: completely omitted

§14 describes a right-rail `AIChatPanel` toggled open. We don't even ship the toggle in this slice — adding a disabled toggle button promises a feature that's still a slice or two away. The AI Copilot slice will add the toggle + panel together when there's actually a backend to talk to.

### Redirect via `window.location.href`, not in-app routing

On successful Save-as-Draft we navigate to `admin.php?page=flux-importer` via `window.location.href`. A full page reload is simpler than introducing a router for this slice. The MainPage will read a future `?created=<id>` query param to fire a "Importer created" snackbar — but that snackbar wiring is deferred to a follow-up; this slice just lands on MainPage and the new draft shows in the list.

### Save-as-Draft default `entity_type`

Slice E's migration defaults `entity_type` to `'post'`. The wizard's Save-as-Draft passes `entity_type: 'post'` explicitly to make the intent clear and to keep the REST contract stable if a future migration ever changes the default.

### Validator behavior on draft save

Slice B2's `ImporterValidator` distinguishes `validateForSave` from `validateForPublish`. Draft saves only need a name (and entity_type defaults). The wizard's Save-as-Draft is well-defined for ANY combination of step state — even an entirely-blank importer creates a row with just `name`. Save-and-Run later WILL require a fully-validated record before publishing, but that's a later slice's concern.

### Step navigation: free vs forward-only

Stub steps have no validation, so the user can jump to any step by clicking the indicator OR pressing Next/Previous. In later slices, the indicator may grey out "future" steps until earlier ones validate — but in stub mode we keep navigation free so the wizard chrome can be exercised in tests.

### Asset.php deps across three entries

`@wordpress/scripts`' `DependencyExtractionWebpackPlugin` emits a separate `*.asset.php` per entry. The shared bundle's deps are a subset of both main and create-import deps. Verify at build time that `build/create-import.asset.php` includes at minimum `wp-element`, `wp-i18n`, `wp-api-fetch`, and that `wp-data` + `wp-notices` only appear in entries that actually need them.

### `wp_localize_script` handle naming

Slice F's `AssetEnqueuer` localizes `fluxImporterMain` onto the `flux-importer-main` script handle. For this slice, we localize the SAME `fluxImporterMain` global onto the `flux-importer-create-import` handle when the wizard loads. Same payload (`{restUrl, restNonce, isDev}`). The JS code reads `window.fluxImporterMain` regardless of which page it's on, so the localize-twice pattern keeps both pages independent without sharing a localize call.

## Acceptance

- After Slice F + G merged, the WP admin sidebar shows **Flux Importer** with submenu items **All Importers** + **Create Import**.
- Clicking "Create Import" loads `admin.php?page=flux-importer-create`; React renders the wizard chrome with step 1 highlighted in the indicator.
- The 5 step bodies render in order: Choose data source → Configure source → Filters → Set destination → Map fields. All are "Coming soon" cards.
- Navigation: Previous (step 0 disabled), Next (step 4 disabled), and clicking a step indicator entry navigates there. State is preserved across step changes (name + description + currentStep).
- Editing the name input updates the header; description input updates state.
- Clicking Save-as-Draft (enabled when name non-empty) POSTs to `importers`, navigates back to MainPage, and the new draft importer appears in the list with `status='draft'`.
- Save-and-Run is visibly disabled with a tooltip explaining why.
- All Tailwind utilities apply only inside `.flux-importer-app`.
- Asset bundle does NOT load on unrelated admin pages.
- All gates green: `composer test`, `composer phpstan`, `composer style:check`, `npm test`, `npm run lint:js`, `npm run lint:css`, `npm run build`.
- `build/create-import.asset.php` lists at minimum `wp-element`, `wp-i18n`, `wp-api-fetch`.

## Out of Scope (explicit)

- Step body content for all 5 steps — they're "Coming soon" placeholders only.
- Step-level validation. Next/Previous and indicator clicks navigate freely.
- Save-and-Run logic. Button exists but is disabled.
- AI Copilot chat panel + the two AI-affordance buttons (`detect-setup` on steps 1/2, `suggest-mappings` on step 5).
- Edit mode (`flux-importer-edit` hidden submenu + state hydration via `importerRecordToWizardState`).
- `?created=<id>` snackbar on MainPage after wizard redirect.
- `useCreateImport` localStorage persistence — state is in-memory; refresh loses progress.
- Unsaved-changes warning on browser navigation.
- Content template editor (Gutenberg + WYSIWYG variants).
- `JsonEditor` raw-mapping textarea.
- `MappingPreview` computed-record output.

## Risks / Open Questions

- **MenuRegistrar test refactor.** Slice F's `MenuRegistrarTest.php` asserts a single `add_menu_page` call. This slice adds an `add_submenu_page` call. Two clean paths: (a) split the existing test into "test_registers_top_level_menu" + "test_registers_create_import_submenu", or (b) extend the existing `test_register_invokes_add_menu_page_with_expected_args` to also assert the submenu call inline. Recommend (a) — separate tests are easier to read and maintain. Plan in writing-plans should specify.
- **AssetEnqueuer screen-list refactor.** The single `SCREEN_ID` constant becomes a `SCREENS` map. Existing tests assert specific behavior on `toplevel_page_flux-importer`; they need to keep passing while a new test class file (or new test method) exercises the create-import screen. Plan should detail the refactor.
- **Localize redundancy.** Localizing the same `fluxImporterMain` global on two different handles means a user navigating from MainPage → Create Import re-receives the same payload. Harmless but the per-screen handle naming becomes meaningful — `AssetEnqueuer::enqueue` will need to derive the localize handle from the current entry name.
- **Build-time entry collision.** Three entries (`shared`, `main`, `create-import`) all bundle through the same webpack config. If a future entry name collides with a wp-scripts default (e.g., `index`), the override needs care. Not relevant in this slice but worth documenting.
- **PageHeader name input + status chip layout.** §14 says "Header shows import name (editable) + status". The status starts as `draft`. After Save-as-Draft the page redirects away, so the status chip only ever shows "Draft" in this slice — it's effectively decorative. Later slices may show "Publishing…" or "Published" inline if we add in-app navigation.
- **Indicator click navigation when state is empty.** Clicking step 5 with name=' ' should work fine (no validation). Tests assert this is allowed; future slices with validation will gate it.
- **Wizard layout on narrow viewports.** WP admin is typically wide enough, but at narrow widths the two-column layout could collapse. Slice G assumes desktop-only (no mobile responsiveness); the chrome uses Tailwind's `lg:` breakpoint sparingly. Not a launch concern.
