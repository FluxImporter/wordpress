# Slice O — Settings: design

**Status:** approved
**Date:** 2026-09-07
**Branch:** `slice-o-settings`
**Depends on:** Slices A–N (all merged; `main` at `84329ff`)

## 1. What is missing

The plugin has no settings surface at all. `RECREATE_PROMPT.md` §14 lists a fifth
admin page, `flux-importer-settings`, and `uninstall.php` already deletes an option
named `flux_importer_settings` that nothing writes. Three behaviours the user might
reasonably want to change are fixed in code:

| Behaviour | Where it is fixed today |
|---|---|
| Chunk size | `PrepareImportEndpoint` splits records with `ChunkedProcessor::DEFAULT_CHUNK_SIZE` (50) |
| Reconciliation | `PrepareImportEndpoint` runs it unconditionally for every post importer, so a partial feed ("new products this week") marks every other imported post **Removed**, with no escape hatch |
| Redis queue | `ChunkQueueFactory` reads the host from the `FLUXIMPORTER_REDIS_HOST` constant only; port 6379 and no authentication are hard-coded |

The reconciliation case is the one with teeth. It is a silent data change, it is
correct for a full feed and destructive for a partial one, and the only way to turn
it off today is to edit the plugin.

## 2. Scope

A Settings page reached from the plugin menu, backed by one REST endpoint and one
option, exposing **only knobs that have a consumer in the code today**:

| Tab | Setting | Key | Default | Consumer |
|---|---|---|---|---|
| General | Chunk size | `general.chunk_size` | 50 | `PrepareImportEndpoint` |
| General | Reconcile removed records | `reconciliation.enabled` | `true` | `PrepareImportEndpoint` |
| Advanced | Redis host | `queue.redis_host` | `''` | `ChunkQueueFactory` |
| Advanced | Redis port | `queue.redis_port` | 6379 | `ChunkQueueFactory` |
| Advanced | Redis password | `queue.redis_password` | `''` (secret) | `ChunkQueueFactory` |
| Advanced | Reset to defaults | | | |

### 2.1 The AI tab is deliberately not here

§14 puts an AI tab (provider, API key, model, "Test credentials") on this page. It
lands with the AI Copilot slice instead. A tab that stores a provider and a key
that nothing reads, next to a "Test credentials" button with no endpoint behind it,
is the same defect the last three slices removed: the UI offers something the
backend then ignores. The storage designed here (nested sections, secrets never
returned, partial writes) is what that tab will plug into; the section name `ai`
is reserved by convention, not by code.

### 2.2 Also deferred, for want of a consumer

Log retention (needs a cron pruner that does not exist), export/import of
settings, browser notifications, locale override, default pagination limit, the
"Re-run onboarding" link. Each is listed in §19a.3 of the prompt; none has code
to drive. Adding them means adding the consumer first.

## 3. Approaches considered

**Chosen: one option, a schema-driven store, a plugin REST endpoint, a React page
built from `@wordpress/components`.** It matches how every other page in the
plugin works (REST + React), supports locked and secret fields with explicit
semantics, and gives the AI slice a surface to extend.

Rejected: the classic WordPress Settings API (`register_setting`,
`add_settings_field`, an `options.php` form). Least code and no JavaScript, but a
second UI paradigm inside the plugin, no REST route for the AI slice's "test
connection" to sit beside, and secret handling has to be hand-rolled anyway.

Rejected: `register_setting` with `show_in_rest` on the core `wp/v2/settings`
route. Free REST, but a flat schema, no partial-merge or secret semantics, and
validation failures do not come back as the field-keyed 422 map the wizard
already knows how to render.

## 4. Decisions

### 4.1 One option, nested by section, unknown sections survive

Option name `flux_importer_settings`, autoloaded (it is small). Value:

```php
[
    'general'        => ['chunk_size' => 50],
    'reconciliation' => ['enabled' => true],
    'queue'          => ['redis_host' => '', 'redis_port' => 6379, 'redis_password' => ''],
]
```

Reads yield exactly the fields the schema declares — the default, then what is
stored, then a defined constant — so a key missing from the database never
reaches a consumer, and data another plugin keeps under the same option name
(the predecessor stores an `ai` section, API key included) never reaches a
client. Writes merge the validated patch into the stored option with
`array_replace_recursive` and save the result, so a write never touches a key the
schema does not declare — a section this slice does not know about (a future `ai`
or `onboarding`), an undeclared key inside a section it does know, or a scalar
sibling such as a `version` marker all survive every save. Reset is key-level for
the same reason: it removes the declared keys, drops a declared section once
removing them left it empty, and deletes the option only when nothing remains.

Constants override stored values, field by field. `FLUXIMPORTER_REDIS_HOST`
already exists; `FLUXIMPORTER_REDIS_PORT` and `FLUXIMPORTER_REDIS_PASSWORD` are
added so a site that keeps credentials in `wp-config.php` can keep all three
there. A field whose constant is defined is **locked**: the effective value is the
constant, the endpoint reports it as locked, and a write to it is refused.

