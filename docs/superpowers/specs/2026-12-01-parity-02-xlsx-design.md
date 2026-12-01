# Parity slice 2 — XLSX source: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`), Task 5
and the Global Constraints' limits table; `docs/shared/template-format.md` §1 (source formats are those of the Source
formats page); the EmDash page `emdash/reference/source-formats.md` "XLSX" (fluximporter-site `main`); the shared reader
fixtures `docs/shared/fixtures/readers/xlsx-*` (emdash #91); EmDash `packages/emdash/src/sources/xlsx.ts`,
`sources/xlsx-workbook.ts`, `sources/zip.ts`, `sources/xml.ts`, `sources/xml-record.ts` and `plugin/xlsx.ts` (all at
emdash `d9cc9e8`); the M3d design `docs/superpowers/specs/2026-10-27-flux-import-m3d-xlsx-design.md` (emdash).
Predecessor: parity slice 1 (WordPress `a3cb4e7`)

---

## 1. What this slice delivers

`ReaderFactory::for('xlsx')` returns `XlsxReader`, which reads one sheet of an `.xlsx` workbook into the records EmDash
reads from the same workbook: EmDash converts the sheet to JSON Lines at job creation and the job reads them with its
JSON Lines reader (`plugin/xlsx.ts:117-171`, `sources/readers.ts:51`). `source.sheet` and `source.headerRow`, which the
validator has accepted since slice 1, now choose what is read. A job of an XLSX template reads the workbook, adds the
conversion's warnings to the job's, and refuses a workbook over its limit with `too_large` (413).

The shared fixtures `readers/xlsx-*.xlsx` pin the records, header names and warnings; `ReaderCasesTest` reads each one.

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| X1 | **No library.** The zip directory, the inflating and the sheet conversion are the plugin's own (`src/Sources/Readers/Xlsx/`). No PhpSpreadsheet. | The plan's acceptance; PhpSpreadsheet loads whole workbooks into memory and brings a dozen packages. |
| X2 | **The zip directory is read by the plugin**, as EmDash's `ZipArchive.open` reads it (`zip.ts:54-133`): the workbook (at most 10 MiB) is read into memory, the end record and the central directory are parsed, and every refusal (an OLE file, ZIP64, split archives, truncation, encryption, other methods, a part over its cap, a ratio over 200) is decided there, the same way whichever inflater runs. Entry names are normalised (`\` to `/`), names with `..` or a leading `/` are ignored, and the first of two equal names wins. | One reading of the archive, so the two inflaters below can't disagree about what is refused. |
| X3 | **Inflating: `ZipArchive`, else zlib.** With `ext-zip`, a part is streamed with `ZipArchive::getStreamIndex` (PHP 8.2+) or `getStream` (8.1). Without it, the plugin inflates the part itself with zlib's incremental `inflate_init(ZLIB_ENCODING_RAW)`/`inflate_add`, feeding 4 KiB at a time. **This differs from the plan**, which names WordPress's bundled PclZip as the fallback: PclZip can only read an entry whole, with one `gzinflate()` call that has no output cap, so a part whose header lies about its size would be inflated in full before any check (a 10 MiB deflate stream can hold about 10 GiB). PclZip needs zlib too, so the fallback runs on every host PclZip would. Neither extension: `invalid_source` saying so. | The 100 MiB cap must hold while inflating, not only in the headers. |
| X4 | **Caps while inflating.** Each part is read in chunks; once more bytes arrive than the directory declared, or the stream ends short of it, the part is refused (`zip.ts:184-197`). The declared size is already at most the part's cap. | EmDash's checks, on both inflaters. |
| X5 | **XML through `XMLReader`**, reading each part from a stream wrapper (`flux-importer-xlsx-part://`) over the inflated chunks, so only the current row is held in memory. Options: `LIBXML_NONET` only; never `LIBXML_NOENT`, `LIBXML_DTDLOAD`, `LIBXML_DTDATTR` or `LIBXML_PARSEHUGE`. Any `<!DOCTYPE>` refuses the part. A UTF-16 byte-order mark or an XML declaration naming another encoding than UTF-8/ASCII refuses it (`xml.ts:370-381`). | libxml is fast and bounded; external entities and DTDs never load. EmDash refuses only a DOCTYPE with an internal subset; Excel never writes one, so refusing all is safer at no cost. |
| X6 | **Elements as EmDash parses them.** Elements are matched by their qualified names along the path (`worksheet/sheetData/row`, `sst/si`, …) with EmDash's rules (`xml.ts:283-366`): the root must be the path's first name, a part whose parents are missing has no elements when the part is optional (sheets, styles), and each element becomes EmDash's record value (`xml-record.ts:53-64`): attributes as `@name`, children by name (repeats as lists), `#text` when not empty, a leaf element its text. Comments and processing instructions are ignored and CDATA is text. | `xlsx.ts` and `xlsx-workbook.ts` read those shapes; matching them lets the port follow EmDash line for line. |
| X7 | **Values, rows and headers are EmDash's** (`xlsx.ts:102-249`): every cell type, `_xHHHH_` escapes, rich text without phonetic runs, cells placed by `r` or after the previous one, rows by `r` or after the previous one, rows without values skipped, cells right of the header ignored, `column_<letter>` and `_2` renames, `_row` unless a header has that name, and the four warnings with EmDash's wording. The 1900 system repeats Excel's leap-year bug; serial 60, negative serials and years after 9999 are unreadable. | The acceptance list and the fixtures. |
| X8 | **A record is EmDash's JSON line, decoded as JSON Lines.** The reader writes each row as the JSON text EmDash writes (`xlsx.ts:278-279`) and decodes it with the JSON Lines reader's `JsonScanner::parseRecord`, so numbers decode exactly as on EmDash (a 20-digit integer stays text, `-0` is `0`). The keys are then put in JavaScript's order: names that are array indexes (`2026`) first, ascending, then the rest in column order. | EmDash's records are JavaScript objects, and the order shows in `$keys()` and `$string()`. |
| X9 | **Limits** (below), with EmDash's values. A workbook over its limit and a conversion over the source limit are `too_large` (413), as EmDash's `TOO_LARGE`; every workbook problem is `invalid_source` (422). | `plugin/xlsx.ts:62-91`, `:129-152`. |
| X10 | **Shared strings are packed**: one string holding them all and an offset per string, so a million strings cost about 16 MB of offsets (a packed PHP array of ints) on top of their text, not a PHP string each. | PHP spends about 56 bytes on each small string; EmDash's limits would otherwise need about 100 MB on PHP. |
| X11 | **Workbook lists are capped** (fix round 1): more than 131,072 relationships in `xl/_rels/workbook.xml.rels`, 65,536 sheets in `xl/workbook.xml`, 65,536 custom number formats or 65,536 cell styles refuse the workbook with `invalid_source` ("The workbook has more than 65,536 cell styles"). Excel stays far below them (64,000 cell formats at most, a few hundred custom formats; a relationship per sheet plus a few parts). The shared contract has them (`template-format.md` §1, emdash #93); EmDash adopts them later (§8). | A 755 KB workbook of 20 million `<xf/>`, or an 848 KB one of 3.4 million `<sheet>`, exhausted PHP's memory: a fatal error, not a refusal. |

## 3. Limits

| Limit | WordPress | EmDash |
| --- | --- | --- |
| Workbook | 10 MiB, or `wp_max_upload_size()` when lower; `too_large` | 10 MiB, or `maxSourceBytes` when lower; `TOO_LARGE` |
| One part, uncompressed | 100 MiB from the directory, and counted while inflating | the same |
| Expansion | at most 200 times the compressed size | the same |
| Shared strings | 1,000,000 strings and 50 MiB | the same |
| Workbook lists | 131,072 relationships; 65,536 sheets, custom number formats and cell styles | none yet (contract §8 item 5) |
| One element (a row, a shared string) | 4 MiB of its names, attribute values and text | 4 MiB of its bytes |
| Rows and columns | 1,048,576 and 16,384 (XFD) | the same |
| Nesting | libxml's default, 256 levels | 1000 levels outside a record |
| One converted record | 4 MiB of JSON (`source_syntax`) | 4 MiB, when the job reads the line |
| All converted records | `wp_max_upload_size()`; `too_large` | `maxSourceBytes`, 32 MiB on Workers |

## 4. Differences that remain

- The workbook-list caps (X11) apply on WordPress only until EmDash adopts them.
- Without `ext-xmlreader`, a workbook is `invalid_source` ("Reading .xlsx files needs the PHP extension xmlreader").

- A `<!DOCTYPE>` without an internal subset is refused (X5); EmDash ignores it.
- An element's 4 MiB is counted on its content, not its markup, so a row just under 4 MiB of XML may be read here and
  refused on EmDash.
- Invalid UTF-8 in a shared string refuses the workbook (libxml stops the part); EmDash leaves that one string
  unreadable.
- libxml normalises whitespace in attribute values; the values Flux Importer reads never hold any.
- Elsewhere the readers don't yet order keys as JavaScript does: a CSV header or JSON key `2026` comes where it stands.
  XLSX now does (X8); the other readers are a follow-up.

## 5. Files

- `src/Sources/Readers/XlsxReader.php`: the reader; `columns()` and `warnings()` after a read.
- `src/Sources/Readers/Xlsx/`: `XlsxError`, `ZipParts` (directory and inflating), `PartStream` (the stream wrapper),
  `PartXml` and `XmlFrame` (elements), `Workbook` (sheets, styles, date formats, rich text, and JavaScript's
  `Number()` for the attributes EmDash reads with it), `SharedStrings` (X10), `SheetConverter` (cells, rows, serial
  dates).
- `src/Sources/Readers/ReaderFactory.php`: registers `xlsx`.
- `src/Importer/JobRunner.php`: `too_large` as 413 and the reader's warnings in the job's.
- Tests: `tests/Unit/Sources/Readers/XlsxReaderTest.php`, `tests/Unit/Sources/Readers/Xlsx/*Test.php`,
  `tests/WordPress/XlsxImportTest.php`, with `tests/Support/XlsxBuilder.php`; `ReaderCasesTest` counts 26 cases and
  compares an XLSX case's `columns` and `warnings`. The fixtures come from emdash #91 (merged as `1c63916`) through
  `bin/sync-shared-fixtures.sh`.
