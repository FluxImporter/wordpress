# Parity slice 10 — Gutenberg block layouts: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`),
Task 13, the Global Constraints (owner decisions D4 and D5), `docs/shared/template-format.md` §4 (the `blocks` mapping
type, its placeholders and contexts) and §9, the two-platforms spec's "Gutenberg block layouts" decision, and the
ledger's carries to Task 13 (Task 12 re-review N10, N11).
Predecessor: parity slice 9 (WordPress `45233f5`)

---

## 1. What this slice delivers

A post can be filled from a block layout for each record: `fields.post_content` takes
`{ "type": "blocks", "layout": { "pattern": "<name or wp_block id>" } }`.

- **The layout** is a synced pattern (a `wp_block` post, by its ID in digits) or a registered pattern (`namespace/name`,
  which covers theme patterns). It is read once, when the job is created, and kept on the job.
- **Placeholders** (`{{path}}`) in the contexts of template-format.md §4 are replaced with the record's values, each
  escaped for its context (D5): rich text, links, alt text and images. Images go through the media pipeline of slice 9.
- **The result** is serialized blocks in `post_content`, editable in the block editor like any page. It is
  fingerprinted, compared, protected (`protectEdited`), limited by `updateFields`, journalled and rolled back like any
  field.
- **`GET flux-importer/v1/layouts`** lists the synced and registered patterns with their placeholders, their image
  placeholders and the placeholders the importer leaves as written.
- **Two carries from slice 9** (`HtmlTags` is shared): N10 (core's purge after 1,000 queued edits skipped the tag after
  a removed one) and N11 (an unclosed raw-text element let later markup past the active-content removal).

