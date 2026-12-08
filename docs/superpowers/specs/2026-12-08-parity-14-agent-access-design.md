# Parity slice 14 — agent access: design

Status: implemented; fix round 1 (agent access, review minors) implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`),
Task 19, its Global Constraints, Fact W4 and "How a parity slice task runs"; the shared fixture
`docs/shared/fixtures/agent-tools.json` (emdash PR #135); EmDash `plugin/mcp.ts`, `plugin/agent.ts`,
`plugin/summaries.ts`, `plugin/overviews.ts`, `plugin/routes.ts` (inputs); the site's `emdash/reference/agent-tools.md`
and `emdash/guides/agents.md`.
Predecessor: parity slice 12 (WordPress `c9f4296`), slice 11 fix round 3 (`2b1f8d6`)

---

## 1. What this slice delivers

An AI agent drives imports in the free plugin the way it does in the EmDash plugin: it finds a saved template, plans an
import of data it sends or of a saved source, shows the person the plan and, once they agree, runs it. The eight EmDash
tools each have a WordPress counterpart with the same name and the same inputs:

| EmDash tool | WordPress ability | REST (`POST flux-importer/v1/…`) | WP-CLI |
| --- | --- | --- | --- |
| `list_templates` | `flux-importer/list-templates` | `agent/list_templates` | `wp flux-importer agent list_templates` |
| `get_template` | `flux-importer/get-template` | `agent/get_template` | `wp flux-importer agent get_template` |
| `list_sources` | `flux-importer/list-sources` | `agent/list_sources` | `wp flux-importer agent list_sources` |
| `list_schedules` | `flux-importer/list-schedules` | `agent/list_schedules` | `wp flux-importer agent list_schedules` |
| `dry_run` | `flux-importer/dry-run` | `agent/dry_run` | `wp flux-importer agent dry_run` |
| `start_import` | `flux-importer/start-import` | `agent/start_import` | `wp flux-importer agent start_import` |
| `next_batch` | `flux-importer/next-batch` | `agent/next_batch` | `wp flux-importer agent next_batch` |
| `import_status` | `flux-importer/import-status` | `agent/import_status` | `wp flux-importer agent import_status` |

All three surfaces call one service, `FluxImporter\Agent\AgentTools`, which calls the same `JobRunner`, repositories
and `FetchRunner` the admin's routes call. There is no second write path. No database change (version 19 stays). The
admin gains one word: the Jobs tab names an agent's job "AI agent" where it named every other origin "REST API".

## 2. W4: the Abilities API and the MCP adapter

Checked on developer.wordpress.org on 2026-12-08:

- **The Abilities API is in core from WordPress 6.9.** "The Abilities API is only available for WordPress 6.9 and
  above" (<https://developer.wordpress.org/apis/abilities-api/>). `wp_register_ability()` is "Since 6.9.0"; the
  `meta.public` flag is 7.1.0 and `required_capabilities` 7.2.0
  (<https://developer.wordpress.org/reference/functions/wp_register_ability/>). Abilities are registered on
  `wp_abilities_api_init`, categories before them on `wp_abilities_api_categories_init`; registering elsewhere is
  `_doing_it_wrong` and fails. Names are `namespace/name` of lowercase letters, digits and dashes. "For backwards
  compatibility, you can check if the `WP_Ability` class is available"
  (<https://developer.wordpress.org/apis/abilities-api/getting-started/>); the 6.9 dev note checks
  `function_exists( 'wp_register_ability' )` (<https://make.wordpress.org/core/2025/11/10/abilities-api-in-wordpress-6-9/>).
- **REST.** With `meta.show_in_rest`, an ability runs at `wp-abilities/v1/abilities/<name>/run`, for authenticated
  users (application passwords for outside callers), after its `permission_callback`. The run controller wants `GET`
  for a `readonly` ability, `DELETE` for one both `destructive` and `idempotent`, and `POST` otherwise; `GET` and
  `DELETE` take the input in the `input` query parameter
  (<https://developer.wordpress.org/reference/classes/wp_rest_abilities_v1_run_controller/>).
- **The MCP adapter is not core.** It is a separate plugin and Composer package (`wordpress/mcp-adapter`); its default
  server exposes an ability only when `meta.mcp.public` is true, and authenticates with application passwords over
  HTTP or `--user` over WP-CLI's STDIO
  (<https://developer.wordpress.org/news/2026/02/from-abilities-to-ai-agents-introducing-the-wordpress-mcp-adapter/>).

**So W4 holds from 6.9, and not on the plugin's minimum, 6.5.** The plugin registers abilities when the API exists
(D2) and always offers the REST routes and WP-CLI commands (D3, D4), which work from 6.5.

## 3. Decisions

| # | Decision | Why |
| --- | --- | --- |
| D1 | **One service, three surfaces.** `AgentTools::call(tool, input)` validates the input against the tool's schema, checks the capability, and runs the tool. Abilities, the REST route and the CLI command only translate its answer (an array) or its refusal (`AgentError`: code, message, HTTP status, details). | Controller constraint "same rules as the UI": every write goes through `JobRunner::create`, `start` and `step`, so template validation, Ruling 58 and Rulings 59-62 apply unchanged. EmDash's tools are its routes' own inputs (`mcp.ts:4-6`, "Each tool's input is its route's own input object"). |
| D2 | **Abilities** (WordPress 6.9+). On `wp_abilities_api_categories_init` the category `flux-importer`; on `wp_abilities_api_init` one ability per tool, named with dashes (`flux-importer/dry-run`), when `wp_register_ability` exists. Each has the tool's description, its input schema, `permission_callback` = the capability check, and `meta`: `public`, `show_in_rest` and `mcp.public` true; `annotations.readonly` true for the five read tools, `destructive` true for `start_import` and `next_batch` and false for the others; `idempotent` false for `dry_run` and `next_batch`, true for the read tools, unset for `start_import`. No output schema. On 6.5 to 6.8 the hooks never fire and nothing is registered. | W4. Ability names allow no underscore. EmDash marks exactly `start_import` and `next_batch` destructive (`mcp.ts:161-168`). `start_import` is idempotent in effect (one job per dry run), but `destructive` + `idempotent` makes the run controller want `DELETE`, so it stays unset. EmDash has no output schema (`mcp.ts:6`, Ruling 18). |
| D3 | **REST.** `POST flux-importer/v1/agent/<tool>` takes the tool's input as the JSON body and answers its result; a refusal is a `WP_Error` with the code, the status and `details`. A body over 2 MiB is `too_large` (413). The route's permission is the plugin's usual `manage_options` check, so an application password of an Administrator works. | `agent-tools.md` "Calling the routes directly": the same input works as a JSON `POST` to the plugin route. 2 MiB is EmDash's whole-request cap for `jobs/plan` (`routes.ts:473-475`). |
| D4 | **WP-CLI.** `wp flux-importer agent <tool> [--input=<json>]`, with `--input=-` reading the JSON from standard input, prints the result as JSON. A refusal is `Error: [code] message` (exit 1), after a JSON warning with the details when there are any. The command needs `--user=<an administrator>`: without it the capability check refuses with `forbidden`. A dashed name (`dry-run`) is accepted. | The brief's "`wp flux-importer` WP-CLI commands". One command with the tool's name keeps the tool names and input shapes exactly, which a coding agent in a shell reads from `agent-tools.md`. The MCP adapter's STDIO transport also runs as `--user`. |
| D5 | **The capability.** Every call needs `manage_options` through the plugin's `flux-importer/user/can-manage-options` filter (`BaseEndpoint::canManageOptions()`), checked in `AgentTools::call` whatever the surface; a refusal is `forbidden` (403). On multisite `current_user_can` is per site, so the check applies to the site the request is for. | Controller constraint. EmDash's `import:execute`, which only Administrators hold (`agents.md` step 2). |
| D6 | **Inputs.** Each tool's schema is EmDash's (`agent-tools.json`): the same property names, the same required keys, the same strictness (`additionalProperties: false` on the six strict tools), the same bounds (`batchSize` 1-500, `budgetMs` 500-25000, `templateRevision` from 1) and the same `records` enum. IDs are WordPress's: a job id is a positive integer, given as a number or a string of digits; template, source and schedule ids are the strings the admin uses. Validation is WordPress's `rest_validate_value_from_schema` on every surface, plus what JSON Schema can't say: exactly one of `text` and `sourceId` (`invalid_input`). A refused input is `invalid_input` (400). | `routes.ts:500-579`. `AgentToolsTest` compares every property, required key, bound and enum with the fixture. |
| D7 | **`dry_run` with `text`.** At most 1 MiB (1,048,576 bytes; else `too_large`, 413). An XLSX template refuses text with `invalid_format` (400) and EmDash's message. The text is written to the private staged store (`StagedFiles`, deny-all, random names) and the dry run reads it as a new job source kind, `text`, with the staged id; a refused creation deletes the file at once. The file goes with the last job that reads it, as a fetched file does (`JobRunner::release`). | `agent.ts:100-132` (`planJob`), `:34-35` (`XLSX_TEXT_MESSAGE`), spec Ruling 28 ("refused data does not wait in public storage"). Uploads go to the public uploads folder; the staged store is not served. |
| D8 | **`dry_run` with `sourceId`.** The source is fetched now, with the template's paging (`Paging::of`, as a schedule fetches), through `FetchRunner::step` with the web yield. A fetch that ends in this call creates the dry run over the source's latest staged file, as the admin's dry run does. A fetch that needs more steps (a host with a short time limit, a big file, P5) answers `fetch_continues` (409) with `details: {step, bytes, retryAfterMs: 0}`: call `dry_run` again with the same input, which takes the next step. A fetch error is the provider's code (`URL_BLOCKED`, `HTTP_ERROR`, `CREDENTIAL_MISSING`, `FETCH_IN_PROGRESS`, …). An unknown source is `source_not_found` (404). | `agent-tools.md` `dry_run`: "The source is fetched now, and the fetched copy becomes its latest one." WordPress fetches in steps (P5), which EmDash's one-call fetch doesn't need. |
| D9 | **What every agent job carries.** `origin: "agent"` (a new job origin); `dryRun: true` on `dry_run`; `missing: false` exactly when the template has `rules.missing`, so agent imports never trash or unpublish; `publish` as given (default true); `budgetMs` when given, kept in the job's stats and inherited by the real run. A real run keeps its journal (as every WordPress real run does). `templateRevision`, when given, must be the template's current revision, else `template_changed` (409, `details.revision`). | `agent.ts:86-97` (`agentOptions`), `:100-132`. `JobRunner::create` refuses `missing` on a template without the rule, as EmDash's `createJob` does. |
| D10 | **`start_import`.** The job must be a dry run `dry_run` made (`origin` `agent`, not a rollback), else `not_a_dry_run` (400). When the dry run was started before and that import was rolled back, `dry_run_used` (409, `details.jobId`). Otherwise `JobRunner::start` runs its rules unchanged: the same job again for a started dry run, `dry_run_incomplete`, `dry_run_empty`, `no_staged_file`, `template_not_found`, `template_changed`, `conflict`, and one unfinished real job per template. `budgetMs` overrides the dry run's. | `agent.ts:138-148` (`isAgentDryRun`), `:179-262` (`startFromDryRun`). `dry_run_empty` and the one-job rule are WordPress's own `start()` rules. |
| D11 | **`next_batch`.** A job whose `origin` isn't `agent` is `job_not_agent` (403); rollbacks never are. A job that is neither `created` nor `running` is answered as it is. Otherwise one `JobRunner::step`, of at most the job's `budgetMs` when set. The reply is `{id, status, next, processed, total?, busyUntil?, retryAfterMs?, error?}`. An unexpected exception is `internal_error` (500) with EmDash's message and no detail; the job's lease is released by `step()` itself. | `agent.ts:396-412` (`stepAgentJob`); `summaries.ts` `step()`, `RETRY_AFTER_ERROR_MS`. |
| D12 | **`next` and the wait.** `done` when completed; `stopped` when paused, failed or cancelled; `not_agent` (summary only) when unfinished and not the agent's; `wait` with `busyUntil` and `retryAfterMs` (the lease's time left, clamped to 1-30 s) while another request holds the lease; else `next_batch`. | `summaries.ts:176-193` (`advice`). WordPress keeps the lease's expiry in Unix seconds, so `busyUntil` is whole seconds. |
| D13 | **Job summary** (`dry_run`, `start_import`, `import_status`): `id`, `kind`, `status`, `dryRun`, `origin`, `target` and `collection` (D16), `templateId`, `templateRevision`, `dryRunOf`, `startedAs`, `rollbackOf`, `rolledBackBy` (each when set), `publish`, `missing` (the job's limit), `processed` (records read; a rollback's rows), `counters` (the nine of `agent-tools.md`), `missingPhase` when the job has one, `error` (`{code, message}`, the message of `internal` hidden), `warnings` (10) and `warningCount`, `next`, `busyUntil`/`retryAfterMs`, `createdAt`, `updatedAt`. Never the file path, staged id, sha, lease holder or template. | `summaries.ts:49-77`, `:195-241` (`summarize`). |
| D14 | **Record summary** (`import_status` with `records`): `seq`, `status`, `action`, `sourceKey`, `entryId` (the post, user or term id), `changes` (20, field and a 200-character JSON preview of the mapped value; a rollback's names only), `changeCount`, `errors` (5, the message of `internal` hidden), `errorCount`, `warningCount`. 10 rows a page; the cursor is the last row's `seq`. WordPress rows don't list new terms and media, so `newTerms` and `newMedia` are absent. A cursor that isn't a row number is `invalid_cursor` (400). | `summaries.ts:409-436` (`summarizeRecord`), `RECORD_PAGE = 10`, `CHANGES_SHOWN`, `ERRORS_SHOWN`, `VALUE_PREVIEW`. |
| D15 | **Redaction.** Every string from the data or the site in a summary or a refusal goes through `AgentViews::shown()`: staged file names (32 hex digits, `.part` included) become `[staged file]`, the site's absolute path (`ABSPATH`, `WP_CONTENT_DIR`) becomes `[site]`, and text is cut to 300 characters with `…`. | `summaries.ts:120-150` (`redact`, `cut`, `TEXT_PREVIEW`): EmDash hides upload IDs; WordPress's counterparts are staged names and server paths. |
| D16 | **`collection` on WordPress.** A WordPress template's `target` is EmDash's collection (`template-format.md` §2). `list_templates`' `collection` filter matches the target's post type, its taxonomy, or `user`. Items and summaries carry `target` and `collection` (that name); `locale` is absent, as WordPress ignores it (`template-format.md` §5). | Shape parity with a WordPress meaning. |
| D17 | **`list_templates`.** 8 a page, in the order they were created, each `{id, name, description, collection, target, format, revision}`; the cursor is an opaque offset (`invalid_cursor` when it isn't one). **`get_template`**: `{id, name, description, template, revision, createdAt, updatedAt}`, or `template_not_found` (404). | `templates.ts:131` (`TEMPLATE_PAGE = 8`); `agent-tools.md`. |
| D18 | **`list_sources`.** 50 a page, newest first, each `{id, name, kind?, host, credential, lastFetch?, lastError?, createdAt, updatedAt}`: `kind` for a provider's source only; `host` the URL's host alone (empty for a provider's source); `credential` whether one is set (a provider's: whether its config names any), never its name or value; `lastFetch` `{at, status, bytes}`; `lastError` `{at, code}`, never the message. URLs, paths, configs and credentials are never shown. | `overviews.ts:20-77` (`sourceSummary`). |
| D19 | **`list_schedules`.** Every schedule (one page), each `{id, name, templateId, templateRevision, sourceId, cron, enabled, publish, missing?, minRecords?, pause?, due, trigger, lastLaunch?, runs, runCount?, launchFailures, nextRunAt, revision, createdAt, updatedAt}`: `pause` `{reason, at, jobId?}` (a code); `trigger` whether a push trigger is set, never its token, hash or URL; `runs` the last 5 finished runs `{jobId, at, outcome, counters, rolledBack?}`. Never `sourcePin`, `armedBy`, `createdBy`, `updatedBy`, notification addresses or alerts. WordPress has no per-schedule `batchSize` and `budgetMs`, so they are absent; `runCount` is the number of runs shown. | `overviews.ts:79-185` (`scheduleSummary`). |
| D20 | **`batchSize`** is accepted and range-checked on `dry_run` and `start_import`, for the same input, and does nothing: a WordPress step is bounded by time (`StepBudget`, P5), never by a record count. | `routes.ts:488-491`. The descriptions say so. |
| D21 | **Error codes** are WordPress's, as the admin's routes answer them (`template_not_found`, `dry_run_incomplete`, …), plus this slice's `forbidden`, `invalid_input`, `invalid_cursor`, `too_large`, `invalid_format`, `not_a_dry_run`, `dry_run_used`, `job_not_agent`, `fetch_continues` and `internal_error`; a fetch's are the providers' (upper case, as `sources/<id>/fetch` answers). | One vocabulary per platform; the site's WordPress reference documents them. |
| D22 | **No secrets.** No answer carries a credential, a credential's name, a licence or AI key, a source URL or config, a trigger token or its hash, a notification address, a file path or a staged id. `AgentToolsTest` asserts it on a site with all of them set. | Controller constraint; `overviews.ts` copies every field by name for the same reason. |
| D23 | **The admin's "Run for real" on an agent's dry run is left as it is.** EmDash refuses `jobs/create` with `dryRunOf` on an agent's dry run (`AGENT_DRY_RUN`) because its real job would lose the agent origin; WordPress's `start()` copies the dry run's origin, so the real job stays the agent's and `start_import` returns it. | `agent.ts:322-330`. |
| D24 | **Agent access** (fix round 1, Ruling 64). The abilities are registered only while agent access is on: the setting `agent.enabled` (Settings > Advanced > AI agents, off by default and so off after upgrading), and an opt-in that names the tools. Turning it on stores `ToolCatalog::hash()` (SHA-256 of every tool's name, ability, description, annotations and input schema) in the option `flux_importer_agent_tools`; when a release changes any of them the hash differs and access reads off (`tools_changed`, with a line in Settings saying so) until an administrator turns it on again. Turning it off, or resetting the settings, deletes the opt-in. The filter `flux-importer/agent/enabled` decides last, both ways, and Settings shows that it does. When on, Settings lists the 8 tools with their ability names. **The REST route and WP-CLI are not gated**: EmDash's switch gates only its MCP tools, and its routes answer an `admin`-scope token whatever it says (`agent-tools.md` "Calling the routes directly"); the same administrator can drive the admin's job routes anyway, and WP-CLI means shell access. The setting's help text says so. | EmDash `agents.md` step 1 and "After an upgrade"; `mcp.ts:7-10` (spec F3). Review I1. |
| D25 | **Review minors, fix round 1.** An object schema's default is `{}` (M1). Any failure that isn't a refusal is `internal_error` (500) with no detail, on every tool (M2; EmDash's `agentError`). The category's description maps abilities to tools and says the read-only ones run with `GET` on `wp-abilities/v1` (M3, the plugin's part). `--input` without a value is refused (M4). `list_schedules` reads runs for its page only (M5). Redaction also covers the uploads folder (M6). | Review M1-M6. |

## 4. Interfaces

```php
final class AgentTools {   // FluxImporter\Agent
    public const TEXT_MAX_BYTES = 1048576;
    public const REQUEST_MAX_BYTES = 2097152;
    public function __construct(JobRunner $runner, JobRepository $jobs, RecordRepository $records,
        TemplateRepository $templates, SourceRepository $sources, ScheduleRepository $schedules,
        FetchRunner $fetches, StagedFiles $staged, ?Closure $clock = null);
    /** @return array<string, mixed> @throws AgentError */
    public function call(string $tool, mixed $input): array;
}
final class AgentError extends RuntimeException {
    public function __construct(string $errorCode, string $message, int $status = 400, array $details = []);
    public function toWpError(): WP_Error;
}
final class ToolCatalog {
    /** The eight tools by name: ability name, label, description, annotations, input schema. */
    public static function tools(): array;
    public static function has(string $name): bool;
    public static function ability(string $tool): string;          // flux-importer/dry-run
    public static function fromAbility(string $ability): ?string;
    public static function inputSchema(string $tool): array;
}
final class AgentViews {   // pure
    public static function job(array $view, array $row, float $now): array;
    public static function step(array $view, array $row, float $now): array;
    public static function record(RecordRow $row, string $kind): array;
    public static function shown(string $text): string;
}
final class Abilities { public function register(): void; public function registerCategory(): void;
    public function registerAbilities(): void; }
