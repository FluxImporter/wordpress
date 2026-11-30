# Imports home: design

**Status:** approved (WordPress track, Task 14)
**Date:** 2026-11-30
**Branch:** `imports-home`
**Depends on:** Task 2 (CI, `flux-importer/v1`), `main` at `de27f7e`

## 1. What this is

The plugin's top-level screen, `admin.php?page=flux-importer`, becomes the **Imports home**: the
same page EmDash has, with four tabs (Jobs, Templates, Sources, Schedules). It replaces the old
importer list (`assets/admin/js/main/`, `MainPageController`).

None of the four lists has a REST route yet: slices 1, 3, 4 and 6 add them (Tasks 4, 6, 7, 8 and
9). Until a slice lands, its tab shows its empty state. Each slice then adds its own tab's table
and dialogs in its own PR (rulings F14, F15c). This task builds no dialog.

Sources (absolute paths, emdash repo):

- Design handoff: `/home/dan/Code/misc/emdash-fluximporter/docs/flux-design-handoff/admin/`
  (`Home`, `Jobs`, `Templates`, `Sources`, `Schedules`, `States`, `RunLog`, `Spec`, `Copy` `.dc.html`).
- EmDash's behaviour: `/home/dan/Code/misc/emdash-fluximporter/packages/emdash/src/admin/home/`
  (`Home.tsx`, `url.ts`, `shared/When.tsx`, `shared/TabSummary.tsx`) and
  `/home/dan/Code/misc/emdash-fluximporter/packages/emdash/src/admin/ui/` (`states.tsx`,
  `RecordCounts.tsx`).
- EmDash's spec: `/home/dan/Code/misc/emdash-fluximporter/docs/superpowers/specs/2026-11-24-flux-import-m7b-imports-home-design.md`.

## 2. Look and feel (plan P12)

Native wp-admin, not Kumo: `@wordpress/components` plus WordPress admin markup. The element map
is `assets/admin/js/imports/ui/COMPONENTS.md`. The page loads only the `imports` bundle and core's
`wp-components` stylesheet, never the Tailwind `shared` bundle, so no preflight resets the native
controls. Fonts are the admin's system stack; nothing is fetched from a font host.

## 3. Layout

```
[mark] Imports  [New import]                       ← h1.wp-heading-inline + a.page-title-action
──────────────────────────────────────────────────  ← hr.wp-header-end
 Jobs 23 | Templates 3 | Sources 2 | Schedules 1    ← TabPanel, counts aria-hidden
 23 imports · 1 running · 1 failed                  ← the tab's summary line
 (the tab's content, or its state)
```

- **New import** is the page's one primary action. It links to the old wizard
  (`admin.php?page=flux-importer-create`) until Task 15 replaces it.
- **Tabs** are `TabPanel`. The open tab lives in `?tab=` (`jobs`, `templates`, `sources`,
  `schedules`); an absent or unknown value opens Jobs. Switching replaces the URL
  (`history.replaceState`), keeping the other parameters, so a reload or a shared link opens the
  same tab. `useTab()` owns this.
- **Counts** sit beside each tab label once its list is read. They are `aria-hidden`, because
  the summary line says the same in words. A tab whose route is missing counts 0.
- **No heading under the tabs** (EmDash Critique 10): the tab panel is labelled by its tab.

## 4. The summary line

One line per tab that answers "what is here", lead in bold, the rest after a middle dot:

| Tab | Line |
|---|---|
| Jobs | "23 imports · 1 running · 1 failed" (zero parts dropped) |
| Templates | "3 templates · saved mappings you can reuse or share" |
| Sources | "2 URL sources" |
| Schedules | "1 schedule" |

Every count is a `_n()` plural. It shows only when the list holds something: the empty state
already says there is nothing.

## 5. States (States.dc.html)

All live in `ui/states.jsx`.

| State | When | Rendering |
|---|---|---|
| Loading | the tab's list is being read | `role="status"`, `aria-busy="true"`, labelled ("Loading the imports"), skeleton rows that keep the table's shape; no motion under `prefers-reduced-motion` |
| Empty | the list is empty, **or its route answers `404 rest_no_route`** | `h2` title, one line, at most one link (below) |
| Failed | any other error | `div.notice.notice-error.inline[role=alert]`: "Imports could not be loaded. The server did not answer. Your imports are not affected." and a secondary **Try again** that reloads that list |
| Forbidden | a list answers `403` | replaces New import and the tabs: "Only administrators can import." / "Ask an administrator of this site for access." |
| Site locked | (no WordPress route yet) | `SiteLocked kind="import"`: notice-info + spinner, "A site import is running. Imports, schedules and the wizard wait until it ends. This page updates by itself."; `kind="export"`: notice-warning, "The site is locked for an export. Scheduled runs wait until it ends." |