Out of this slice: the Map step's "a block layout" picker, which needs the wizard (Task 15; carried there), and a page
as a layout (D4: no `layout.page` at launch; the validator refuses the key as any unknown key).

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| B1 | **The site check** (`checkSite`, at job creation, template save and import, dry runs included): `blocks` is no longer `not_supported_yet`. A pattern that doesn't exist is the problem `layout_not_found` at `fields.post_content.layout.pattern` ("Pattern "<pattern>" does not exist"). The layout's image placeholders count with the image and file mappings toward `MAX_MEDIA_MAPPINGS` (5); more is a problem at `fields.post_content.layout.pattern` ("The layout has N image placeholders and the template maps M image and file fields; at most 5 are allowed together"). | Brief ("Image placeholders and the media limit"); template-format.md §4 ("A pattern that doesn't exist refuses the job"). |
| B2 | **Loading** (`BlockLayout::load`): a pattern of only digits is a `wp_block` post that exists and isn't in the Trash (any other status counts: a draft synced pattern is still the author's layout); anything else is a registered pattern, read with `WP_Block_Patterns_Registry::get_registered()` (core applies its block hooks there). The parsed blocks are copied; a synced pattern is never inserted as a `core/block` reference. A `core/block` or `core/pattern` reference *inside* a layout stays a reference (an unsupported context): a shared synced block, such as a newsletter form, keeps working as one, and its own placeholders are not this layout's. | template-format.md §4. |
| B3 | **Kept on the job**: `stats.layout = {pattern, content}`, the layout as `serialize_blocks()` writes it, read once at job creation. Each step parses it once. A real run started from a dry run keeps the dry run's layout, so it writes what the dry run showed (its pattern is still checked to exist, as `start()` checks the site again). | template-format.md §4 ("every record of a job uses the same layout"). |
| B4 | **Placeholders**: `\{\{\s*([^{}]+?)\s*\}\}`, one pass over each context's text; a value is never scanned again, so `{{other}}` in a value is text. The path reads the record as `from` does (`SourcePaths::resolve`). In HTML text a path is read with its character references decoded (`{{R&amp;D}}` is the column `R&D`, as the editor saves it). | template-format.md §4 "Placeholders". |
| B5 | **Contexts** (`Contexts`, checked against `block.json` of WordPress 6.5, 6.9.12 and 7.1.5, §6): rich text is the text inside the attribute's selector element in the block's own HTML (`p`, `h1`-`h6`, `li`, `blockquote` and `cite`, `p` and `cite`, `pre`, `code`, `summary`, `figcaption`, `td` and `th`, `a` and `button`); links are the `href` of an `<a>` inside that rich text, or any `<a>` of `core/button`, `core/image` and `core/media-text`; alt is the `<img alt>` of `core/image` and `core/media-text` and the `alt` attribute of `core/cover`; images are the `<img src>` of `core/image` and `core/media-text` and the `url` attribute of `core/cover`. Everything else (other blocks, other attributes, comments, `className`) is left as written. | template-format.md §4 "Contexts". |
| B6 | **Values** convert as the `text` mapping does (`ValueConverters::text`): a missing path, `null` or blank text inserts nothing (the block stays, empty if the placeholder was all it held); a number or boolean inserts its text; an object or array fails the record with `not_scalar` ("Expected a single value, found an object or array"). Rich text inserts the value HTML-escaped (`&`, `<`, `>`, `"`, `'`, existing references escaped again), so markup and `-->` show as text. | template-format.md §4; D5. |
| B7 | **Links**: the value, trimmed, when it is an absolute `http` or `https` URL with a host, or a `mailto:` address, cleaned as `esc_url_raw()` does; the HTML API escapes it into the attribute. Any other value inserts nothing, with the warning `link_dropped` ("The link "<value>" in <block> is not an absolute http, https or mailto URL; nothing was inserted"). An `href` left empty is removed, as the block's `save()` writes none. | template-format.md §4 "Link". `esc_url()` itself writes `&#038;`, which an attribute would escape again. |
| B8 | **Alt**: each value as text, trimmed; the alt is then escaped into its attribute. Over 1,000 UTF-16 units fails the record with `alt_too_long`, as an `image` mapping's alt. `core/cover` keeps alt in its comment attributes and shows it on its background `<img alt>` (or the `<div>`'s `role="img"` and `aria-label` for a fixed or repeated background); both are written. | template-format.md §4 "Alt text"; cover's `save()`. |
| B9 | **Images**: an image attribute is a context when it holds one placeholder and nothing else (an image is one URL; `https://cdn/{{sku}}.jpg` is left as written and listed as unsupported). The value is normalized (`MediaUrl::normalize`) and obtained as an `image` mapping without `refresh` obtains it, with the block's alt for a new attachment. The block then has what its `save()` writes for that image: `core/image` the `id` attribute, `src` and class `wp-image-<id>`; `core/media-text` `mediaId`, `src` and classes `wp-image-<id>` and `size-<mediaSizeSlug or full>`; `core/cover` `url` and `id`, and its background `src` (or `background-image`) and class `wp-image-<id>`. An empty value, or an image that can't be imported, leaves the block without an image: `core/image` keeps its `<img>` without `src`, `id` or class, the others lose their image element. A failure warns `image_dropped` ("<code>: <url>: <message>"). | template-format.md §4 "Image"; each block's `save()` (6.9.12 `block-library.js`), so the editor reads the block as valid. |
| B10 | **When images download** (slice 9's order, I12): the record is filled first with lookups only (`FillContext::$dryRun`), a miss keeping its remote URL and waiting; the provisional plan runs on that; only a real run whose plan writes fills again with downloads (the parent is the post it updates, a create's post once written, `attach()`), then plans again. A dry run never downloads. A download past the step's budget defers the record (`MediaDeferred`); failures carry across the deferral. Attachments used are noted after the write (`used()`, Ruling 39). | Slice 9 spec I10-I12. |
| B11 | **Output**: `serialize_blocks()` of the filled tree, whose `innerHTML` is kept equal to its `innerContent` text; `parse_blocks()` of it gives the same tree. | template-format.md §4. |
| B12 | **As a field**: `post_content` holds the serialized post, so the fingerprint is of the filled output, and `updateFields`, `protectEdited`, the journal and rollback treat it as any field. | Brief. |
| B13 | **kses**: `RecordWriter` sends `post_content` to `wp_insert_post()` / `wp_update_post()`, which run `wp_filter_post_kses` for a runner without `unfiltered_html` (a schedule runs as the user who armed it). The filled tree survives it: `serialize_blocks()` writes `--`, `<`, `>`, `&` and `"` in attributes as `\u00xx`, so kses's comment handling has nothing to change, and the escaped HTML is what kses allows: kses only rewrites a void tag's `/>` as ` />`, which the editor reads the same (`test_filled_post_survives_kses_for_a_runner_without_unfiltered_html`). `wp_pre_kses_block_attributes` passes each string attribute through `wp_kses`; of the contexts only `core/cover`'s `alt` is free text there, and its `&`, `<` and `>` become references, as when that user saves the block in the editor (§5). | Brief ("check that a serialized block tree survives it"). |
| B14 | **Unsupported placeholders** are listed by `Contexts::scan()`: `jobWarnings()` (template save, import, job creation) warns once per block that holds one ("<block> holds {{a}}, {{b}}, where placeholders are left as written"), and `LayoutsEndpoint` returns them per pattern. | template-format.md §4 ("warns about each placeholder in an unsupported context"). |
| B15 | **`GET flux-importer/v1/layouts`** (`manage_options`, as every route): `{items: [{pattern, title, kind: "synced" \| "unsynced" \| "registered", placeholders, images, unsupported, partialLinks, partialImages, nested}], hasMore, total, cursor?}`, paged (B24), `wp_block` patterns (by title, then ID; `unsynced` when `wp_pattern_sync_status` says so, still usable as a layout) first, then registered ones. | Brief (`LayoutsEndpoint`). |
| B16 | **N10**: `HtmlTags` applies the queued edits (`get_updated_html()`) before it queues a removal or a text replacement once 900 are queued, so core's purge at 1,000 never runs while the token it stands on is removed. | Task 12 re-review N10. |
| B17 | **N11**: when `strip()`'s walk stops at an unfinished token, the HTML from that token to its end is cut, as parse5 reads an unclosed raw-text element, comment or tag to the end of the input; an element of `REMOVED` (all eight raw-text names are) is reported as `removed_markup` like any other. The start is the processor's `bytes_already_parsed`, read from the parent class with `ReflectionProperty` (a missing property reads as null); when it isn't a `<` the field fails `portable_text_failed`. | Task 12 re-review N11. |
| B18 | **Error codes** (lower case, as the others): `not_scalar`, `alt_too_long` and `layout_failed` (the HTML API refused an edit, a guard) fail the record; `link_dropped` and `image_dropped` are warnings; `layout_not_found` refuses the job. Media codes appear inside `image_dropped`'s message, as for images in HTML. | Brief ("Error codes"). |

