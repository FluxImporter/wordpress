# Parity slice 9 — media from URLs: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`),
Task 12 and its 2026-12-01 amendment (the featured image), the Global Constraints, WordPress Rulings 14, 30 and 32 and
the ledger's carries to Task 12; `docs/shared/template-format.md` §3 (`post_thumbnail`) and §5 (`portableText`);
the site page `emdash/guides/media.md` (fluximporter-site `main`); EmDash `engine/media.ts`, `sources/media-fetch.ts`,
`engine/portable-text.ts` (`safeHref`, `imageUrl`, the walker's `image()`), `engine/portable-text-images.ts`,
`engine/batch.ts` (`lookedUpMedia`, the provisional plan) and the spec `2026-10-27-flux-import-m4c-media-design.md`
(emdash `9b35e44`).
Predecessor: parity slice 8 (WordPress `d8cc9ed`)

---

## 1. What this slice delivers

Image and file URLs in a feed become attachments in the Media Library, once, and are reused.

- **`image` and `file` mappings** download each URL through the URL guard within EmDash's limits and the site's
  upload limit, keep only the types EmDash and WordPress both accept, and dedupe identical bytes by SHA-256. The
  value written is the attachment's id.
- **`post_thumbnail`**, the featured image (template-format.md §3): an `image` mapping into it sets the post's
  thumbnail, and an empty value removes it.
- **Images inside HTML and Markdown** (`portableText`, P8): each `<img>` goes through the same pipeline when
  `images` is `"import"` (the default), and its `src` is rewritten to the attachment; `imageErrors` decides what a
  failure does. Relative links and images resolve against `baseUrl` (Ruling 14).
- **Rollback** deletes the attachments an import created when nothing else uses them, and an import's own media no
  longer keeps its created posts as "built on".
- **The P6 refusal** of `image` and `file` is removed (`reference` and `blocks` stay refused until their slices).
- Two carries from slice 8: the missing phase's restart re-checks the post is still a candidate (N1), and the
  schedule dialog reads the templates again on `missing_required` (N5).

Out of this slice: block layouts and their image placeholders (Task 13, which consumes `MediaImporter`), the wizard's
media settings (Task 15), `reference` (Task 14), paging (Task 28).

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| I1 | **Targets.** An `image` or `file` mapping writes an attachment id. It may target `post_thumbnail` (an `image` mapping of a post target only), `meta:<key>`, `acf:<field>` or a prefixed field. Any other core field is a template problem at `fields.<key>.type`: "An image or file mapping writes an attachment id, which "<key>" can't hold: map it to post_thumbnail, or a meta:, acf: or prefixed field". `post_thumbnail` with another type is a problem at `fields.post_thumbnail.type` ("post_thumbnail takes only an image mapping"); on a user or term target it is no core field, so a problem at `fields.post_thumbnail` as any unknown name. A template without a `target` (from EmDash) is not checked here; the re-map step gives it one. | Brief amendment; template-format.md §3. EmDash refuses an image mapping into a field of another type; WordPress has no image field type, so the id-holding targets are the counterpart. |
| I2 | **Values written.** `post_thumbnail`: `set_post_thumbnail()`, or `delete_post_thumbnail()` for an empty value. `meta:`: the id as decimal text, as WordPress keeps `_thumbnail_id`; empty deletes the key. `acf:`: the id as an integer through `update_field()` (ACF's image and file fields store the id). A prefixed field: the integer id. A failed download fails the record, so nothing is written and the featured image stays. | template-format.md §3 ("A failed download … never removes it"); M4c "Failures". |
| I3 | **`post_type_supports($type, 'thumbnail')`** is checked at job creation (`checkSite`), dry runs included: without it, the problem `thumbnail_not_supported` at `fields.post_thumbnail`, and the job is refused (`template_not_runnable`, 422). | Amendment; template-format.md §3. |
| I4 | **Conversion** (`TemplateEngine`, EmDash's `mediaUrlConverter` and `altConverter`): a missing path, `null` or blank text is empty; anything but text fails `not_scalar` ("Expected a URL as text, found a number"); the text is trimmed and normalized (`MediaUrl::normalize`: the fragment dropped, `UrlGuard::parse`, then `%xx` upper-cased and unreserved characters decoded), else `invalid_media_url`. Alt (images only, `from` or `expr`): a scalar as text, trimmed; an object or array `not_scalar`; more than 1,000 UTF-16 units `alt_too_long`; empty is no alt. The record carries `{kind, url, alt, refresh}`, which is what its fingerprint is taken of. | `engine/media.ts`; template-format.md §3 ("an `image` mapping's `alt`"). |
| I5 | **The URL map** (EmDash's media map, per site): each attachment the importer stored keeps, per URL it came from, the meta `_flux_importer_url_<sha256 of the URL, hex>` = `{url, etag, lastModified, jobId, fetchedAt}`. The key names the URL, so a lookup reads the `meta_key` index; WordPress indexes no `meta_value`. A hit is an attachment that still exists outside the Trash; anything else is a miss. A refresh that stores other bytes moves the URL's meta to the new attachment; the old one stays in the library. | Decision asked of this slice ("Dedupe across sites"). Postmeta is per site. |
| I6 | **SHA-256 dedupe.** Every attachment the importer stores keeps `_flux_importer_sha256` (hex). After a download, an attachment with the same hash is reused (it gains the URL's meta) instead of storing the bytes again. This lookup reads `meta_key = '_flux_importer_sha256' AND meta_value = <hex>`: an index range over the importer's own attachments, filtered by value. It runs only after a real download, which costs far more, so it needs no index of its own; a table of our own (a database version) was not worth it for a cold path. Attachments uploaded by hand have no hash and are never reused. | Brief ("stored as meta `_flux_importer_sha256`"); decision asked ("whether it needs an index"). |
| I7 | **Refresh** (`refresh: true`): a real run sends a conditional GET with the stored `ETag` / `Last-Modified` for a URL the map has; `304` keeps the attachment, `200` stores the new bytes (or reuses an attachment with the same hash). At most once per job (the map's `jobId`). A dry run never downloads, so it plans a refresh hit as it is. | M4c "Refresh"; `engine/media.ts` `obtainMedia`. |
| I8 | **Downloads** (`MediaFetcher`): `UrlGuard::check()` and the address pinned on every hop, at most 5 redirects, cURL (`CurlTransport`), no credential; 10 s to the headers, 30 s in all (`MEDIA_LIMITS`), never past the record's deadline (I10); the body streamed to a temporary file and cut once it passes the limit; a `Content-Length` over it refused before the body; an empty body `media_fetch_failed`. | `sources/media-fetch.ts`. |
| I9 | **Upload limit and allowlist.** The limit is `wp_max_upload_size()`, read at job creation and kept on the job (`stats.mediaMaxBytes`, as EmDash's `mediaMaxBytes`). A type is accepted when it is in EmDash's `UPLOAD_ALLOWLIST` (PNG, JPEG, GIF, WebP, AVIF, JPEG XL, `video/`, `audio/`, PDF) and is a value of `get_allowed_mime_types()`: so JPEG XL and `audio/mp4` are refused on a site whose WordPress doesn't list them. An `image` mapping needs `image/*`. The bytes decide the type as in EmDash (`mediaTypeOf`: magic bytes, markup always refused, `video/*`/`audio/*` headers taken when the bytes say nothing, the URL's extension only for no type or `application/octet-stream`); SVG and HTML are never imported. The filename is EmDash's `mediaFilename` (100 characters, the canonical extension). | Decision asked ("Upload limit and allowlist"); `engine/media.ts`, `sources/media-fetch.ts`. |
| I10 | **Time budget.** Downloads happen inside the job's step. A step's media deadline is its start plus its seconds plus 20 s (EmDash's `mediaDeadline`); the lease lasts the step plus 30 s, which leaves 10 s for the write. Before each download but the step's first, at least 5 s must be left, or the record is **deferred**: the step ends before it without saving its row or moving the cursor, and the next step processes it again, reusing what it already stored. A download's total timeout is the least of 30 s and the time left; the step's first download always gets at least 5 s, so every step makes progress. One file is downloaded at a time. On Linux, PHP's `max_execution_time` counts CPU time, which waiting on the network doesn't use; generating an image's sizes does (§5). | Decision asked ("Time budget"); `engine/media.ts` `MEDIA_MIN_LEFT_MS`, M4c "Deadline and deferral". |
| I11 | **Storing** (`MediaImporter::fromUrl`): `media_handle_sideload()` (WordPress's own type check, image sizes and upload hooks), with the job's creator as author. The post is the parent: an update's at download, a create's once its write landed (`MediaImporter::attach`, for the job's own new attachments still without one). A new image attachment takes the mapped alt as `_wp_attachment_image_alt`; a reused one keeps its own. Each new attachment is journalled at the record's seq (`Journal::attachment`) before anything else, so a rollback finds it however the record ends. A sideload error is `media_upload_failed` with WordPress's message; an uploads folder WordPress reports unusable fails the job `media_config`. | M4c "Upload path", "Orphans"; slice 7 R8. |
| I12 | **When downloads happen** (EmDash's order): every record's media is looked up first, without the network (`UrlGuard::checkWithoutDns`, the URL map). A **provisional plan** counts each miss, and in a real run each refresh hit not yet refreshed by the job, as a change (`new media from <url>`). Only a record whose plan writes (`create` or `update`) downloads: field media first, then HTML images in document order, stopping at the first field failure. Then the **final plan** with the attachment ids, and the write. A dry run stops after the provisional plan and downloads nothing. | `engine/batch.ts` `lookedUpMedia`, `decideRecord`; M4c "Dry run", "Batch integration". |
| I13 | **Comparison.** A media mapping compares the attachment id the entity holds (`_thumbnail_id`, the meta value, ACF's raw value, as an integer; none is null) with the resolved id; a miss is always a change. Changes show `{field, before: <id>, after: <id> \| "new media from <url>"}`. An unchanged feed's fingerprint skips the comparison, as every field's does (J9). Alt is not compared: a featured image or an id in meta has no alt of its own use (§5). | M4c "Diff and writes", adapted. |
| I14 | **Images in HTML** (`PortableTextHtml`, before kses): `<img>` reads `src`, or `data-src` when `src` is empty or a `data:` URL, resolved against `baseUrl` (protocol-relative takes its scheme, else `https:`) and normalized. One that can't be: `image_dropped` "invalid_media_url: <url>: <reason>" (the image left out), or with `imageErrors: "fail"` the error `invalid_media_url`. `images: "skip"` leaves every image out. Alt longer than 1,000 characters is cut (`alt_truncated`). A record keeps at most 50 distinct image URLs over its `portableText` fields; the rest are dropped (`image_dropped`) or fail `portable_text_limit`. At resolution (`HtmlImages`) each distinct URL is an `image` request with the first image's alt; a stored one gets `src` = `wp_get_attachment_url()` and the class `wp-image-<id>`; a failure leaves the image out with `image_dropped` "<code>: <url>: <message>", or fails the record with its code when a field using it says `"fail"`. | `engine/portable-text.ts` `image()`, `imageUrl`; `portable-text-images.ts`; `template.ts` `limitPortableText`. |
| I15 | **Relative links** (Ruling 14): an `<a href>` that is relative resolves against `baseUrl`; protocol-relative takes the base's scheme (or `https:`); a `#fragment` stays. Without `baseUrl` a relative link keeps its text and loses its address, with `link_dropped` "Kept the text of <n> links without the address: a relative address needs the mapping's baseUrl". Absolute links stay as kses leaves them. | `engine/portable-text.ts` `safeHref`. |
| I16 | **Journal and rollback** (Rulings 30, 32). A `post_thumbnail` mapping journals `_thumbnail_id`, so `updateFields`, `protectEdited` and a rollback treat it as any field; a rollback puts the previous thumbnail back. A created attachment is deleted when nothing outside the rollback's own posts uses it: a featured image of another post (`_thumbnail_id`), another post's content (`wp-image-<id>`, the file path, a block's `"id":<id>`), the template's own media meta keys on other entities, WooCommerce's `_product_image_gallery`, a term's `thumbnail_id`, the site icon, site logo or custom logo, or a parent that isn't one of the rollback's posts. The rollback's posts are those it deletes or restores (planned, in a dry rollback, so its count matches the real one: a restored post never held the new attachment). | Ledger carries (core Minor 7, the dry count); Task 10 report concern 2. |
| I17 | **Built on.** A created post's children that are attachments the same import journalled are not "built on": the post goes to the Trash and the attachment is deleted. | Ledger carry; Task 10 re-review out-of-scope 2. |
| I18 | **Missing phase restart** (Task 11 N1): a `writing` row whose post a later job of the same owner has written since (`_flux_importer_job` later than this job), or whose owner is no longer the template's, is `missing_unverified` (EmDash's `isCandidate` check in `settleWriting`), never trashed. | Task 11 re-review N1. |
| I19 | **Schedule dialog** (Task 11 N5): `missing_required` reloads the templates list, so the select shows; the copy says "…then save and switch the schedule on". | Task 11 re-review N5. |
| I20 | **Error codes** are EmDash's, lower case: `invalid_media_url`, `media_blocked`, `media_fetch_failed`, `media_http_error`, `media_too_large`, `media_type_not_allowed`, `media_upload_failed`, `alt_too_long`, `media_config`; for HTML `image_dropped`, `alt_truncated`, `link_dropped`, `portable_text_limit`. WordPress adds `thumbnail_not_supported`. | Decision asked ("Error codes"). |

## 3. Interfaces

```php
final class MediaResult {
    public function __construct(public readonly ?int $attachmentId, public readonly ?string $url,
        public readonly ?array $warning /* {code, message} */, public readonly ?array $notice = null) {}
}
final class MediaImporter {
    public const DEADLINE_GRACE_SECONDS = 20.0, MIN_LEFT_SECONDS = 5.0;
    /** The job's settings for the step: its id, journal, author, upload limit and media deadline. */
    public function session(int $jobId, bool $journaled, int $authorId, int $maxBytes, float $deadline,
        bool $dryRun = false): self;
    public function carry(int $seq, array $failed): void;              // a deferred record's failed downloads
    public function at(int $seq): void;                                  // the record whose media follow
    /** The URL map, without the network: the attachment, or why the URL can't be used (`media_blocked`, a type the
     *  mapping refuses). */
    public function lookup(string $url, string $kind = 'image'): MediaResult;
    /** A real run's download (or reuse). @throws MediaDeferred, MediaConfigError */
    public function fromUrl(string $url, ?string $alt, bool $refresh, int $parentPostId, string $kind = 'image'): MediaResult;
    public function refreshedByJob(string $url): bool;
    public function attach(int $attachmentId, int $postId): void;       // the job's own new attachment, parentless
    public function used(int $attachmentId): void;                       // a written record uses it (one row, N1)
}
/** WordPress's HTML API, plus removing what it stands on: a void or raw-text tag, an image (else its sources), an
 *  element with its content. `removable()` checks a span holds exactly the tag. */
final class HtmlTags extends WP_HTML_Tag_Processor {
    removeTag(): bool; removeImage(): bool; removeElement(bool $nested): bool; text(string $name): string;
    static removable(string $html, int $start, int $length, string $tag, bool $closer = false): ?int;
}
final class MediaDeferred extends RuntimeException { public readonly array $failed; }  // url => {code, message}, ≤ 50
final class HtmlImages {
    static urls(string $html): array;                              // url => alt of its first image, in order
    static rewrite(string $html, array $stored /* url => {id, src} */, array $dropped /* url => true */,
        int &$unremoved = 0): string;
}
/** One record's media: its image/file fields and the distinct images of its portableText fields. */
final class RecordMedia {
    public const MAX_IMAGES = 50;
    static of(Template $t, MappedRecord $m): ?self;                // null when the record has no media
    lookup(MediaImporter $media, bool $dryRun): void;              // the URL map; misses become pending
    waiting(): bool;                                               // anything left to download
    obtain(MediaImporter $media, int $parentPostId): bool;         // downloads; false when the record failed
    attachTo(MediaImporter $media, int $postId): void;             // parents the created post's new attachments
    usedBy(MediaImporter $media): void;                            // after a write: notes each attachment it uses
}
final class MediaUrl { static normalize(string $url): string; static resolve(string $ref, ?string $base): ?string }
final class MediaTypes { static of(string $path, ?string $type, string $url): array; static problem(…): ?string;
    static filename(string $url, string $mime): string }
// Journal::attachments(int $jobId, ?array $ids = null): list<int> — the job's created attachments (built-on, I17).
```

## 4. Errors and warnings

| Code | Where | Effect |
| --- | --- | --- |
| `invalid_media_url`, `alt_too_long`, `not_scalar` | conversion of an `image` or `file` mapping | record fails |
| `media_blocked`, `media_fetch_failed`, `media_http_error`, `media_too_large`, `media_type_not_allowed`, `media_upload_failed` | lookup or download of a field's media | record fails, nothing written |
| `image_dropped` | an HTML image left out (`imageErrors: "drop"`) | warning |
| any media code, `invalid_media_url`, `portable_text_limit` | an HTML image with `imageErrors: "fail"` | record fails |
| `alt_truncated`, `link_dropped` | HTML conversion (`srcset`, `sizes` and `data-src` are removed from each image) | warning |
| `thumbnail_not_set` | `set_post_thumbnail()` refused a stored attachment | warning |
| `media_config` | the uploads folder can't be written | job fails |
| `thumbnail_not_supported` | job creation, `fields.post_thumbnail` | 422 `template_not_runnable` |
| `attachment_in_use` | rollback of an attachment something uses | kept |

## 5. Differences from EmDash that remain

- **Alt per use.** EmDash keeps alt in each field value and compares it; a WordPress featured image or meta id has
  none, so alt only becomes a new attachment's `_wp_attachment_image_alt`, and an alt change alone is no change. In
  HTML each `<img>` keeps its own `alt`.
- **The URL map lives on the attachment** (postmeta), not in a store of its own; deleting the attachment forgets it.
- **Dedupe is the importer's own**: EmDash's upload dedupes against the whole library by SHA-1; WordPress has no such
  check, so only attachments the importer stored are reused.
- **Rollback deletes media** the import created when nothing else uses them (slice 7 R8); EmDash keeps them and lists
  them. A post the rollback moved to the Trash loses such an attachment, so restoring it from the Trash shows no image.
- **No `newMedia` list** on record rows: the change's `after` names the URL (`new media from <url>`).
- **Image sizes.** `media_handle_sideload()` generates every registered size in the step; a very large image can take
  seconds of CPU, which counts toward `max_execution_time`. The step checks its budget before each download.
- **Markup.** WordPress keeps HTML, so images inside `<pre>` or `<figcaption>`, and absolute links of other schemes, are
  left to kses rather than dropped with EmDash's warnings.
- **Usage check scope.** Meta written by plugins under other keys than the template's media targets and the listed
  ones (and serialized galleries other than WooCommerce's) are not searched; the check scans `post_content` once per
  attachment.

## 6. Review focus

1. **Nothing downloads in a dry run, or for an unchanged record**:
   `ThumbnailTest::test_unchanged_image_keeps_thumbnail_without_download`.
2. **A failed download never removes what the entity has**: `MediaImporterTest`, `ThumbnailTest`.
3. **Rollback deletes only the import's own, unused attachments**, and still trashes the posts it created.
4. **The production guard holds for media**: `MediaImporterTest::test_refuses_private_host_in_production`.

## 7. Fix round 1

The review's four Important findings, and the minors taken:

- **I1, image sources before the sanitiser.** `PortableTextHtml` settles links and images on the HTML as written
  (Markdown after rendering), with WordPress's HTML API, and only then runs `wp_kses_post`. An image's source is `src`;
  for an empty or `data:` one, `data-src` or `data-lazy-src`; else the widest `srcset` candidate (`srcset`,
  `data-srcset`, `data-lazy-srcset`). The others are removed on purpose, so they raise no `removed_markup`. Both
  rewrites (here and `HtmlImages` after the downloads) use the HTML API (M1).
- **I2, failures carried across a deferral.** `MediaDeferred` carries the step's failed downloads (at most 50); the job
  keeps them in `stats.mediaCarried` with the record's seq, and the next step's session fails them again for that
  record without a download (EmDash's `e.failed`).
- **I3, tracked before sizes.** A new attachment is stored with `wp_handle_sideload()` and `wp_insert_attachment()`,
  then journalled, hashed and mapped, and only then are its sizes made, under `_flux_importer_sizes` (`running`). A
  crash there leaves a tracked attachment; the next use finds `running` and writes only its dimensions, so a
  repeatable crash can't add copies. A download past the step's deadline (not the step's first) defers its record
  after tracking (`pending`), and the next step makes the sizes as it reuses the attachment. Temporary files older
  than an hour are swept at each session (M10).
- **I4, Ruling 39.** A real job that reuses an attachment it did not create adds `_flux_importer_used_by_job`; a
  rollback never deletes an attachment another import used ("Used by import N; it is kept").
- **M2.** Downloads stop at the first image whose failure fails the record.
- **M3.** The hash is also in the meta key (`_flux_importer_sha256_<hex>`): the dedupe is one index probe.
- **M4.** The media deadline counts from the step's start, as the lease does.
- **M5.** `flux_importer/attachment_in_use` lets a plugin keep an attachment; gallery ids (`[gallery ids="…"]`,
  `"ids":[…]`) and the path without its extension (sized copies) count as uses.
- **M6.** The rollback dialog says images and files are deleted for good.
- **M8.** I18's owner clause is coded: an unmarked post another template owns now is `missing_unverified`.
- **M9.** Tests: the streaming cap without `Content-Length`, a redirect to a refused address, `updateFields` and
  `protectEdited` on `post_thumbnail`, and temporary files after failures.

Deferred: M7 (alt counted in code points in HTML, UTF-16 units in mappings); M5's prefixed targets and other
plugins' meta beyond the filter, and trashing under `MEDIA_TRASH`; M11's cross-step cache of other records' failures;
attachments the slice-9 build stored before the hash key, which the bytes dedupe no longer finds (their URL map
still does); no release carried that build.

## 8. Fix round 2

The re-review's two Important findings, and the minors taken:

- **N1, bounded reuse rows.** `_flux_importer_used_by_job` is written when a job writes a record that uses an
  attachment the importer stored and the job did not create (after the write, beside `attachTo()`), never at lookup,
  and only while the attachment has no such row: one row at most. A rollback keeps an attachment with a row naming
  another job, so Ruling 39 holds, and a later run that wrote nothing leaves the original import free to delete its
  own unused images.
- **N2, active content first.** Before links and images are read, `PortableTextHtml` removes EmDash's `REMOVED`
  elements (`script`, `style`, `noscript`, `template`, `iframe`, `frame`, `object`, `embed`, `video`, `audio`,
  `canvas`, `svg`, `math`, `form`, `input`, `button`, `select`, `textarea`, `link`, `meta`, `base`, `noembed`,
  `noframes`, `xmp`, `plaintext`, `title`) with everything inside them, reported as `removed_markup` as EmDash
  reports them. A lazy image's `<noscript>` fallback no longer shows it twice, and an image inside `<script>`,
  `<style>` or `<iframe>` no longer escapes `images: "skip"`. An element without a closer takes the rest of the HTML.
  After `wp_kses_post`, any `<img>` whose `src` the pass did not write is removed (`image_dropped`, "Left out N image
  the importer did not read").
- **N3.** `HtmlTags` removes a span only when it reads as exactly the tag it stands on (`removable()`: the 6.5 and
  later span ends, then a re-parse). When it doesn't, an image loses its sources instead (`image_dropped`, "Removed
  the source of N image: WordPress's HTML API could not remove the tag"), and active content fails the field
  (`portable_text_failed`). CI also runs the real-WordPress suite on `latest`.
- **N4.** A size run cut short (`running`) is tried once more with core's `wp_update_image_subsizes()`, which resumes
  from the metadata WordPress saved (`retrying`). Only a second cut leaves the image without sizes: it keeps
  WordPress's metadata (sizes made, `original_image`), with its dimensions added, and the record warns
  `media_sizes_skipped`.
- **N6.** A filter return that isn't an array is ignored: the list the importer found stands.
- **N8.** `srcset` is read as the HTML standard reads it: a URL is a run of non-space characters and may hold commas.
- **N9.** A new attachment takes the IPTC/EXIF title and caption as `media_handle_sideload()` gave it, and its upload
  goes in the month folder of the post it belongs to.

Deferred: N5 (the pre-size check is `clock() > deadline`, so sizes started just before it can run past the lease);
N7 (the deferral carries the step's whole failure cache, oldest first, rather than the record's own, and
`stats.mediaCarried` is not cleared); a `pending` attachment reused with under 5 s left is written without
metadata until a later use (N4's related note).
