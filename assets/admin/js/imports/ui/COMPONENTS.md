# Component map: Kumo (design handoff) to native wp-admin

Plan P12: the admin uses `@wordpress/components` and WordPress admin markup, so it looks
native in wp-admin. The handoff names Kumo components; this is what each one becomes here.
One row per element of `Spec.dc.html`, in the emdash repo at
`/home/dan/Code/misc/emdash-fluximporter/docs/flux-design-handoff/admin/Spec.dc.html`.

No `__experimental*` components. Fonts are the admin's system stack: nothing is loaded from a
font host. Colours are wp-admin's (`#1d2327` text, `#50575e` secondary text, `#dcdcde` and
`#c3c4c7` lines, `#b32d2e` errors, `#007017` success), which pass AA on white.

**Status** says what this task built (Task 14). "Slice" means the tab's slice builds it, using
this row.

## Common to every element

| Kumo | wp-admin | Notes |
|---|---|---|
| Tabs | `TabPanel` | Tab labels carry an `aria-hidden` count; the open tab is in `?tab=` (`useTab`). |
| Dialog | `Modal` | Labelled by its title; Escape closes it unless work is in flight. |
| DropdownMenu | `DropdownMenu` | Toggle `label` names the row: "Actions for {name}". |
| Table | `table.wp-list-table.widefat.striped` | Real `<th scope="col">` headers; row actions in the last column. |
| Badge | a styled `span` with text and an icon | Never colour alone: the word is always there. |
| Meter | `<progress>` | With a visible "8 of 13" beside it. |
| Button `variant="primary"` | `Button variant="primary"` | One per screen at most. |
| Button `variant="secondary"` | `Button variant="secondary"` | |
| Button `variant="ghost"` | `Button variant="tertiary"` | |
| Button `variant="secondary-destructive"` | `Button variant="secondary" isDestructive` | |
| LinkButton | `Button` with `href` | |
| Banner (error) | `div.notice.notice-error.inline[role=alert]` | `inline`, so common.js does not move it under the header. |
| Banner (warning) | `div.notice.notice-warning.inline[role=status]` | |
| Banner (info / default) | `div.notice.notice-info.inline[role=status]` | |
| Empty | `EmptyState` (`ui/states.jsx`) | Icon, `h2` title, one line, at most one extra. |
| Loader | `Spinner` | |
| SkeletonLine | `span.flux-imports-skeleton` | No pulse under `prefers-reduced-motion`. |
| Switch | `ToggleControl` | |
| Select | `SelectControl` | |
| Input | `TextControl` | Password values: `type="password"`, `autoComplete="off"`. |
| Collapsible | `<details>` / `<summary>` | |
| Pagination | `div.tablenav` with `.tablenav-pages` | WordPress's own list paging. |
| LayerCard | `Card` / `CardBody` | |
| Link | `<a>`; external ones in a new tab with screen-reader text "(opens in a new tab)" | |
| Phosphor icons | inline SVG in `currentColor` (`ui/icons.jsx`) | Decorative, `aria-hidden`. |

## Imports home: header and tabs (`shared`)

| Element | Kumo | wp-admin | Status |
|---|---|---|---|
| Page title | `h1` + inline `<svg>` | `h1.wp-heading-inline` + `MarkIcon` | Built |
| New import | LinkButton `variant="primary"` | `a.page-title-action`, WordPress's own "Add New" beside the title | Built |
| Tabs with counts | Tabs (segmented) | `TabPanel`; count `span.flux-imports-tabs__count`, `aria-hidden` | Built |
| Tab summary line | Text | `p.flux-imports-summary`, lead in `<strong>` (`TabSummary`) | Built |
| Narrow layout | container query or ResizeObserver | the tab strip scrolls sideways; tables follow wp-list-table's own narrow layout (`column-primary` with a toggle row) | Built (tabs) / Slice (tables) |

## Jobs

| Element | Kumo | wp-admin | Status |
|---|---|---|---|
| Status filter | Select `size="sm"` | `SelectControl` with `__nextHasNoMarginBottom` | Slice 6 |
| Jobs list | Table | `wp-list-table widefat striped`; columns Import, Started, Status, Records, actions | Slice 6 |
| Import cell | Table cell | name in `<strong>`, meta in `.description` | Slice 6 |
| Started cell | Table cell + icon | `When` plus an origin icon | Slice 6 |
| Status | Badge | styled `span` with text and icon | Slice 6 |
| Records | Text + Meter | `RecordCounts`; `<progress>` while running | Built (`RecordCounts`) / Slice 6 |
| Row menu | DropdownMenu + ghost Button | `DropdownMenu`, "Roll back…" last and `isDestructive` | Slice 6, 7 |
| Dry runs line | Collapsible + Badge + ghost Button | `<details>` under the table | Slice 6 |
| Pages | Pagination | `.tablenav-pages` | Slice 6 |