### Fix round 1 (review of PR #73)

| # | Decision | Why |
| --- | --- | --- |
| B19 | **Partial URLs are warned at save** (M1): `scan()` lists, by block, the placeholders inside a larger link URL (`partialLinks`) and inside a larger image URL (`partialImages`, still in `unsupported` as §4 says). `jobWarnings()` says "<block> has {{sku}} inside a larger link URL; a link placeholder inserts only a whole absolute URL, so it inserts nothing unless its value is one", and for images "... inside a larger image URL; an image placeholder must be the whole URL, so it is left as written" (in place of the generic unsupported warning). `GET layouts` returns both. | Review M1; Ruling 44. |
| B20 | **Optional parts left empty are written as `save()` writes them** (I1): once a block's own HTML is filled, a `figcaption` (`core/image`, `core/table`) or `cite` (`core/quote`, `core/pullquote`) with nothing in it is removed; an empty `core/details` `summary` gets "Details", which `save()` writes for an empty summary on 6.5 and reads back on 6.9; an `<a>` without `href` in `core/image` or `core/media-text` is unwrapped, its image kept. A link in rich text keeps its `<a>` without `href`, which the editor reads as valid (the walk). An image's alt is written only once the image is known to stay, so a dropped media-text image never overlaps its alt edit (found by the walk). | Review I1; core's `save()` in 6.5 and 6.9.12. |
| B21 | **The image's size** (M3): `src` is `wp_get_attachment_image_url(id, sizeSlug)` (`mediaSizeSlug` for media-text, `sizeSlug` for image and cover), or the full-size URL when the block names none, the site has no such size, or the attachment waits for a download. | Review M3. |
| B22 | **A video cover** (`backgroundType: "video"`) is not an image context (M9): its `url` and `<video src>` stay as written and are listed as unsupported. | Review M9; template-format.md §4 (PR #120). |
| B23 | **Nested patterns** (M7, Ruling 44): a `core/block` or `core/pattern` reference stays a reference. `scan()` reads each referenced pattern one level deep (each once, so a cycle can't loop) and lists its placeholders under `nested`; `jobWarnings()` says "Synced pattern 12, used in the layout, holds {{name}}; placeholders inside a nested pattern are not filled". | Review M7; template-format.md §4 (PR #120). |
| B24 | **`GET layouts` is paged** (M6): `limit` (default 100, at most 200) and the `cursor` the last page gave; `total` counts every pattern and `hasMore` says whether more follow. Synced patterns by title then ID, then registered ones by name. A cursor that isn't one reads from the start, as the jobs list does. | Review M6. |
| B25 | **An unclosed removed element before an unclosed raw-text element** (M4): when a removal queued earlier already runs to the end of the input, `cutIncomplete()` returns the updated HTML as the cut (`<p>Intro</p><form><input><style>.x{}` imports as `<p>Intro</p>`). | Review M4. |

## 3. Interfaces

```php
final class BlockLayout {
    /** The layout's parsed blocks. @throws InvalidArgumentException When the pattern doesn't exist. */
    public static function load(string $pattern): array;
    public static function find(string $pattern): ?string;   // its content, or null
}
final class FillContext {
    public function __construct(public readonly int $postId, public readonly ?MediaImporter $media,
        public readonly bool $dryRun) {}
}
final class FillResult {
    public function __construct(public readonly array $blocks, public readonly array $warnings /* {code, message} */,
        public readonly ?array $error /* not_scalar, alt_too_long, layout_failed */, public readonly array $pending = [] /* URLs */,
        public readonly array $attachments = [] /* ids used */) {}
}
final class PlaceholderFiller {
    public function fill(array $blocks, mixed $record, string $format, FillContext $ctx): FillResult;
}
final class Contexts {
    public const PLACEHOLDER = '/\{\{\s*([^{}]+?)\s*\}\}/';
    /** @return array{placeholders: list<string>, images: int, unsupported: array<string, list<string>>} */
    public static function scan(array $blocks): array;
}
// SiteInterface::layout(string $pattern): ?array{images: int, unsupported: array<string, list<string>>}
// HtmlTags::replaceToken(string $html): bool; HtmlTags::token(): ?string; HtmlTags::cutIncomplete(): ?string
```

`$record` is `mixed` rather than the brief's `array`: records arrive in `JsonValue` form, where a JSON object is a
`stdClass`. `FillContext::$media` is nullable: a site without media from URLs drops image placeholders with a warning.
`FillResult` adds `pending` and `attachments` for the two-pass order (B10).

## 4. Errors and warnings

| Code | Where | Effect |
| --- | --- | --- |
| `not_scalar` | a placeholder's value is an object or array | record fails |
| `alt_too_long` | a filled alt over 1,000 characters | record fails |
| `layout_failed` | WordPress's HTML API refuses to replace a rich-text placeholder (a guard; no known input reaches it) | record fails |
| `link_dropped` | a link value that isn't an absolute `http`, `https` or `mailto` URL | warning, nothing inserted |
| `image_dropped` | an image placeholder whose URL is invalid or can't be imported | warning, block without image |
| `layout_not_found` | job creation, `fields.post_content.layout.pattern` | 422 `template_not_runnable` |

## 5. Differences that remain

- **Cover alt under kses.** A runner without `unfiltered_html` gets `&`, `<` and `>` of a `core/cover` alt as
  references in its comment attributes (`Black & Decker` is stored as `Black &amp; Decker`), so the editor may ask to
  recover that block, as when such a user saves it. The page is right: the background `<img alt>` reads
  `Black & Decker`. Image and media-text alt are HTML attributes and are not affected. Pinned by
  `test_a_cover_alt_with_an_ampersand_under_kses_is_kept_as_kses_writes_it` (fix round 1, M2).
- **Partial image and link values.** An image attribute must be one placeholder (B9; template-format.md §4 since
  emdash PR #120); a link inserts the value only when it is a whole URL, so the button of `https://shop/{{sku}}` with
  `sku = 7` points at `https://shop/`, with `link_dropped` on each record. Both are warned when the template is saved
  (B19). Write the whole URL with an expression in the feed or the template's source instead.
- **No EmDash counterpart** yet: EmDash's import asks to re-map a `blocks` mapping (template-format.md §8 item 2).

## 6. Context table check (Step 1)

The §4 table was written against WordPress 6.7.1. `block.json` of the 14 blocks it names was compared on WordPress 6.5,
6.9.12 and 7.1.5 (the CI matrix: the minimum, the pinned version and `latest`). Every attribute keeps its type, source
and selector on all three; the only change is the key `__experimentalRole` becoming `role`, which the importer doesn't
read. `core/cover`'s `url`, `alt` and `id` have no source (comment attributes) on all three, `core/image`'s `url`,
`alt` and `href` and `core/media-text`'s `mediaUrl`, `mediaAlt` and `href` are read from the HTML, and `id` and
`mediaId` are comment attributes. The table needs no change.

## 7. Review focus

1. **Escaping** (D5): `PlaceholderFillerTest::test_escapes_html_and_comment_close` — `<b>x</b>`, `-->` and `{{other}}`
   appear as text, and `parse_blocks(serialize_blocks(...))` equals the filled tree.
2. **Nothing downloads in a dry run or for a record that doesn't write.**
3. **The editor reads a filled block as valid** (the browser walk's block editor screenshots).
