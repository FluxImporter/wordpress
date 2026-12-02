# Parity slice 9 — media from URLs Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** EmDash's media from URLs on WordPress: `image` and `file` mappings, the featured image (`post_thumbnail`),
images inside `portableText` HTML, and their rollback, with the two carries from slice 8.

**Architecture:** `TemplateEngine` turns an `image` or `file` mapping into a request (`{kind, url, alt, refresh}`) and
`PortableTextHtml` resolves links and image URLs against `baseUrl`. `MediaImporter` keeps the URL map and the SHA-256
dedupe in attachment meta and downloads through `MediaFetcher` (the URL guard and cURL transport of slice 3).
`RecordMedia` looks a record's media up, `JobRunner` plans it provisionally, downloads only for a record that writes,
plans again and writes the ids; `HtmlImages` rewrites `<img>`. `Revert` deletes the import's unused attachments.

**Tech Stack:** PHP 8.1+, PHPUnit 10, PHPStan level 8, Itineris PHPCS, React with `@wordpress/components`,
`@wordpress/env` for the WordPress suite, Playwright for the browser walk.

**Spec:** `docs/superpowers/specs/2026-12-02-parity-09-media-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- No database version: the URL map and the hash are attachment meta (spec I5, I6).
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm. wp-env on 8892/8893 only.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp`, CI green, `--filter 'Media|HtmlImages|Thumbnail'` in both suites, and the browser
  walk twice (Default and Midnight) with an import that brings an image and a featured image, then its rollback.

## Review Focus

1. **Nothing downloads in a dry run or for an unchanged record** (`test_unchanged_image_keeps_thumbnail_without_download`).
2. **A failed download never removes what the entity has.**
3. **Rollback deletes only the import's own unused attachments**, and still trashes its created posts.

## PRs

1. "Parity slice 9: media from URLs": this spec and plan, Tasks 1-7.

## Task 1: Failing tests

**Files:** `tests/WordPress/Media/MediaImporterTest.php`, `tests/WordPress/Media/HtmlImagesTest.php`,
`tests/WordPress/Media/ThumbnailTest.php`, `tests/Support/MediaServer.php`.

- [x] `MediaImporterTest`: `test_dedupes_by_hash_across_urls`, `test_refresh_downloads_again`,
  `test_refuses_type_outside_allowlist`, `test_refuses_private_host_in_production`, `test_too_large_refused`.
- [x] `HtmlImagesTest`: `test_img_src_imported_and_rewritten`, `test_image_errors_drop_or_fail`.
- [x] `ThumbnailTest`: `test_image_mapping_sets_post_thumbnail`, `test_empty_value_removes_thumbnail`,
  `test_non_image_type_on_post_thumbnail_refused`, `test_post_type_without_thumbnail_support_refused`,
  `test_rollback_restores_previous_thumbnail`, `test_unchanged_image_keeps_thumbnail_without_download`.
- [x] Run them: all fail.

## Task 2: Template layer

**Files:** `src/Template/FieldTarget.php`, `src/Template/TemplateValidator.php`, `src/Template/SiteInterface.php`,
`src/Template/WordPressSite.php`, `src/Template/TemplateEngine.php`, `src/Template/PortableTextHtml.php`,
`src/Template/MappedRecord.php`, `src/Media/MediaUrl.php`.

- [x] `post_thumbnail` a core post field; the target rules and `thumbnail_not_supported` (spec I1, I3); P6 kept for
  `reference` and `blocks` only.
- [x] The conversion of `image` and `file` (I4); links and images in HTML against `baseUrl`, `images`, `imageErrors`,
  alt and the 50-image cap (I14, I15).

## Task 3: Fetching and storing

**Files:** `src/Media/MediaFetcher.php`, `src/Media/MediaTypes.php`, `src/Media/MediaError.php`,
`src/Media/MediaDeferred.php`, `src/Media/MediaConfigError.php`, `src/Media/MediaResult.php`,
`src/Media/MediaImporter.php`.

- [x] The guarded download, limits and timeouts (I8); sniffing, the allowlist and filenames (I9); the URL map, the
  hash dedupe, refresh, sideload, alt, journal and parent (I5-I7, I11); the deadline and deferral (I10).

## Task 4: Planning and writing

**Files:** `src/Media/RecordMedia.php`, `src/Media/HtmlImages.php`, `src/Jobs/RecordPlanner.php`,
`src/Importer/RecordWriter.php`, `src/Jobs/JobRunner.php`, `src/Jobs/EntitySnapshot.php`, `src/Plugin.php`.

- [x] Lookups, the provisional plan, downloads, the final plan (I12); comparisons and changes (I13); the thumbnail
  and id writes (I2); `_thumbnail_id` journalled (I16); `stats.mediaMaxBytes`; deferral in the step loop.

## Task 5: Rollback and the carries

**Files:** `src/Jobs/Revert.php`, `src/Jobs/Missing.php`, `assets/admin/js/imports/home/schedules/`.

- [x] The attachment usage check and the dry count (I16); built-on (I17); N1 (I18) with a test in
  `MissingRepairTest`; N5 (I19) with its Jest test.

## Task 6: Unit tests

**Files:** `tests/Unit/Media/`, `tests/Unit/Template/`.

- [x] `MediaUrlTest`, `MediaTypesTest`, `HtmlImagesTest` (rewriting), `MediaResultTest`, the engine's conversion, the
  validator's targets, `PortableTextHtml`'s links and images.

## Task 7: Verification

- [x] Definition of done and the filters; the browser walk twice with the media import, its rollback and the
  screenshots; open and merge the PR.
