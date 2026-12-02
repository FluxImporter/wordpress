# Parity slice 10 — Gutenberg block layouts Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** a `blocks` mapping on `post_content` fills a synced or registered pattern for each record (template-format.md
§4), with each context escaped (D5) and image placeholders through the media pipeline, plus the `layouts` route and the
two `HtmlTags` carries from slice 9 (N10, N11).

**Architecture:** `BlockLayout` reads the pattern once at job creation; the job keeps it (`stats.layout`).
`Contexts` holds the §4 table and scans a layout (image placeholders, unsupported ones). `PlaceholderFiller` walks the
parsed tree with WordPress's HTML API (`HtmlTags`), replacing placeholders in rich text, links, alt and images, and
`JobRunner` fills each record twice in a real run that writes: lookups only for the provisional plan, then with
downloads. `post_content` holds `serialize_blocks()` of the result, so planning, fingerprints, protection, the journal
and rollback are unchanged. `TemplateValidator::checkSite` checks the pattern and the media limit through
`SiteInterface::layout()`.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, `@wordpress/env` for the WordPress suite,
Playwright for the browser walk.

**Spec:** `docs/superpowers/specs/2026-12-02-parity-10-block-layouts-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- No database version: the layout is kept in the job's `stats` (spec B3).
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm. wp-env on 8892/8893 only.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp`, CI green, `--filter 'Blocks|Placeholder|HtmlTags'` in both suites, and the browser
  walk twice (Default and Midnight): a template with a block layout made through the API, the import run from the
  admin, and the filled post in the block editor at 1280 and 390 px.

## Review Focus

1. **Escaping** (`test_escapes_html_and_comment_close`): markup, `-->` and `{{other}}` in a value are text, and the
   saved post parses into the filled tree.
2. **Nothing downloads in a dry run or for a record that doesn't write.**
3. **The block editor reads a filled post as valid.**

## PRs

1. "Parity slice 10: block layouts": this spec and plan, Tasks 1-6.

## Task 1: Failing tests

**Files:** `tests/WordPress/Blocks/PlaceholderFillerTest.php`, `tests/WordPress/Blocks/BlockLayoutJobTest.php`,
`tests/WordPress/Media/HtmlTagsTest.php`, `tests/WordPress/Template/PortableTextHtmlTest.php`.

- [x] `PlaceholderFillerTest`: `test_escapes_html_and_comment_close`, `test_missing_value_leaves_block_empty_not_placeholder`,
  `test_object_value_fails_not_scalar`, `test_link_context_refuses_javascript_url`,
  `test_image_context_imports_media_and_sets_id_and_class`, `test_unsupported_context_left_as_written`.
- [x] `BlockLayoutJobTest`: `test_synced_pattern_copied_not_referenced`, `test_sixth_image_context_refused`,
  `test_template_example_42_fills_page`.
- [x] N10: 1,000+ edits, a dropped image, then a real image. N11: each of the eight raw-text names unclosed.
- [x] Run them: all fail.

## Task 2: Layouts and contexts

**Files:** `src/Blocks/BlockLayout.php`, `src/Blocks/Contexts.php`, `src/Template/SiteInterface.php`,
`src/Template/WordPressSite.php`, `src/Template/TemplateValidator.php`, `src/Template/TemplateEngine.php`.

- [x] Loading (B2), the context table and scan (B5, B14), `checkSite` (B1) and `jobWarnings` (B14).

## Task 3: Filling

**Files:** `src/Blocks/PlaceholderFiller.php`, `src/Blocks/FillContext.php`, `src/Blocks/FillResult.php`,
`src/Media/HtmlTags.php`.

- [x] Placeholders and values (B4, B6-B9), the block's own HTML walked with `HtmlTags` (`replaceToken`, `token`), the
  output (B11).

## Task 4: The job

**Files:** `src/Jobs/JobRunner.php`.

- [x] `stats.layout` at creation (B3); the two fills around the provisional plan, attachments attached and noted
  (B10, B12).

## Task 5: The route and the carries

**Files:** `src/Api/Endpoints/LayoutsEndpoint.php`, `src/Plugin.php`, `src/Media/HtmlTags.php`,
`src/Template/PortableTextHtml.php`.

- [x] `GET layouts` (B15, `LayoutsEndpointTest`, with `BlockLayout` and `Contexts`); N10 (B16); N11 (B17).

## Task 6: Verification

- [x] Definition of done and the filters; the browser walk twice with the screenshots; open and merge the PR.
- Carried to Task 15: the Map step's "a block layout" picker, which reads `GET layouts`.

## Fix round 1 (review of PR #73; spec B19-B25)

- [x] I2: emdash PR #120 amends template-format.md §4 (Ruling 44): partial image URLs and video covers are unsupported
  contexts, warned at save; nested pattern references stay references.
- [x] RED: `test_empty_optional_parts_are_left_out_as_save_writes_them`, `test_an_image_takes_the_url_of_its_size`,
  `test_a_video_cover_is_not_an_image_context`, `test_scan_lists_partial_urls_and_nested_patterns`,
  `test_pages_through_every_pattern`, `test_lists_partial_urls_and_nested_patterns`,
  `test_partial_urls_and_nested_patterns_are_warned`, the unclosed form-then-style case; the pins
  `test_a_link_that_is_not_an_absolute_web_url_inserts_nothing` (M8) and the cover alt under kses (M2).
- [x] I1 (B20), M1 (B19), M3 (B21), M4 (B25), M6 (B24), M7 (B23), M9 (B22).
- [x] The walk imports a second record without the optional values; both posts open with every block valid. Its first
  run found a dropped media-text image overlapping its alt edit (RED, then fixed).
- Left: M5 (reflection in `cutIncomplete()`, fails safe) and the M10 nits.

