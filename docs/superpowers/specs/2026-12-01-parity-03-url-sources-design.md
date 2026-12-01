# Parity slice 3 — URL sources, credentials and fetch steps: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`), Task 6,
its Decisions P5 (fetch steps) and P14 (secrets), the Global Constraints' limits table and Review Focus 2 and 3;
`docs/shared/connectors.md` §4-§8 (change detection, limits, timeouts, errors, Relay and its use from WordPress, §8.7)
and `docs/shared/template-format.md` §10 (paging, which Task 28 builds on this slice); the site page
`emdash/guides/url-sources.mdx` (fluximporter-site `main`); EmDash `packages/emdash/src/sources/fetcher.ts`,
`sources/net.ts`, `sources/provider.ts`, `plugin/sources.ts`, `plugin/credentials.ts` and `plugin/routes.ts` (all at
emdash `4a1a008`); the M3c design `docs/superpowers/specs/2026-10-26-flux-import-m3c-url-sources-design.md` (emdash).
Controller rulings applied: 9 (list routes answer `{items, hasMore, total}`) and 28 (upstream fetch failures answer 503).
Predecessor: parity slice 2 (WordPress `9267c44`)

---

## 1. What this slice delivers

A saved **URL source** (name, address, optional header credential) that the site fetches into a **staged file**, in
**steps** that fit a host's PHP time limit, with EmDash's conditional requests, hash check, limits, SSRF guard and
error codes. Named **credentials** are stored encrypted and are write-only. A **provider** interface lets Pro add
source kinds (FTP, FTPS, SFTP) that run through the same steps, staging and error handling.

- REST (`flux-importer/v1`): `sources` (list, create), `sources/{id}` (get, update, delete), `sources/{id}/fetch` (one
  step), `credentials` (list), `credentials/{name}` (set, delete). `jobs` (create) also takes a `sourceId`.
- WP-CLI: `wp flux-importer fetch <source> [--force]` runs every step in one process (P5's way out on a host with a
  short time limit).
- Admin: the Sources tab gets **Add a source** (name, address, credential), which calls `POST sources`, reads the
  list again and says "Saved {name}." (the line stays while the list reloads). Save is disabled only while a field is
  empty, not while saving, so focus stays in the dialog and Escape still closes it. The browser walk adds a source,
  checks the route lists it and the summary counts it, checks a second one by that name is refused, and deletes it.

