# Admin design pass: the screens match the Flux Importer site

**Status:** approved (WordPress track, Task 23b; owner, 2026-12-08: "wp plugin screens first, we need to match like
marketing site for wp plugin")
**Date:** 2026-12-08
**Branch:** `admin-design-pass`
**Depends on:** Task 21b (source kinds, the Sources table, the wizard's Saved tab); `main` at `e66bcf7`
**Spec authority:** the WordPress track plan's Task 23b; the site repo `FluxImporter/fluximporter-site`
(`src/styles/flux.css`, `src/styles/site.css`, `src/components/**`) and www.fluximporter.com for the look; the design
handoff `admin/*.dc.html` in the emdash repo for the layout, which stays.

## 1. What this is

Every Flux Importer screen in wp-admin now looks like the same product as www.fluximporter.com: the site's colours,
type, buttons, pills, cards, tables and notices, on the layout the handoff set. It is a baseline the owner will refine
later, and the wordpress.org screenshots (Task 24) are taken from it.

Nothing behaves differently. No wording, flow, route or data changes. The only markup changes are the brand header,
the `.flux-admin` root, a body card around each screen's content, and a status pill around the outcome word on the post
screens (the words are the same).

## 2. The five calls

The controller made these calls; the owner may correct them.

1. **Light content, branded header.** The content uses the site's light tokens. Each page opens with a compact header
   band in the site's navy, holding the mark and wordmark, the page title and the primary action. The WordPress
   menu and admin bar stay native. A fully dark page inside a light admin looks broken, and light content keeps
   tables and forms readable.
2. **Scoped.** Every rule sits under one root class, `.flux-admin`, with the site's `--fx-*` custom properties declared
   on it. The root is the page's `.wrap`, plus the dialogs and menus that WordPress renders outside the page (their
   `className` / `popoverProps` carry it). wp-admin, other plugins' screens and the post editor don't change. Notices
   that core moves under the header keep their own look. The post screens get only a status pill and the record key's
   code style, inside the import box and the Last import column.
3. **Bundled fonts, never a CDN.** Space Grotesk (headings), Inter (body) and JetBrains Mono (code), each a variable
   woff2 in its Latin and Latin Extended subsets, under the SIL Open Font License 1.1 (`assets/admin/fonts/OFL-*.txt`).
   The browser downloads a subset only when a page uses its characters. Other scripts fall back to the system stack.
4. **Built on `@wordpress/components`.** No component is forked. The theme restyles them through the scoped tokens
   and core's own custom properties (`--wp-admin-theme-color`, `--wp-components-color-accent`). The keyboard focus
   ring is 2 px of the accent line, `#b38600`. Every text colour passes WCAG AA on its background, and control edges pass
   3:1 (section 6).
5. **Admin colour schemes and RTL.** The theme sets the components' accent itself, so the pages look the same under
   every scheme (checked under Default, `fresh`, and Modern, the default from WordPress 7.0). The CSS uses logical
   properties, so RTL needs no second stylesheet.

## 3. Token map

From `flux.css`. The light set is the content's; the dark set's navy and text colours are the header's.

| Site token | Value | Admin use |
| --- | --- | --- |
| `--fx-bg` (light) | `#ffffff` | the body card, tables, inputs, pills' fill |
| `--fx-bg-1` (light) | `#f2f5f7` | table headers, cards and fieldsets (Options, Details, Run), empty states, the dry runs line, tiles |
| `--fx-bg-2` (light) | `#e7edf1` | tab counts, quiet pills (cancelled, rolled back, field badges), skeletons, the disabled primary button |
| `--fx-line` (light) | `#d5dde3` | card, table and row lines, the tab strip's line |
| `--fx-line-strong` (light) | `#9fb0bd` | secondary buttons' outline, the empty state's dashed edge |
| `--fx-text` (light) | `#0f2233` | text, headings, links (with the accent underline) |
| `--fx-text-2` (light) | `#3a4c5c` | table cells, summaries, tabs |
| `--fx-text-3` (light) | `#55667a` | help, descriptions, muted notes; form control borders (3:1, WCAG 1.4.11) |
| `--fx-accent` | `#ffd23f` | primary buttons, the current step, the current tab's count, the empty-state icon tile, link hover |
| `--fx-accent-ink` | `#0f2233` | text on the accent |
| `--fx-accent-line` (light) | `#b38600` | focus ring, current tab line, link underline, focused input edge, progress bars |
| `--sl-color-accent-high` (dark) | `#ffe58a` | primary button hover (`--fx-accent-high`) |
| `--fx-success` (light) | `#146c3f` | completed and created pills, done steps |
| `--fx-warning` (light) | `#b45309` | paused and locked pills, warning notices, the rollback's kept tile |
| `--fx-danger` (light) | `#c62828` | failed pills, errors, destructive buttons |
| `--fx-info` (light) | `#0a5c6b` | running pills, info notices |
| `--fx-bg-1` (dark) | `#0f2233` | the header band (`--fx-navy`) |
| `--fx-line-strong` (dark) | `#3a5a76` | the header's divider and quiet action (`--fx-navy-line`) |
| `--fx-text` / `--fx-text-2` (dark) | `#f4f7f9` / `#c9d5de` | the header's title and wordmark |
| aside colours, light (`site.css`) | note, caution, danger | notices: `#f2f5f7`/`#9fb0bd`, `#fff3e8`/`#e8a065`, `#fdeeee`/`#e59a9a` |
| `--fx-font-display` / `-body` / `-mono` | Space Grotesk / Inter / JetBrains Mono | headings and the header; everything else; code, source addresses, tab counts |
| `--fx-radius-md` / `-lg` / `-pill` | 12 / 16 / 999 px | cards, tables, notices / the body card, dialogs / pills, steps |

The components' accent (`--wp-admin-theme-color` and `--wp-components-color-accent`) is the navy, so checked boxes,
switches and spinners read as the brand under every admin colour scheme.

## 4. Component map

| Site pattern | Admin component |
| --- | --- |
| Header (`Header.astro`, `Logo.astro`) | `.flux-admin__header`: the mark (the logo's SVG as a background), the wordmark, a divider, the `h1`, the actions. React: `shared/BrandHeader.jsx`; PHP: `FluxImporter\Admin\BrandHeader::html()` (Settings, and Pro) |
| `.mk-btn.primary` | `Button variant="primary"`, and the header's `a.page-title-action` (New import) |
| `.mk-btn.secondary` | `Button variant="secondary"`, `.button` |
| `.mk-link` | links in the body and dialogs, `Button variant="link"` |
| `.ctl` (FlowDemo's quiet control) | the header's Cancel / See all imports (`.page-title-action.is-quiet`) |
| Header nav, current page | `TabPanel` tabs: the accent line under the current tab; counts as mono pills |
| `.mk-card` | `.flux-admin__body`; fieldsets (Options, How to read it, Pages, re-map), Details, the Run card, `Card`, `Panel` (Settings) |
| Tables (`.mk-table-wrap`, `.fx-table`) | `wp-list-table`: one rounded edge, the header row on `--fx-bg-1`, lines between rows, no stripes |
| `StatusBadge` | `.flux-imports-badge` (job and schedule states), `.flux-admin-pill`, the post screens' `.flux-importer-status` |
| `.soon-badge` | the Map step's field badges (`.flux-wizard-badge`), tab counts |
| FlowDemo's step pills | the wizard's step bar: done in green, the current one yellow |
| Asides (note, caution, danger) | `.notice` inside the body and dialogs, `Notice` |
| `.fx-checks` / tiles | the plan's and the rollback's count tiles |
| Inline code | `code` (record keys, mappings), source addresses |
| Dialog frame (FlowDemo `.frame`) | `Modal`: 16 px corners, the site's soft shadow, the title in Space Grotesk |

## 5. Screens

Every screen, at 1280 and 782 px. The screenshots stay out of the repository:

- the full before and after sets (Fresh, Modern and RTL; WordPress 7.1.5 and 6.5; Pro) are in the emdash repo's
  `.superpowers/sdd/2026-11-30-wordpress-track/task-23b-shots/` (local, not committed), with the polish follow-up's in
  its `polish/` folder;
- the key before/after pairs are in pull request #99 and in the secret gist
  https://gist.github.com/danlapteacru/156f2b83a466caafdec938ada76777e8.

The screens:

- Imports home: Jobs, Templates, Sources, Schedules; each empty; loading; failed to load; forbidden (403).
- Jobs: the dry runs line, a dry run's plan, the rollback dialog.
- Templates: the row menu, Import a template.
- Sources: Add a source (URL), a connector kind's form (the e2e provider, as Pro adds its kinds), Edit.
- Schedules: New schedule, Edit (notifications, paging, trigger), Run log (a failed launch, a run with emails).
- New import wizard: Source (Upload, From a URL, Saved, a read sample), Map, Preview, Run (in progress, complete).
- Settings: General, AI, Advanced, Reset.
- Posts: the Last import column; the import box in the block and the classic editor.
- Flux Importer Pro: the licence screen (Pro's own pull request).
- Not restyled, by call 2: the database-update notice and Pro's missing or outdated free plugin notices show on every
  admin screen, so they stay core notices. The free plugin has no multisite notices of its own.
- No leaks: Posts, Media, Settings → General and the Dashboard, before and after.

Task 24 carries the fonts' OFL credit from `README.md` into `readme.txt`, which doesn't exist yet.

## 6. Contrast

Every text pair passes WCAG AA (4.5:1) and every control edge, focus ring and state line passes 3:1. The lowest are
the focus ring on a card (`#b38600` on `#f2f5f7`, 3.03:1), warning text on the warning notice (`#b45309` on
`#fff3e8`, 4.60:1) and the disabled primary button (`#55667a` on `#e7edf1`, 4.98:1). The site's lines (`#9fb0bd`,
2.2:1) don't reach 3:1, so form controls take the muted text colour for their edge. Inside an error notice or a destructive
confirmation the focus ring takes the danger colour (`#c62828` on `#fdeeee`, 4.99:1), since the accent line is 2.95:1
there. axe's colour-contrast rule
runs on every screen in the browser walk of this task.

## 7. Also in this change

The Imports page's bundle is split by view: `imports-home` (the home) and `imports-wizard` (the wizard), each under
webpack's 244 KiB hint (Task 21b's Minor 8). `AssetEnqueuer` loads the one `?view=` asks for, under the same handle
(`flux-importer-imports`), so the script translations and `fluxImporterImports` work as before.

The theme is `assets/admin/css/theme.css`, registered on every admin screen as `flux-importer-admin-theme`
(`AssetEnqueuer::THEME_HANDLE`) and loaded only by the screens that depend on it. Its version is the plugin's version
plus the file's modification time, so a changed theme is never served stale; the bundles are versioned by webpack's
content hash (`*.asset.php`), and the font URLs carry the Fontsource release (`?ver=5.3.1`). Flux Importer Pro's screens depend on
that handle; they copy no CSS.
