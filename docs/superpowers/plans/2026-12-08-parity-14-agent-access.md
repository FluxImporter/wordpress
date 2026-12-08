# Parity slice 14 — agent access Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [x]`) syntax for tracking.

**Goal:** An AI agent drives imports in the free plugin as in the EmDash plugin: the eight EmDash tools, with the same
names and inputs, as Abilities API abilities (WordPress 6.9+), REST routes with application-password auth, and
`wp flux-importer agent` commands, every one behind `manage_options` and the dry-run-first flow.

**Architecture:** `FluxImporter\Agent\AgentTools` runs every tool over the services the admin uses (`JobRunner`,
the repositories, `FetchRunner`, `StagedFiles`). `ToolCatalog` holds each tool's name, ability name, description,
annotations and input schema; `AgentViews` builds the redacted summaries. `Abilities`, `AgentEndpoint` and
`AgentCommand` are thin surfaces over `AgentTools::call`.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, `@wordpress/env` for the WordPress suite.

**Spec:** `docs/superpowers/specs/2026-12-08-parity-14-agent-access-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- The shared fixtures pass unchanged; `agent-tools.json` comes from emdash PR #135, synced with
  `bin/sync-shared-fixtures.sh <its merge sha>`.
- No database change (version 19 stays). No new admin styles; the only admin change is one origin label.
- Stay out of the AI suggester and the wizard's Map step (Task 18 owns them).
- Plugin works on WordPress 6.5: the Abilities API is used only behind `function_exists('wp_register_ability')`.
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm. wp-env on 8890/8891 only.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp` on WordPress 7.1.5 and on 6.5, `--filter AgentTools` on both suites, WP-CLI
  commands exercised in wp-env, and a REST check with an application password. Actions is off (Ruling 48): the
  results go in the PR body.

## Review Focus

1. **No second write path.** Every write is `JobRunner::create`, `start` or `step`; the agent layer adds refusals,
   never a write of its own (the staged text file aside).
2. **The approval gate.** `start_import` takes only a completed dry run made by `dry_run`; a rolled-back import's dry
   run is `dry_run_used`; `next_batch` advances only agent jobs; agent jobs never run the missing phase.
3. **Access and secrets.** `manage_options` on every surface, checked in the service; no credential, URL, path, token
   or address in any answer.

## Task 1: Spec, plan and fixture

- [x] W4 checked on developer.wordpress.org (spec §2).
- [x] emdash PR #135 adds `docs/shared/fixtures/agent-tools.json`; merged, then synced.
- [x] This plan and the spec, committed on `parity-14-agent-access`.

## Task 2: Failing tests

**Files:** `tests/Unit/Agent/AgentToolsTest.php`, `tests/WordPress/Agent/AgentToolsTest.php`.

- [x] `test_every_emdash_tool_has_a_wordpress_counterpart`, `test_requires_manage_options`: run, see them fail
  (classes missing).

## Task 3: Catalog and views

**Files:** `src/Agent/ToolCatalog.php`, `src/Agent/AgentViews.php`, `src/Agent/AgentError.php`;
`tests/Unit/Agent/ToolCatalogTest.php`, `tests/Unit/Agent/AgentViewsTest.php`.

**Interfaces:** spec §4.

- [x] The eight tools with EmDash's inputs (D6), descriptions adapted to WordPress (D8, D20), annotations (D2).
- [x] Job, step and record summaries (D12-D15), redaction and cut-offs.

## Task 4: The service

**Files:** `src/Agent/AgentTools.php`; `src/Jobs/JobRunner.php` (origin `agent`, `budgetMs`, the `text` source),
`src/Jobs/JobSource.php`, `src/Api/BaseEndpoint.php` (`canManageOptions`).

- [x] `call()`: capability (D5), input validation (D6), dispatch.
- [x] Read tools (D16-D19), `dry_run` (D7-D9), `start_import` (D10), `next_batch` (D11), `import_status` (D13-D14).

## Task 5: Surfaces

**Files:** `src/Agent/Abilities.php`, `src/Api/Endpoints/AgentEndpoint.php`, `src/Cli/AgentCommand.php`,
`src/Plugin.php`; `assets/admin/js/imports/home/jobs/words.js` (the origin label).

- [x] Abilities on their hooks when the API exists (D2); the REST route (D3); the command (D4).

## Task 6: Verify and merge

- [x] The Definition of done on 7.1.5 and 6.5; WP-CLI in wp-env; REST with an application password.
- [x] PR "Parity slice 14: agent access" with the acceptance list; rebase onto origin/main; merge with `--merge`.

## Task 7: Fix round 1 (review I1, Ruling 64; minors)

**Files:** `src/Agent/AgentAccess.php`, `src/Agent/Abilities.php`, `src/Agent/ToolCatalog.php` (`hash()`, object
default), `src/Settings/SettingsSchema.php` (`agent.enabled`), `src/Api/Endpoints/SettingsEndpoint.php` (opt-in,
revoke, the `agent` view), `src/Multisite/SiteLifecycle.php` (the option on uninstall), `src/Agent/AgentTools.php`,
`src/Agent/AgentViews.php`, `src/Cli/AgentCommand.php`; `assets/admin/js/settings/components/AgentAccessPanel.jsx`,
`AdvancedTab.jsx`, `SettingsPage.jsx`, `hooks/useSettings.js`; tests `tests/Unit/Agent/AgentAccessTest.php`,
`SettingsEndpointTest`, `AbilitiesTest`, `AgentToolsTest`, `AgentViewsTest`, `AgentCommandTest`,
`tests/WordPress/Agent/AgentToolsTest.php`, `assets/admin/js/__tests__/AgentAccessPanel.test.jsx`.

- [x] Failing tests first: off → no abilities; on → registered; a catalog hash change → off; the filter overrides;
  6.5 doesn't fatal.
- [x] Agent access (spec D24); minors M1-M6 (spec D25).
- [x] The Definition of done on 7.1.5 and 6.5, the agent tests on 6.9.12, the browser walk of Settings.