Out of this slice: paging (`source.paging`, Task 28; `FetchStepInput::$cursor` carries a provider's state between steps,
so a paged fetch can keep its page there), schedules (Task 7), the full Sources table and credential dialogs (wizard,
Task 15), connectors (Tasks 21-23).

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| U1 | **The source row** is EmDash's `SourceRow` (`plugin/sources.ts:36-76`): `id`, `name` (1-100 characters, unique as written), `kind` (absent for a URL source), `url` (URL sources), `credential` (a URL source's credential name), `config` (a provider's), `lastFetch`, `lastError` (`{at, code, message, status?, remote?}`), `createdAt`, `updatedAt`. WordPress adds `delimiter` (P13: a CSV source's delimiter, passed to the reader) and `fetching` (`{step, bytes, startedAt}` while a fetch is between steps). Table `fluximporter_sources`, database version 7. | The Sources tab and the agent tools read the same shape on both platforms. |
| U2 | **The format is the template's.** A source has no `format`: the template's `source.format` decides how a fetched file is read (`connectors.md` §1, the site's URL-sources guide: "How the data is read … comes from the template, not from the source"). This differs from the brief's wording ("a saved feed has a name, URL, format and credential header"), which describes the rewrite's old feed. | The shared contract is binding. |
| U3 | **Updating** a source's URL or credential (a provider source's `config`) clears `lastFetch`, `lastError` and any fetch between steps, as `updateSource` does (`plugin/sources.ts:434-447`); its staged file and part file are deleted. A rename keeps them. Writes compare the row's `revision`. | The next fetch must be full; a half-fetched file of the old address must never finish as the new one's. |
| U4 | **Credentials** follow P14 and EmDash's rules (`plugin/credentials.ts:13-34`): names `/^[a-z0-9-]{1,64}$/`; a `header` credential has a header name (an HTTP token, not one of EmDash's 14 forbidden headers) and a value of 1-4,096 printable ASCII characters or tabs; a `secret` is 1-65,536 characters of UTF-8 without control characters other than tab, CR and LF, which holds a PEM key (P14; EmDash allows 16,384). They live in the option `flux_importer_credentials` (not autoloaded): name, kind and header in clear, the value sealed by `SecretBox`. | P14; EmDash's header-only rules where they overlap. |
| U5 | **`SecretBox`** is sodium `crypto_secretbox` (XSalsa20-Poly1305) with a random 24-byte nonce per value, stored as `fx1:` + base64(nonce ‖ box). The key is `hash_hkdf('sha256', $material, 32, 'flux-importer-secrets-v1')` where the material is `FLUX_IMPORTER_ENCRYPTION_KEY` when defined, else `AUTH_KEY . AUTH_SALT` (P14). A defined key shorter than 32 characters is `CREDENTIALS_UNAVAILABLE` (500), as EmDash answers a missing or malformed `EMDASH_ENCRYPTION_KEY` (`plugin/credentials.ts:104-118`). So are salts that are no secret: `AUTH_KEY` or `AUTH_SALT` missing, still `wp-config-sample.php`'s `put your unique phrase here`, the same value twice (the sample in any language), or shorter than 32 bytes together. The message says how to fix it (define the constant, or generate the salts). `wp_salt()`'s fallback is not used: its salts are stored in the database beside the sealed values (fix round 1). WordPress bundles `sodium_compat`, so no extension is needed. | P14. One derivation for both materials, so any length of constant works. |
| U6 | **Write-only.** No route, export, log or error message returns a credential's value. `credentials` lists `{name, kind, header?, sources, needsValue?}`; `needsValue: true` marks a stored value that no longer decrypts (rotated salts or a changed key, Review Focus 3), so the admin can ask for it again. | P14, `connectors.md` §2; Review Focus 3. |
| U7 | **An undecryptable credential is missing.** `CredentialStore::get()` answers null for a value that doesn't decrypt, and a fetch through it fails with `CREDENTIAL_MISSING` (409, "Credential "x" can't be read; set its value again") before any request, so no garbled header is ever sent. A secret named by a URL source is `CREDENTIAL_MISSING` too (`plugin/sources.ts:538-546`). | Review Focus 3. |
| U8 | **The SSRF guard** (`UrlGuard`) ports `net.ts`: `http`/`https` only, no user name or password, at most 2,048 characters (`net.ts:61-82`); the blocked names and suffixes (`net.ts:84-103`); the blocked IPv4 ranges (`net.ts:144-162`); only global unicast IPv6, without Teredo, 6to4 and documentation ranges, and IPv4-mapped, IPv4-compatible and NAT64 addresses judged by their IPv4 address (`net.ts:164-182`); every address the name resolves to must be public (`net.ts:203-219`). Hosts are normalised as WHATWG URL does what PHP's `parse_url` doesn't: IPv4 in decimal, octal or hex forms (`http://2130706433/`, `0x7f.1`) becomes dotted decimal before any check, an internationalised name becomes punycode (`idn_to_ascii` or WordPress's `IdnaEncoder`), and any other character outside `a-z 0-9 . - _` refuses the URL. | EmDash refuses the same addresses (`checkHost`, `checkAddresses`). |
| U9 | **Private networks** are allowed when `wp_get_environment_type()` is `local` or `development`, and never otherwise. EmDash needs `allowPrivateNetwork: true` **and** a development build (`astro/config.ts:30-36`); WordPress has no build step, and its environment type is the site's own statement that it is not production. The checks are skipped then, but the name is still resolved and pinned (U10). | The brief; the closest WordPress counterpart of a development build. |
| U10 | **The address is pinned.** `UrlGuard::check()` resolves the name once and returns `ResolvedUrl {url, host, ip, port}`; cURL connects to that IP through `CURLOPT_RESOLVE` (`host:port:ip`), so a second DNS answer (rebinding) is never used. Proxies from the environment are switched off (`CURLOPT_PROXY ''`), since a proxy would resolve the name itself. EmDash notes this gap as known (`net.ts:8-9`); WordPress closes it. | The brief; DNS rebinding. |
| U11 | **Redirects** are followed by hand: at most 5 (`net.ts:12`), every hop parsed and checked again (U8) and pinned again (U10), and the credential header dropped once a hop leaves the source's origin (`net.ts:298-300`). More is `TOO_MANY_REDIRECTS`. | EmDash's `guardedFetch`. |
| U12 | **Fetching is a cURL GET** (`CurlTransport`), not `wp_remote_get`: it needs `CURLOPT_RESOLVE`, a deadline for the response headers apart from the total, the body streamed to disk as it arrives, `Content-Length` judged before the body, and `Range`. Without `ext-curl` a fetch fails with `FETCH_FAILED` saying so. No `Accept-Encoding` is sent; a response with a `Content-Encoding` other than `identity` fails with `FETCH_FAILED` (its bytes wouldn't be the file, and its offsets couldn't be resumed). TLS is verified, with WordPress's CA bundle. | The acceptance needs all of them; the WordPress HTTP API exposes none of them together. |
| U13 | **Conditional requests and the hash** are EmDash's (`fetcher.ts:224-232`, `:274-280`, `:315-323`): with a previous fetch whose staged file still exists and without `force`, the first request sends `If-None-Match` and `If-Modified-Since`; `304` is unchanged, with the previous file and `status: 304`; a body whose SHA-256 equals the previous fetch's is unchanged too, the new copy deleted and the previous file kept (with `records`). `ETag` and `Last-Modified` are kept from the previous fetch when a response omits them. | Parity. |
| U14 | **Limits.** `maxBytes` is `wp_max_upload_size()` (limits table). A `Content-Length` over it is `TOO_LARGE` before any body is read (`fetcher.ts:291-295`); a body that grows past it is stopped and `TOO_LARGE`. URLs: 2,048 characters, 5 redirects. Time: 15 s for the response headers, DNS and redirects included, per step; 120 s in total, summed over the steps (P5). | Limits table; `connectors.md` §5-§6. |
| U15 | **Fetch steps** (P5). `FetchRunner::step()` does at most one step: `StepBudget::seconds()`, unless `set_time_limit()` works and leaves no limit or one of at least 150 s, when the whole fetch fits one step (120 s). The runner holds a lease on the row (`fetching.lockUntil`, the step's length plus 30 s, taken by compare-and-set on `revision`), so two requests never run the same fetch; a second gets `FETCH_IN_PROGRESS` (409). A step that was killed (its lease expired) is resumed by the next call, its time counted as a whole step. | Review Focus 2; P5. |
| U16 | **Resuming.** The body goes to a part file outside the staged store (`uploads/flux-importer/parts/`). A step that runs out of time returns `more` with its cursor (`etag`, `total`, `lastModified`, `status`) when the response had `Accept-Ranges: bytes`, a strong `ETag` and a known length; the next step sends `Range: bytes=<part size>-` with `If-Range: <etag>` (Relay answers both, `connectors.md` §8.4). Resuming from the part file's size, not from a saved offset, makes a step killed mid-write safe: the file always holds a prefix of the body. A `206` for another range, length or `ETag`, or a `200` (the file changed), starts the download again from 0; the time already spent counts. Without resume, a step that runs out fails with `TIMEOUT`, naming the step's length and suggesting WP-CLI (`wp flux-importer fetch`) or Flux Relay. | P5. |
| U17 | **Only a complete file is staged.** A body shorter than its `Content-Length`, a failed or stopped transfer, or any error stages nothing and leaves `lastFetch` as it was (`connectors.md` §5, §8.7). The runner checks a provider's result as `checkResult` does (`plugin/sources.ts:596-626`): a changed fetch names the part file with its exact size and SHA-256 (hashed again by the runner), an unchanged one the previous file with its hash and size; anything else is `PROVIDER_BAD_RESULT`. Then the part file moves into `uploads/flux-importer/staged/` under a random 32-hex name. | Review Focus 2; providers are another package's code. |
| U18 | **Staged files** live in `wp-content/uploads/flux-importer/staged/`, with an `index.php` and a deny-all `.htaccess` (Apache 2.2 and 2.4) written before the first file; the parts directory gets the same. A staged file is deleted when a changed fetch, an update or a delete leaves no source naming it. Slice 1's jobs read their file when they are created, so no job holds one afterwards; slice 6 adds its own check. Names are 128 random bits, so a server that ignores `.htaccess` (nginx) still can't be guessed. | The brief. |
| U19 | **Failed responses** (`fetcher.ts:281-288`, `:331-385`): any status outside 2xx (besides a `304` to a conditional request, and the redirects) is `HTTP_ERROR`, "The server answered HTTP <status>", with `status`. When the body is JSON (`Content-Type: application/json…`) of at most 8,192 bytes with `{error: {code, message}}`, a code matching `^[A-Z][A-Z0-9_]{0,63}$` and a non-empty message, the message adds ": <code>: <message>" and `lastError.remote` keeps both; control and format characters are removed from the message, which is cut to 500 characters. This holds whatever the status, so Relay's `401 UNAUTHORIZED`, `503 NOT_STAGED` and `503 CONNECT_FAILED` all show their code and message (`connectors.md` §8.6-§8.7). | Parity with EmDash's required work (`connectors.md` §8.7). |
| U20 | **Status codes.** `URL_BLOCKED`, `BAD_CONFIG` 400; `CREDENTIAL_MISSING`, `PROVIDER_MISSING`, `FETCH_IN_PROGRESS` 409; `TOO_LARGE` 413; `CREDENTIALS_UNAVAILABLE` 500; and **503** for the upstream failures `FETCH_FAILED`, `HTTP_ERROR`, `TOO_MANY_REDIRECTS`, `TIMEOUT`, `PROVIDER_FAILED`, `PROVIDER_BAD_RESULT`, which is also `ProviderError`'s default. **This differs from the brief** (502) and from EmDash today (`plugin/sources.ts:167-174`): Cloudflare's proxy and tunnels replace a `502` with their own page (`connectors.md` §8.6), and EmDash moves to 503 from 0.10.0 (controller Ruling 28). | Ruling 28. |
| U21 | **Timeout codes.** As on EmDash, a URL source that gets no response headers in time, or doesn't finish in 120 s, fails with `FETCH_FAILED` ("No response within 15 s", "The download did not finish within 120 s"; `fetcher.ts:242-260`). `TIMEOUT` is kept for P5's case that EmDash doesn't have: a server that can't resume and doesn't finish within one step. | Parity of `lastError` codes; the plan names `TIMEOUT` for P5. |
| U22 | **Providers** (`SourceProviderInterface`) are EmDash's `SourceProvider` (`sources/provider.ts:66-90`) turned into steps: `kind()`, `parseConfig()` (keeps `credentials` as `{secretName: credentialName}`; the core checks the map, `plugin/sources.ts:258-292`) and `fetchStep()`, which appends to `partPath` and returns `more`, `unchanged` or `changed`. Pro adds providers with the filter `flux_importer/source_providers` (`array<SourceProviderInterface>`). A provider whose kind is `url`, isn't `/^[a-z0-9-]{1,64}$/`, or repeats another is skipped with `_doing_it_wrong` (EmDash throws at start-up, `provider.ts:207-233`; a fatal error would take the site down). Any error a provider throws that isn't a `ProviderError` is `PROVIDER_FAILED`, its message not kept (it could quote a secret). | The brief's interface; the extension surface stays EmDash's. |
| U23 | **Request size.** `POST sources` and `PATCH sources/{id}` read at most 262,144 bytes of JSON, as `SOURCE_BODY_MAX_BYTES` (`plugin/routes.ts:379-384`); more is `source_too_large` (413). Credential bodies are capped at 262,144 bytes too. | The brief ("source configs need their own size limit — mirror EmDash's"). |
| U24 | **Jobs from a source.** `POST jobs` takes `sourceId` instead of `fileId`: the job reads the source's staged file, with the source's delimiter unless the request gives one. A source never fetched is `not_fetched` (409). Fetching stays a separate call (`sources/{id}/fetch`, repeated while `done` is false), because a fetch may need several requests. | A URL source has to be importable before Task 9's jobs; Task 7's schedules use this path until then. |
| U25 | **Relay `Range`** is already in the contract (`connectors.md` §8.4, owned by the EmDash/Pro track's Task 20), so no contract change is needed for it. | The plan's cross-track dependency. |

## 3. Limits

| Limit | WordPress | EmDash |
| --- | --- | --- |
| Fetch size | `wp_max_upload_size()` | `maxSourceBytes` (50 MiB default) |
| `Content-Length` over the limit | `TOO_LARGE` before the body | the same |
| Response headers | 15 s per step (or the step's length when shorter), DNS and redirects included | 15 s |
| Whole fetch | 120 s summed over steps | 120 s |
| One step | `StepBudget::seconds()` (5-20 s), or 120 s where `set_time_limit()` allows ≥ 150 s | no steps |
| URL | 2,048 characters, 5 redirects | the same |
| Remote error body | 8,192 bytes read; message 500 characters | the same |
| Credential value | header 4,096 printable ASCII; secret 65,536 characters | header 4,096; secret 16,384 |
| Source request body | 262,144 bytes | 262,144 bytes |

## 4. Differences that remain

- WordPress allows private addresses on any `local` or `development` site, without a separate opt-in (U9).
- WordPress pins the resolved address (U10); EmDash's Node fetch can resolve again.
- Secrets may be 65,536 characters (U4).
- Time limits run per step and resume by `Range` (U15, U16); EmDash fetches in one request.
- A compressed response is refused (U12); EmDash's `fetch()` decodes it.
- Error statuses are 503 where EmDash answers 502 until 0.10.0 (U20).

## 5. Review focus

1. **A step killed mid-download** resumes from the part file, never imports a partial file, and never leaves the
   source locked (Review Focus 2): `FetchRunnerTest::test_resumes_after_a_partial_download_without_importing_it`.
2. **A changed key** makes credentials `CREDENTIAL_MISSING`, never a garbled header (Review Focus 3):
   `CredentialStoreTest::test_undecryptable_credential_is_credential_missing`.
3. **An address the guard should refuse** that reaches the network: numeric IPv4 forms, IPv4-mapped IPv6, a redirect
   to a private host, a second DNS answer.