### 4.2 The schema is the single source of truth

`SettingsSchema` declares every field once: dotted key, type (`int`, `bool`,
`string`), default, `min`/`max` for ints, `max_length` for strings, `secret`
flag, and the locking constant name. Defaults, validation, the locked list, the
secrets list and the typed getters all derive from it. Adding a field is one
array entry plus a consumer.

The chunk-size default reads `ChunkedProcessor::DEFAULT_CHUNK_SIZE` rather than
repeating the number.

### 4.3 REST contract

Three routes on the plugin namespace, all behind the usual `manage_options`
check.

**`GET settings`** returns:

```json
{
  "values":  { "general": { "chunk_size": 50 },
               "reconciliation": { "enabled": true },
               "queue": { "redis_host": "redis.local", "redis_port": 6379 } },
  "locked":  [ "queue.redis_host" ],
  "secrets": { "queue.redis_password": true }
}
```

`values` are the *effective* values, constants applied. **Secret values are never
returned**; the key is absent from `values`, and `secrets` says whether a
non-empty value is stored (or defined by constant).

**`PATCH settings`** takes a partial document in the same nested shape and
merges it. Every key sent is validated; the response is the same envelope as
`GET`. Failures answer 422 `validation_failed` with a dotted-key map, the same
envelope `ImportersEndpoint` uses and `toValidationList()` already renders:

| Code | When |
|---|---|
| `unknown` | a section or key the schema does not declare |
| `locked` | the field's constant is defined |
| `invalid` | wrong type — an int must be an int or a string of digits (form inputs arrive as strings); a bool must be a bool; a string must be a string |
| `range` | an int outside `min`..`max`, or a string longer than `max_length` |

Nothing is written when any key fails. Ranges: chunk size 1–1000, port 1–65535,
host and password at most 255 characters each — the option is autoloaded, so no
string it holds is unbounded.

Secrets have three states on write: a non-empty string **replaces**, an empty
string **clears**, and an omitted key **keeps** what is stored. This is why the
verb is `PATCH` and the merge is partial: the client never has to know a secret
to leave it alone.

**`POST settings/reset`** removes the keys the schema declares, drops a declared
section once it is empty, and returns the `GET` envelope for the defaults; the
option is deleted only when nothing else is stored under it.

### 4.4 Consumers read typed getters, not array keys

`SettingsStore` exposes `chunkSize(): int`, `reconciliationEnabled(): bool` and
`redis(): array{host: string, port: int, password: string}`. Consumers depend on
those and never on the option layout.

- `PrepareImportEndpoint` gains a `SettingsStore` constructor parameter. It
  chunks with `chunkSize()` and runs reconciliation only when the importer is a
  post importer **and** `reconciliationEnabled()` is true; otherwise the response
  carries `removed: 0, restored: 0` exactly as user and term importers do today.
- `ChunkQueueFactory` gains a `SettingsStore` and drops its `envHost`
  parameter. It connects to `host:port` and calls `auth()` when the password is
  non-empty. The injected `redisFactory` test seam now receives the resolved
  config array so a test can assert what would have been connected to. The
  fallback-to-transients behaviour is unchanged.

`ChunkedProcessor::DEFAULT_CHUNK_SIZE` stays; it is the schema default.

### 4.5 Native chrome, and what that means for the enqueuer

§19a.3 is explicit: the Settings page uses native WordPress components, not the
Tailwind chrome of the wizard and list. Concretely:

- The page is `TabPanel` (General, Advanced), `Panel`/`PanelBody`/`PanelRow`,
  `TextControl`, `ToggleControl`, `Button`, `Notice`, `Spinner`, and the stable
  `Modal` for the reset confirmation. The components package's `ConfirmDialog` is
  still exported as `__experimentalConfirmDialog` and is therefore not used.
- The page controller echoes `<div class="wrap"><h1>Settings</h1><div
  id="flux-importer-settings"></div>` plus the usual `<noscript>`. It does **not**
  wrap the root in `.flux-importer-app`, which is the Tailwind scope.
- `AssetEnqueuer` treats `settings` as a **native entry**: it enqueues the
  entry's script and stylesheet, localises `fluxImporterMain` onto it as usual,
  makes the stylesheet depend on core's `wp-components` style handle, and does
  **not** enqueue the shared bundle or the shared stylesheet. The shared
  stylesheet carries Tailwind's preflight, which is global and would reset the
  native controls' element styles. The `wp-components` *script* dependency
  arrives through `settings.asset.php` like any other `@wordpress/*` import.
- `@wordpress/components` `^27` becomes a devDependency for Jest only; at
  runtime the bundle uses core's copy through the `wp-components` external.
- The page has one **Save** button, disabled until something changed and while a
  request is in flight. Locked fields render disabled with the note "Defined in
  wp-config.php". Validation errors render as an inline non-dismissible error
  `Notice` under the field they name; other failures as a page-level `Notice`
  with the server's message. Success is a dismissible page-level `Notice`.