"The server did not answer." is said when no HTTP answer came back; an HTTP error reads "The
server answered with an error (HTTP 500)." instead. Server text is never shown.

The WordPress plan has no fence route, so nothing wires `SiteLocked` yet; the slice that adds
one does.

### Empty copy (Copy.dc.html, EmDash's messages)

| Tab | Title | Line | Extra |
|---|---|---|---|
| Jobs | No imports yet | Bring in a CSV, JSON, XML or Excel file, or a URL feed. Every run shows up here. | none: the header already has New import |
| Templates | No templates yet | Save one from the wizard: Options, Save as template. | link "Open the wizard" |
| Sources | No URL sources yet | Feeds that imports and schedules fetch. | the **P19 line** |
| Schedules | No schedules yet | A schedule runs a saved template on a saved URL source, on a timer. | what is missing: "1 template saved" / "No template saved yet", "1 URL source saved" / "No URL source yet" |

**P19, the free plugin's one Pro mention:** one line in the Sources empty state, "FTP, FTPS,
SFTP and SQL Server sources come with Flux Importer Pro." The product name links to
`https://www.fluximporter.com/pricing/` in a new tab. It is a link, not a request, and nothing
like it appears outside the plugin's own screens.

## 6. Data

`imports/home/<tab>/api.js` is one small module per tab, the place each slice fills in:

| Tab | Route (EmDash's, adapted to REST) |
|---|---|
| Jobs | `GET flux-importer/v1/jobs` (EmDash `jobs/summaries`) |
| Templates | `GET flux-importer/v1/templates` (`templates/list`) |
| Sources | `GET flux-importer/v1/sources` (`sources/list`) |
| Schedules | `GET flux-importer/v1/schedules` (`schedules/list`) |

Each answers an array. `listOrNone()` in `imports/api.js` reads the route through core's
`wp.apiFetch`, whose root URL and nonce middlewares WordPress already sets, and turns a
`404 rest_no_route` into `[]`. `useList()` holds one list's state (`loading`, `ready`, `failed`,
`forbidden`) with a `retry()`. Home reads all four on mount, because the tab counts need them.

## 7. Shared pieces

- `When` (`ui/When.jsx`): "Today 18:38 UTC", "Yesterday 18:38 UTC", "24 Nov 18:38 UTC", with the
  year when it is not this year. Always UTC and a 24-hour clock. A `<time>` with the exact value
  as its tooltip and as screen-reader text.
- `RecordCounts` (`ui/RecordCounts.jsx`): "2 created · 10 updated". Zero counts are hidden, all
  zero reads "No changes", `quiet` keys show only when nothing else does, and failed and
  conflict are in the error colour. Every count is a `_n()` plural.

## 8. Translation

Every string goes through `__()`, `_n()` or `sprintf()` with the text domain `flux-importer`, and
each placeholder has a `translators:` comment. Numbers are formatted with `Intl.NumberFormat` in
the admin's language (`<html lang>`).

## 9. What goes

- `assets/admin/js/main/`, `assets/admin/css/main.css`, their Jest tests, `MainPageController` and
  its test.
- Tailwind stays (ruling F7): the old create, run and edit screens still use it. Task 15 removes
  them and Tailwind together.
- The menu keeps Create Import, Run Import and Settings. The hidden Edit page stays reachable by
  URL; the browser walk now reaches Run through the Run Import picker and Edit by its URL.

## 10. Tests

Jest, in `assets/admin/js/imports/**/__tests__/`:

- `Home.test.jsx`: `renders four tabs with counts`, `keeps the tab in the URL`,
  `shows the empty state copy for no imports`, `shows the failed state with Try again`,
  `opens Jobs for an unknown tab`, `shows the empty state when the route does not exist yet`,
  `says which HTTP error the server answered`, `shows the loading state while a list is read`,
  `shows Forbidden on a 403`, `shows the Pro line in the Sources empty state`,
  `mentions Pro nowhere but the Sources empty state`, `lists what a schedule still needs`.
- `When.test.jsx`: `formats times in UTC with Today`, plus yesterday and older dates.
- `RecordCounts.test.jsx`: `hides zeros and reads No changes`.
- `states.test.jsx`: loading, failed, forbidden and site-locked.
- `axe.test.jsx`: `has no axe violations` (`jest-axe`), on the empty and loaded home.

PHPUnit: `ImportsPageControllerTest`, and `MenuRegistrarTest`, `AssetEnqueuerTest` and
`PluginTest` updated for the new controller and entry.