## Rollback dialog

| Element | Kumo | wp-admin | Status |
|---|---|---|---|
| Dialog | Dialog | `Modal` | Slice 7 |
| Checking | Loader + SkeletonLine | `Spinner` + skeleton spans | Slice 7 |
| Summary tiles | LayerCard | `Card` ×4 | Slice 7 |
| Kept warning | Banner (warning) | `notice-warning inline` | Slice 7 |
| Confirm | Button `secondary-destructive` | `Button variant="secondary" isDestructive` | Slice 7 |
| Progress | Meter + Text | `<progress>` + text | Slice 7 |

## Schedules and run log

| Element | Kumo | wp-admin | Status |
|---|---|---|---|
| Site locked banner | Banner (warning) + lock icon | `SiteLocked kind="export"` | Built (component) |
| New schedule | Button secondary + plus icon | `Button variant="secondary"`, opening `ScheduleDialog` (`Modal`) | Built (slice 4) |
| Source cell | Table cell | source name, host in `<code>` | Built (slice 4) |
| When | Text | timing in words, then `When` for the next run; the summary says "times in UTC" once | Built (slice 4) |
| Active | Switch | `FormToggle` labelled "Active: {name}" (the column header shows "Active") | Built (slice 4) |
| Run now + menu | ghost Button + DropdownMenu | `Button variant="tertiary"` + `DropdownMenu` (Edit, Delete) | Built (slice 4) |
| Run log | Dialog + Table + Badge | `Modal` + `wp-list-table` | Slice 12 |
| What is missing | list | `ul.flux-imports-checklist` with check and circle icons | Built |

## Sources and credentials

| Element | Kumo | wp-admin | Status |
|---|---|---|---|
| Section headers | h2 + Text | `h2` + `p.description` | Slice 3 |
| Source cell | Table cell | name in `<strong>`, host and path in `<code>` | Slice 3 |
| Credential cell | Text + key icon | text + icon | Slice 3 |
| Last fetch | Text + status dot | dot `span` + text; the failure in `#b32d2e` | Slice 3 |
| Fetch now + menu | ghost Button + DropdownMenu | `Button variant="tertiary"` + `DropdownMenu` | Slice 3 |
| Credentials list | LayerCard rows | `wp-list-table` | Slice 3 |
| Add a credential | Dialog + Input ×3 | `Modal` + `TextControl` ×3 | Slice 3 |
| Pro line (P19) | (not in the handoff) | one `<p>` in the Sources empty state | Built |

## Templates

| Element | Kumo | wp-admin | Status |
|---|---|---|---|
| Template cell | Table cell | name in `<strong>`, description in `.description` | Slice 5 |
| Revision | Text | number cell | Slice 5 |
| Use + menu | secondary Button + DropdownMenu | `Button variant="secondary"` + `DropdownMenu` | Slice 5 |
| Import a template | secondary Button + upload icon | `Button variant="secondary"` | Slice 5 |

## States on every tab

| Element | Kumo | wp-admin | Status |
|---|---|---|---|
| Empty | Empty | `EmptyState` | Built |
| Loading | SkeletonLine + Loader | `LoadingRows`: `role="status"`, `aria-busy`, an `aria-hidden` `wp-list-table` of skeleton rows | Built |
| Failed to load | Banner (error) + secondary Button | `LoadFailed`: `notice-error inline`, `role="alert"`, Try again | Built |
| 403 | Empty + lock icon | `Forbidden`, replacing New import and the tabs | Built |
| Site import running | Banner (info) + Loader | `SiteLocked kind="import"`: `notice-info inline` + `Spinner` | Built (component) |

## Wizard (Task 15)

The wizard screens (`wsource`, `wmap`, `wpreview`, `wrun` in `Spec.dc.html`) map with the same
common rows: Stepper is an `ol` of links, step headers are `h2` plus Buttons, Meter is
`<progress>`, the log is `pre[role=log][aria-live=polite]`. Task 15 writes its own rows here.