### 4.6 The client never learns a secret

The password field starts empty regardless of what is stored; a caption under it
reads "A password is saved" or "No password saved" from `secrets`. Typing a value
sends it; a **Clear saved password** button sends an empty string; leaving the
field untouched sends nothing. A pure `buildPatch( values, draft, locked )`
module produces the patch: changed non-locked keys, plus any secret the draft has
a string for. It is the piece most likely to be wrong and it is testable without
a DOM.

### 4.7 Out of scope

- The AI tab and everything in §2.2.
- A per-importer reconciliation override. The toggle is global; a per-importer
  setting belongs to the wizard's Destination step and is a follow-up.
- Other reconciliation actions (draft, trash). `ReconciliationService` knows
  only `removed`; on/off is the escape hatch that matters.
- The XML/CSV source-card cleanup. It is unrelated and gets its own small PR.

## 5. Files

**PHP — new**
- `src/Settings/SettingsSchema.php` — field definitions and defaults.
- `src/Settings/SettingsStore.php` — merged read, partial write, reset, `locked()`, `secretsSet()`, typed getters; constants are read through an injectable map so tests can define them.
- `src/Settings/SettingsValidator.php` — `validate(array $patch): array<string, string>` and `coerce(array $patch): array`.
- `src/Api/Endpoints/SettingsEndpoint.php` — the three routes.
- `src/Admin/SettingsPageController.php` — the mount point.

**PHP — modified**
- `src/Api/Endpoints/PrepareImportEndpoint.php` — chunk size and the reconciliation gate from the store.
- `src/Queue/ChunkQueueFactory.php` — host, port and password from the store; `auth()`.
- `src/Admin/MenuRegistrar.php` — fifth controller; `flux-importer-settings` submenu after Run Import.
- `src/Admin/AssetEnqueuer.php` — the native-entry branch.
- `src/Plugin.php` — container entries and the endpoint list.

**JS — new, under `assets/admin/js/settings/`**
- `index.js`, `SettingsPage.jsx`, `buildPatch.js`, `errorMessages.js`,
  `hooks/useSettings.js`, `components/GeneralTab.jsx`,
  `components/AdvancedTab.jsx`, `components/SecretField.jsx`,
  `components/ResetDialog.jsx`.
- `assets/admin/css/settings.css` — plain CSS, no Tailwind directives.

**Build / config**
- `webpack.config.js` — `settings` entry.
- `package.json` — `@wordpress/components` devDependency.
- `tests/e2e/run.mjs` — settings steps; `.claude/skills/importer-e2e/SKILL.md` — teardown deletes the option.

## 6. Testing

**PHP.** Schema defaults match the table in §2. Store: a missing key reads as its
default; a stored unknown section survives a write; reset returns defaults; a
defined constant wins and is reported as locked; `secretsSet()` reflects stored
and constant values. Validator: one test per error code, digits-as-string
accepted for ints, `'true'` rejected for bools, nothing written when one key
fails. Endpoint: `GET` never contains the password; `PATCH` replace/clear/keep;
`PATCH` of a locked key is 422; reset. `PrepareImportEndpoint`: five records with
chunk size 2 produce three chunks; reconciliation off never calls the service and
reports zeros. `ChunkQueueFactory`: the resolved config reaches the redis factory;
a stored host is used; a constant beats the stored value. Admin: menu order and
slug, controller markup without the Tailwind scope class, enqueuer loads
`settings` without `shared` and with the `wp-components` style dependency, and
still loads `shared` on the other screens. Container wiring in `PluginTest`.

**JS.** The first task is a render smoke test of `TabPanel` and `Modal` under
jsdom, to surface any `ResizeObserver` / `matchMedia` polyfill need before the
page is built on them. Then: `buildPatch` (changed keys only, locked omitted,
secret keep/set/clear); `useSettings` phases and the 422 path; the page renders
both tabs, Save is disabled until dirty, an inline error appears under the field
a 422 names, the secret caption follows `secrets`, reset asks first and reloads.

**Browser.** `tests/e2e/run.mjs` gains steps before the term walk: open Settings
from the menu, set chunk size to 2, save, reload and read it back; type 0 and
see the inline range error. The term run of five products then asserts the run
page reports **three chunks**. A final step resets to defaults and reads 50.
Teardown deletes `flux_importer_settings`.

## 7. Risks

| Risk | Mitigation |
|---|---|
| `@wordpress/components` under jsdom needs polyfills | Smoke test first; add stubs to `jest.setup.js` only if it fails |
| Tailwind preflight fights native controls | Native entries do not load the shared stylesheet; verified in the browser walk |
| Redis password in `wp_options` in plain text | Same as every plugin credential in WordPress; never returned by the API, never logged; constants exist for anyone who objects |
| Reconciliation off is global | Help text says so; per-importer override is a recorded follow-up |
| `ChunkQueueFactory` signature change breaks callers | One caller (`Plugin.php`) and one test file, both updated in the same task |
