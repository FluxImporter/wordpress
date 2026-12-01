# Parity slice 1 — template format and migration: design

Status: proposed
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`), Task 4
and Decisions P1, P3, P4, P5, P6, P8, P9 and P13; `docs/shared/template-format.md` §1-§7 (emdash `cd40617`, plus the
contract PR of this slice, emdash #81, merged as `04f7a79`); the EmDash pages `emdash/reference/template-format.md` and
`emdash/reference/source-formats.md` (fluximporter-site `0e9ffa1`); EmDash `packages/emdash/src/engine/template.ts`,
`engine/values.ts`, `engine/dates.ts`, `engine/links.ts`, `engine/shape.ts`, `engine/portable-text.ts` (options and
limits only), `sources/readers.ts`, `sources/paths.ts`, `sources/csv.ts`, `sources/json.ts`, `sources/xml.ts`,
`sources/xml-record.ts` (all at emdash `cd40617`); `RECREATE_PROMPT.md` §10-11.
Predecessor: WordPress track Task 3 (JSONata engine, `fabffa3`) and Task 14 (Imports home, `62fd0d0`)

---

## 1. Where this sits

The rewrite stores one "importer" row per import: `source_type`, `source_config` and a free-form `field_mapping`
(`RECREATE_PROMPT.md` §10). EmDash stores templates: one strict JSON object (`template v1`) that both platforms now
share (`template-format.md` §1). This slice moves WordPress onto that format. It is the foundation the other slices
build on: saved sources (slice 3), schedules (4), template files (5), jobs and records (6) and everything after them
take a template.

It lands in two pull requests, because the second one deletes and rewires a large part of the plugin:

- **Part 1, the format.** Validator, engine, value conversions, Luxon formats, filter migration, Portable Text as
  HTML, the four readers and `StepBudget`. Pure PHP plus `wp_kses_post`; nothing in the plugin calls it yet, so the
  plugin's behaviour is unchanged.
- **Part 2, the switch.** `fluximporter_templates` (DB version 6), the migration that turns every importer into a
  template and drops `fluximporter_importers`, the writer that puts a mapped record into WordPress, `templates` and
  `jobs` REST routes, `wp flux-importer import`, and the removal of the old importer screens (P3),
  `ReconciliationService` and the `removed` post status.

## 2. Decisions

Each decision quotes the EmDash behaviour it matches. Line numbers are emdash `cd40617`.

### S1. The validator mirrors `templateShapeProblems`, with WordPress's additions

`TemplateValidator::validate(mixed $template): list<Problem>` runs the checks of `templateShapeProblems`
(`engine/shape.ts:26`) in the same order: the schema (`templateSchema`, `engine/template.ts:355-419`), `__proto__`
keys, path syntax for JSON, JSON Lines and XML (`sources/paths.ts:22`), the 5 image-and-file and 3 `portableText`
caps, `translationOf.locale` against `locale`, `rulesProblems` (`template.ts:1456`), expressions (compiled, never
evaluated) and `checkSource` (`sources/readers.ts:11`). Problems carry EmDash's path (`fields.price`) and zod 4's
messages (`Unrecognized key: "x"`, `Invalid input: expected string, received number`, `Too small: expected string to
have >=1 characters`), checked against zod 4.6.7. Object-level refinements (`Set exactly one of "from" and "expr"`)
run only when the object itself parsed, as zod does.

WordPress's differences, all from `template-format.md`:

- `collection` and `locale` are optional, validated as EmDash defines them when present, and kept (§5).
- `target` is validated as §2 defines it (the shape EmDash checks in `targetSchema`, `template.ts:337-353`). It is
  optional for `validate()`: a template from EmDash has none and is "incomplete", not invalid (§2). `checkSite()`
  refuses a missing `target` with a problem at `target`.
- `fields` keys follow §3. With a `target`, a bare name must be a core field of the entity, `meta:` takes 1-195
  characters, `acf:` 1-196, a registered `<prefix>:` must be registered for the entity, and a whole key is at most 200
  characters. Without a `target` (a template from EmDash), a key passes when it is a valid EmDash field slug or a
  valid WordPress target for some entity, so the EmDash page's templates validate and the re-map step (Task 15) asks
  for targets. `post_name`, `user_nicename` and a term's `slug` are never field keys: the top-level `slug` writes them.
- `"type": "blocks"` is accepted with §4's shape (`layout.pattern`, 1-200 characters, no `from` or `expr`), only for
  `post_content` of a post target. Writing it is slice 10's.
- `taxonomies` keys follow `^[a-z0-9_-]{1,32}$` (§2) and apply only to a post target.
- `publishAt` with a mapped `post_date` or `post_status` is a problem at `publishAt` (§3).
- `unsupported_date_format` (S6) for a date token WordPress doesn't implement.

`checkSite(Template $t): list<Problem>` runs at job creation: `target` present; the post type or taxonomy registered;
each `taxonomies` key a taxonomy registered for the post type; `acf:` only with ACF active; each `<prefix>:` still
registered; `image`, `file` and `reference` mappings refused with `not_supported_yet`, naming the field (P6);
`tz: "site"` needs a valid site timezone. `bylines` and `translationOf` give warnings, not problems (§5, D9).

Templates reach the validator in `JsonValue::decodeTemplate` form (REST bodies, CLI files and saved rows): an object
PHP would read as a list (`{}`, `{"0": "draft", "1": "publish"}`) stays a `stdClass`, so a `map` keyed by numbers is
a record, as zod reads it, and `[]` is still refused where an object is expected. PHP keeps a numeric key such as
`"1"` as the integer 1, so the validator casts keys to strings (as do `checkSite`, the engine, the job runner and the
record writer for field and taxonomy names: a taxonomy may be named `"2024"`), and `map` lookups find key `"1"` from the text `"1"`
or the number 1, as EmDash does. `JsonValue::encode` writes a `stdClass` as an object whatever its keys. Records keep
`JsonValue::decode` form, which the expression engine reads.

`Problem` is `(string $path, string $message, ?string $code = null)`. The brief's two-argument constructor still
works; the code names the machine-readable cases (`unsupported_date_format`, `not_supported_yet`,
`filter_rewrite_needed`).

### S2. `Template` keeps every key it was given

`Template::fromValidated(array $t)` wraps a template that passed `validate()`; `toArray()` returns it unchanged, so
`collection`, `locale`, `bylines` and `translationOf` round-trip (§5 "Ignored and kept"). Defaults are not written
into the stored template (EmDash's `templateForSave` fills `source` and `tz`; WordPress applies the same defaults
when it reads: `source.format` `csv`, `tz` `UTC`). Accessors give the engine typed views.

### S3. The engine is `applyTemplate`, one record at a time

`TemplateEngine::map(Template $t, mixed $record, MapContext $ctx): MappedRecord` follows `applyTemplate`
(`template.ts:800-986`) and `filterRecord` (`template.ts:766-780`):

- The filter runs first. `true` keeps the record; `false` or no result sets `filtered`; anything else fails it with
  `filter_not_boolean`, an evaluation error with `filter_error`, a limit with `expr_limit`.
- The key is read, as text, trimmed: `not_scalar`, `missing_key`, `key_too_long` (256). Then the slug through
  `slugify` (`template.ts:473-482`: NFKD, combining marks removed, lowercase, runs of other characters to `-`, 200
  characters), `empty_slug`. Then `publishAt` as a `date` into a `datetime` target. Then each field, then each
  taxonomy. Every error is collected, in that order, as `{field, code, message}`.
- A path is read with `SourcePaths::resolve` (`sources/paths.ts:61`): a column for CSV, own keys for JSON, child
  elements and `@attributes` for XML, stopping at an array. An `expr` result goes through the same conversion, and no
  result reads as a missing path.
- `MapContext` carries the site timezone (for `tz: "site"`), the clock (`nowMs`, for `publishAt` future-or-past) and
  the job option `publish`.
- `MappedRecord` holds `key`, `slug`, `fields` (target to converted value), `taxonomies` (name to term paths, each
  path `list<string>` joined by the writer; S9), `publishAt` (UTC ISO, or null), `filtered`, `errors` and `warnings`.
  `bylines` and `translationOf` are not read: WordPress ignores them (§5).

### S4. Value conversions are EmDash's, value-to-text included

`ValueConverters` ports `values.ts` (`numberConverter` :114, `booleanConverter` :162, `selectConverter` :219,
`multiSelectConverter` :240, `jsonConverter` :295) and `textConverter` (`template.ts:498`). Numbers become text the
way JavaScript writes them (`JsNumber::toString` from the fork: `1e21` is `"1e+21"`), booleans `"true"` and
`"false"`. `json` parses text with `JsonValue::decode`, refuses text that starts with `{` or `[` or looks like a
number, and caps the value at 1 MiB of JSON. Field rules (`checkRules`) need EmDash's target field snapshot, which
WordPress has no counterpart for, so they don't run; select options are free (no options known), as in a value case
without `target`. `value-cases.json` pins every conversion; its optional `target` is honoured by the test.

### S5. Dates: a `date` mapping writes UTC ISO, or text with `output`

`dateConverter` (`engine/dates.ts:67`) picks its output by the EmDash target type. WordPress fields have no type, so:
a `date` mapping with `output` is written as text, formatted in `tz` with `output` (EmDash's `string`/`text` target);
without `output` it is EmDash's canonical UTC ISO with milliseconds. `publishAt` is always UTC ISO. `post_date` takes
the UTC ISO value and the writer stores `post_date_gmt` from it and `post_date` in the site's timezone.

The rest is `dateConverter` as written: ISO 8601 (`DateTime.fromISO`: calendar, week and ordinal dates, basic and
extended forms, `T` times, fractions, `Z` and `±hh[:mm]` offsets) unless `format`; numbers only with `unix` or
`unixMs`; a local time in a DST gap is `invalid_date`, an overlap takes the earlier instant (`localInstant`,
`dates.ts:26`); a date-only value whose midnight is skipped takes the day's first instant; years outside 0000-9999
fail. Timezones: an IANA name (case-insensitive, as `Intl` reads it), `UTC`/`GMT`, `UTC±h[:mm]`; `local` and
`system` read as UTC, the zone of a Worker.

### S6. Luxon tokens WordPress implements (`LuxonFormat`)

Parsing (`format`) and formatting (`output`) both implement these tokens, with Luxon's meaning and its
case-insensitive, whole-string matching:

| Tokens | Parse | Format |
| --- | --- | --- |
| `y`, `yy`, `yyyy` | 1-6 digits; 2 digits, 61-99 as 19xx and 00-60 as 20xx; 4 digits | year; last 2 digits; padded to 4 |
| `M`, `MM`, `L`, `LL` | 1-2 digits; 2 digits | month, unpadded or padded |
| `MMM`, `MMMM`, `LLL`, `LLLL` | English month name, short or long | the same |
| `d`, `dd` | 1-2 digits; 2 digits | day, unpadded or padded |
| `o`, `ooo` | 1-3 digits; 3 digits | day of the year |
| `E`, `c` | 1 digit (Monday 1) | weekday number |
| `EEE`, `EEEE`, `ccc`, `cccc` | English weekday name, short or long | the same |
| `H`, `HH`, `h`, `hh` | 1-2 digits; 2 digits | hour 0-23; hour 1-12 |
| `a` | `AM`/`PM` | `AM`/`PM` |
| `m`, `mm`, `s`, `ss` | 1-2 digits; 2 digits | unpadded or padded |
| `S`, `SSS` | 1-3 digits; 3 digits | milliseconds |
| `Z`, `ZZ`, `ZZZ` | `+5`, `+05:00`, `+0500` | the same |
| `z` | an IANA zone name | the zone name |
| `X`, `x` | the letter itself, as literal text (case-insensitive), as in Luxon 3.7.2 | Unix seconds; milliseconds |
| `'…'`, `''` | literal text; a quote | the same |

A parsed weekday that disagrees with the date is invalid, as in Luxon. Any other run of ASCII letters (Luxon's macro
tokens `D`…`FFFF`, `G`, `q`, `W`, `k`, `u`, `n`, unknown letters, and over-long runs such as `ddd`) is refused when the
template is validated: problem `unsupported_date_format` at `fields.<name>.format`, `fields.<name>.output` or
`publishAt.format`. EmDash accepts them; the contract PR (emdash #81) records the difference in `template-format.md`
§5. `X` and `x` are output tokens: Luxon's `fromFormat` has no parser for them and reads them as the literal letters,
case-insensitively (`yyyy-MM-dd X` reads `2024-01-02 x`; checked with Luxon 3.7.2), and WordPress does the same.
`unix` and `unixMs` read Unix times. A `format` with no unit token at all (`X`, `'abc'`) reads no date, as in Luxon.

Text without an offset or a zone takes the units its format leaves out (the day of `HH:mm`, the month of `d`) from
"now" in UTC, as EmDash, which reads such text a second time in UTC for its written fields; under a fixed-offset `tz`
it reads it once, in `tz`. A `z` zone in the text follows Luxon's gap and overlap handling; when it names `tz` exactly
as `tz` is written (Luxon compares zone names as written), the wall time Luxon settles on is found in `tz` again, so an
overlap takes its earlier instant. `UTC-0:30` and `-00:30` keep their sign. Formats match ASCII digits only.

### S7. Readers port EmDash's scanners

`ReaderInterface::records(string $path, array $source, array $options): Generator` yields each record keyed by its
`seq` (from 0): the value in `JsonValue::decode` form, or a `ReaderError` (`seq`, `code`, `message`, `fatal`). A
record-level error (`column_count`, `invalid_record`) is not fatal and reading goes on; a source error
(`csv_syntax`, `source_syntax`, `invalid_source`, `unsupported_encoding`, `xml_dtd_not_allowed`) is fatal and ends
the generator. Values are `mixed`, not only arrays: a JSON or JSON Lines record can be any JSON value
(`readers/json-top-level`).

The readers are byte-level ports of `sources/csv.ts:51`, `sources/json.ts` (the `JsonScanner` and `LineScanner`) and
`sources/xml.ts` with `xml-record.ts`, reading the file in 64 KiB chunks: UTF-8 BOM skipped, UTF-16 BOM refused by
the JSON, JSON Lines and XML readers (EmDash's CSV reader only skips a UTF-8 BOM), 4 MiB per record, 1,000 levels of
nesting (above the records for XML, as EmDash's scanner counts, and inside each XML record too, where a deeper record
fails with `invalid_record` and reading goes on: contract §1, Ruling 13; EmDash adopts the record cap later), DTDs
refused, only UTF-8 in an XML declaration. A JSON integer beyond 2^53 is
kept as its source text when the record holds 16 digits in a row (`keepUnsafeIntegers`, `json.ts:45`). CSV takes the
`delimiter` option (P13, default `,`): a source setting, never a template key. `ReaderFactory::for($format)` maps
`csv`, `json`, `jsonl` and `xml`; slice 2 registers `xlsx`.

### S8. Portable Text becomes sanitised HTML (P8, D2)

`PortableTextHtml::convert(string $text, array $options): array{html: ?string, warnings, errors}`:

- `html`: `wp_kses_post`.
- `markdown`: `league/commonmark` 2 (`CommonMarkConverter` with `html_input: allow`, `allow_unsafe_links: false`),
  then `wp_kses_post`.
- `text`: paragraphs split on blank lines, single line breaks as `<br>`, every value escaped with `esc_html`.
- When kses removed markup, the warning `removed_markup` (`PortableTextCode`, `engine/portable-text.ts:84`), or with
  `unknownMarkup: "fail"` the error `unknown_markup`. "Removed" is measured by comparing the tag and attribute
  sequence before and after kses, so whitespace and entity normalisation don't count.
- EmDash's source limits apply (`portable-text.ts:22-34`): 512 KiB per field (128 KiB for Markdown) and 512 KiB per
  record, `portable_text_too_large`. Only text is accepted: a number or boolean fails `not_scalar`
  (`template.ts:559`).
- `baseUrl`, `images` and `imageErrors` are validated and kept. Resolving relative links with `baseUrl` and importing
  images arrive with slice 9; until then image tags stay as written (after kses).

### S9. Taxonomies (P4)

`taxonomyConverter` (`engine/links.ts:162`) splits the value on `separator` (default `,`) into at most 100 trimmed,
distinct items, and in a hierarchical taxonomy each item on `hierarchy` (default `/`) into at most 10 levels of
1-200 characters (`invalid_term_path`). The engine reads `is_taxonomy_hierarchical()` through `MapContext`'s
taxonomy snapshot. The writer (part 2) follows `matchTerm` and `createPath` (`engine/resolve.ts:201-273`, `:432`):
`match: "slug"` finds each level by WordPress slug (`get_term_by('slug')`, which sanitises the segment), `"label"` by
name (exact, then the one equal ignoring case; two are `ambiguous_term`) under the previous level; a missing term
fails `term_not_found` unless `create`, which creates the missing levels in order (`wp_insert_term` with `parent`, and
the segment as slug in slug mode). An existing slug under another parent is `term_path_mismatch`. The record's terms
replace the post's terms of that taxonomy (`wp_set_object_terms`, `$append = false`); an empty value clears them.

### S10. Field targets and the destination-prefix lookup (P1)

A field key resolves to a `FieldTarget`: `core` (a column of `wp_insert_post`, `wp_insert_user` or
`wp_insert_term`), `meta`, `acf` or `prefix`. `DestinationRegistry::prefixes()` returns the registered prefixes,
filterable through `flux_importer/field_prefixes` as `array<string, PrefixedFieldInterface>`; an interface with
`entityTypes(): list<string>` and `write(string $entity, int $id, string $name, mixed $value): void`. Nothing
registers a prefix yet; WooCommerce and others plug in here.

**Meta values** (contract PR, `template-format.md` §3): text as written; a number as its JavaScript text; a boolean
`"1"` or `"0"`; `multiSelect` a list; `json` objects and arrays as PHP arrays, serialised by WordPress, so
`get_post_meta()` returns the structure EmDash holds; `null` deletes the key. `acf:` receives the PHP value through
`update_field()`.

### S11. `publishAt` and the job option `publish` (§3)

A future `publishAt` writes `post_status` `future` with that `post_date`. A past time writes `publish` with that
`post_date` (the post is published now, dated when the source says). An empty one publishes now. `publish: false`
writes new posts as `draft`; a mapped `post_status` overrides both per record; `publishAt` with `publish: false` is
refused at job creation with `invalid_options`. Without `publishAt`, `post_status` or `publish: false`, posts are
written `publish`, as the rewrite did.

### S12. Keys and owners on entries

The key is stored in `_flux_importer_key` (post, user and term meta) and looked up per target: one post type, users,
or one taxonomy, as EmDash's `flux_source_id` is per collection and locale. `rules.owner`, when set, is stored in
`_flux_importer_id`, the meta key the rewrite already used for the importer id, so the importers' entries keep their
owner after migration. `rules.mode`, `updateFields` and `protectEdited` are validated; `create` and `update` modes
are applied by the writer (a skipped record counts as unchanged with a warning); `updateFields`, `protectEdited` and
`missing` take effect with slice 8, which needs the per-record journal of slice 6.

### S13. Step budget (P5)

`StepBudget::seconds()` is 20, or `max_execution_time` minus 8 when that is lower, never under 5. When
`set_time_limit()` works and the limit is 0 or at least 150 s, it is the whole remaining time (a fetch runs in one
step); slice 3 uses that half. Job chunks use `StepBudget::seconds()` in place of `ImportBudget::MAX_EXECUTION_TIME`
(25 s). One evaluation may take up to 1 s (Task 3), so the budget is checked after every record, and a chunk always
handles at least one record.

### S14. The migration (DB version 6)

`Migrator` v6 creates `fluximporter_templates` (`id`, `name`, `description`, `template`, `revision`,
`migration_notes`, `created_at`, `updated_at`), converts each `fluximporter_importers` row with `ImporterMigration`
(below), copies each importer's entry keys (S12) and drops `fluximporter_importers`. It is idempotent: a template
whose id is the importer's id is not written twice, and the drop runs only once every row converted. Every rule it
can't convert becomes a note; nothing is dropped silently. `migration_notes` holds
`{ "importer": "<id>", "notes": [{ "path", "code", "message" }], "filterRewriteNeeded": bool, "original": { …the
importer row… } }`.

While it runs it also:

- Rewrites the keys of the entries a composite-key importer wrote (`a=1`, `b=2` joined by `\x1f`) to the form the
  template's key computes (`1|2`), so the next run finds them. An identity whose parts don't name the key fields in
  order keeps its old form, and a `composite_key_kept` note counts them.
- Notes `shared_target` on each template whose importer shared its target with others, naming the others
  (`"Name" (id)`). Their behaviour is EmDash's: keys are looked up within the target, so the later run updates.
- Moves the importer's posts in the retired `removed` status to `draft`, keeping the key and owner meta, with a
  `removed_posts` note counting them.
- Gives a template whose name is taken the next free `Name (n)`, cut to fit 100 characters with its number; a
  `name_shortened` note says when the importer's name was cut.

The `composite_key_kept` and `removed_posts` notes are saved before the keys and posts they describe change, so a
retry finds the same entries again.

When a template or its notes can't be saved, the run stops with the importers table and the DB version untouched:
it keeps the reason in the `flux_importer_migration_failure` option and shows it in an admin notice to users who can
`manage_options`, and the next load tries again. The reason is logged and the option written when the reason
changes, and at most once an hour while it stays the same, so a failure doesn't write on every request. A run that
finishes clears the option.

### S15. What part 2 removes

The old importer screens (main list, create, edit, run: P3), their PHP controllers and JS bundles, the importer REST
routes (`importers`, `import/prepare`, `import/process`, `import/pause|resume|cancel`, `import/status`,
`import/active`), `ImporterRepository`, `ImporterValidator`, `UniqueFieldResolver`, `ImportEngine`,
`ReconciliationService` and the `removed` post status. Slice 8 replaces reconciliation. The wizard helper routes that
don't read importers (`files`, `detect`, `preview`, `filter-records`, `transforms`, `preview-mapping`, `ai/*`,
`destinations/*`, `settings`) stay until Task 15 replaces them.

The record hooks of slice R that describe the old mapping (`flux_importer/mapped_data`, `map_field_value`,
`is_custom_handler_field`, `handle_custom_field`) retire with it; `<prefix>:` targets (S10) replace custom handler
fields. `before_import`, `after_import`, `find_existing_post`, the record lifecycle actions and the run lifecycle
actions keep firing, with the template array where they passed the mapping.

With them go the `reconciliation.enabled` setting and its switch on the General tab (nothing reads it once
`ReconciliationService` is gone), and Tailwind with its PostCSS config (P12): no remaining screen loads it. The Imports
home's New import button and the Templates tab's Open the wizard button hide until Task 15 brings the wizard
(`links.js` holds `WIZARD_URL = null`), rather than leading to a screen that no longer exists. The `Destination`
classes stay for the destination and field routes the wizard helpers read; nothing calls their `upsert` now.

### S16. Routes and the CLI

- `GET flux-importer/v1/templates`: `{ items, hasMore: false }`, each item the row without `template` (EmDash's
  `TemplateSummary`, `plugin/templates.ts:56`), plus `total`.
- `GET flux-importer/v1/templates/<id>`: the row. `POST flux-importer/v1/templates`: `{ name, description?, template }`,
  refused `invalid_template` (400) with `problems`, `template_too_large` (413, EmDash's `TEMPLATE_TOO_LARGE`: over
  262,144 bytes of JSON, "The template is N bytes of JSON; at most 262144 are allowed"), `name_taken` (409); saved with `check: { problems, warnings }` from
  `checkSite`, as EmDash saves with site problems (`createTemplate`, `plugin/templates.ts:399`). The check runs
  before the save, so a check that throws leaves nothing saved.
- `POST flux-importer/v1/jobs`: `{ templateId, fileId, delimiter?, publish? }`. Refused when the template is invalid,
  `checkSite` has problems, its migration notes ask for a filter rewrite (`filter_rewrite_needed`, P9) or the options
  conflict (`invalid_options`, also a `delimiter` that isn't one byte, or is a line break or `"`). Reads the file, queues the records in chunks and creates the run row.
  `POST flux-importer/v1/jobs/<id>/run` processes the next chunk within the step budget; `GET
  flux-importer/v1/jobs/<id>` reads the row. Slice 6 replaces these with EmDash's jobs.
- `wp flux-importer import --template=<id|file.json> --file=<path> [--delimiter=<c>] [--publish=<bool>]`: a template
  id, a template file (`"format": "fluximporter.template"`) or a bare template, run to the end in one process. A
  template from a file is refused over 262,144 bytes of JSON, and it never overwrites a saved template: it reuses
  the template saved under its name (or `Name (2)`, `Name (3)`, …) only when that holds the same JSON, otherwise it
  saves under the first free one of those names. Each name is cut to fit the REST route's 100 characters with its
  number.
- The Imports home's `listOrNone` reads the paged shape (Ruling 9) and counts from `total` when given.

## 3. The importer conversion

### 3.1 Columns and `source_config`

| Old | Becomes |
| --- | --- |
| `id` | the template id, and `rules.owner` |
| `name`, `description` | `name` (made unique with ` (2)`, ` (3)` …), `description` |
| `entity_type` | `target.entity` (`post` by default) |
| `post_type` column, `field_mapping.post_type` | `target.postType` (the mapping's value wins) |
| `settings.taxonomy` | `target.taxonomy` for a term importer |
| `status`, `settings` (other keys), `unique_field` column | kept in `original`; `unique_field` is read as below |
| `source_type` `file`, `file_type` `csv`/`json`/`xml` | `source.format` |
| `source_type` `csv` | `source.format: "csv"` |
| `source_type` `xml` | `source.format: "xml"` |
| `source_type` `api` | `source.format: "json"`, and a note: URL sources arrive with slice 3, the request settings are in `original` |
| `dataPath`, `data_path` | `source.records` (JSON) |
| `recordPath`, `element_path` (XPath) | `source.records`: `/a/b` and `a/b` of plain element names become `a/b`; anything else (`//`, `*`, predicates, axes, one segment) is a note, and the template has no `records` until it is set |
| `delimiter` | a note carrying the delimiter, a source setting (P13), passed to jobs as `delimiter` |
| `enclosure` other than `"`, `has_header` false | a note: the reader always uses `"` and a header row |
| `file_id` | a note: the job names the file |
| `url`, `method`, `headers`, `query`, `body`, `auth`, `pagination` | in `original`, with the `api` note |
| any other key | a note naming it |

### 3.2 `field_mapping`

| Old | Becomes |
| --- | --- |
| `title_source: "p"` | `fields.post_title` (`name` for terms, `display_name` for users) `{ "type": "text", "from": "p" }`, unless a rule maps that field |
| `content_template` | `fields.post_content` (`description` for terms and users) `{ "type": "text", "expr": … }`: the text between placeholders as string literals, each `{{p}}` as the path of §7.1, joined with `&` (a missing value inserts nothing, as before) |
| `unique_fields: ["a"]`, `unique_field: "a"`, column `unique_field` | `key: { "from": "a" }` |
| `unique_fields: ["a", "b"]` | `key: { "expr": "a & '|' & b" }` and a note; the migration rewrites the keys of the entries written before to that form (S14) |
| `filters`, `filter_logic` | `source.filter` by `FilterMigration` (§7); a `regex` rule or an expression over 4,096 bytes leaves no filter, keeps the rules, and sets `filterRewriteNeeded` (P9, D1) |
| `importer_id` | dropped (it was always the row's own id) |
| `"src": "post_title"`, other core names (`post_*`, `user_*`, `term_*`) | `fields.<core> { "type": "text", "from": "src" }`; `term_name` is `name`, `term_description` `description`, `term_parent` `parent`, `user_*` as listed in §3 |
| `"src": "post_name"`, `user_nicename`, `term_slug` | top-level `slug: { "from": "src" }`, with a note that EmDash's slug rule replaces `sanitize_title` |
| `"src": "meta_k"` | `fields["meta:k"] { "type": "text", "from": "src" }` |
| `"src": "tax_t"` | `taxonomies.t { "from": "src", "match": "label", "create": true }`, and a note that values now split on `,` |
| a core name the entity doesn't have (`user_registered`) or an unknown destination | a note; not converted |
| `{ "field": d, "transform": "trim" }` | `{ "type": "text", "expr": "$trim(P)" }`, note: `$trim` also joins inner whitespace |
| `lowercase`, `uppercase` | `$lowercase(P)`, `$uppercase(P)`, note: Unicode, where `strtolower` was ASCII |
| `absint`, `intval` | `{ "type": "number", "expr": … }` truncating as `(int)` does, note: non-numbers now fail the record |
| `to_bool` | `{ "type": "boolean", "from": "P" }`, note: the default true and false words replace PHP's `(bool)` |
| `strip_tags` or a custom transform | the mapping without the transform, and a note |

A path `P` in an expression is built as §7.1 builds it. For XML sources the dot paths become `/` paths, with a note
that XML records now have the Source formats shape (`@attr`, `#text`), so paths may need a check.

## 4. Testing

Part 1, unit suite:

- `ValueCasesTest::test_value_case`, one case per entry of `value-cases.json`.
- `ReaderCasesTest::test_reader_case`, one per `readers/*.expected.json`.
- `TemplateValidatorTest`: the EmDash page's templates (`tests/Fixtures/templates/emdash-page/`), §2-§4's three
  WordPress examples, unknown keys with paths, `collection`/`locale`/`bylines`/`translationOf` kept,
  `unsupported_date_format`, field targets.
- `FilterMigrationTest`: 30 rules over the 14 operators on §7's 38 kinds of values, `ExpressionCompiler` against
  `RecordFilter::apply`, differing only as §7.3 items 1-3 allow, each warned; `regex` and over-4,096-byte rules.
  Item 3 is warned on every rule that reads `S`, besides the rules §7.3 lists: a top-level array differs there too
  (`not_contains "a"` on `[]`: PHP reads `"Array"`, the expression `"[]"`). The contract's "Warned on" list for item 3
  should say so; until it does, WordPress warns on more rules than it names, never fewer.
- Unit tests for `LuxonFormat`, `TemplateEngine`, `PortableTextHtml`, `SourcePaths`, `StepBudget` and each reader.

Part 2:

- WordPress suite: `RoundTripTest::test_emdash_csv_posts_template_imports_and_runs` (the EmDash posts template
  re-mapped to posts, run through `wp flux-importer import`: terms with hierarchy, created where `create`, `future`
  posts from `publishAt`) and `MigrationTest::test_v5_importer_rows_become_templates`.
- WordPress suite, because they need WordPress to mean anything: `JobsApiTest` (the `templates` and `jobs` routes,
  the runner's refusals, the `filtered` and `failed` counters, a spent budget pausing after each record and resuming
  where it stopped) and `HooksTest` (the frozen hooks in order through a template job, with the template array, a
  `find_existing_post` answer honoured, and a throwing listener ending the job `failed`). `HooksTest` replaces the
  importer-era `ExtensionSurfaceTest`, whose mapping hooks retired.
- Unit tests for `ImporterMigration` and `RecordWriter::metaValue`; `MigratorTest` for the v6 schema.
- `tests/e2e/run.mjs`: Settings, then a template, job and run over REST, the posts it made, and the Imports home's
  tabs and counts.