final class AgentEndpoint extends BaseEndpoint {}   // POST agent/<tool>
final class AgentCommand { public function __invoke(array $args, array $assoc): void; }   // wp flux-importer agent
```

`JobSource::TEXT = 'text'`; `JobRunner::create` takes `budgetMs`; `JobRunner::start(int $dryRunId, array $options =
[])` takes `budgetMs`; `JobRunner::ORIGINS` gains `agent`; `BaseEndpoint::canManageOptions()`.

## 5. Tests

- `tests/Unit/Agent/AgentToolsTest.php`: `test_every_emdash_tool_has_a_wordpress_counterpart` (a table over
  `tests/Fixtures/shared/agent-tools.json`: an ability, a REST route and a CLI name for each, the same properties,
  required keys, strictness, bounds and enum, and the same destructive flag); `test_requires_manage_options` (every
  tool refuses `forbidden` without the capability, before any read).
- `tests/Unit/Agent/AgentViewsTest.php`: `next`, the wait, redaction, cut-offs, the record summary.
- `tests/Unit/Agent/AbilitiesTest.php`: nothing registered without the API; eight abilities and a category with it.
- `tests/Unit/Cli/AgentCommandTest.php`: JSON output, errors, `--input=-`, the dashed name.
- `tests/WordPress/Agent/AgentToolsTest.php` (real WordPress): the whole flow with text (dry run, batches, status,
  start, batches, rollback, `dry_run_used`), a URL source, every refusal of D7-D11, agent jobs never run the missing
  phase, the template validation and Ruling 59 refusals reached through `dry_run`, no secret in any answer, the REST
  route with the capability and without it, and the abilities run through `wp_get_ability()->execute()` where the
  API exists.
