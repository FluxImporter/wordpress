# Parity slice 3 — URL sources, credentials and fetch steps Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or
> superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A saved URL source is fetched on WordPress as EmDash fetches it, in steps that fit a short PHP time limit,
with encrypted write-only credentials and an SSRF guard that pins the address it checked.

**Architecture:** `UrlGuard` parses, checks and resolves each URL and returns the pinned address; `CurlTransport`
streams one GET to it; `UrlProvider` runs one step of a fetch (conditional request, redirects, limits, resume by
`Range`); `FetchRunner` holds the step's lease on the source row, gives the provider its input, checks its result and
moves a complete part file into the staged store. `CredentialStore` seals values with `SecretBox`. REST endpoints and
a WP-CLI command expose sources, credentials and fetch steps.

**Tech Stack:** PHP 8.1+ (`ext-curl`; sodium native or WordPress's `sodium_compat`), PHPUnit 10, PHPStan level 8,
Itineris PHPCS, React with `@wordpress/components`, `@wordpress/env` for the WordPress suite.

**Spec:** `docs/superpowers/specs/2026-12-01-parity-03-url-sources-design.md`

## Global Constraints

- `declare(strict_types=1)`, `final class`, Yoda conditions, 120 columns, PHPStan level 8, a PHPUnit test for every
  class named `test_snake_case`.
- `docs/shared/connectors.md` and `template-format.md` are binding; any change goes to the emdash repo first.
- A credential's value appears in no response, log, export or error message.
- A body is never held in memory: it streams to the part file (a failed response's JSON error body, at most 8,192
  bytes, is the exception).
- Database version 7 creates `fluximporter_sources` only.
- No AI attribution in commits or PRs. Stage files by name; commit with `-F`. `source ~/.nvm/nvm.sh && nvm use 20`
  before npm.
- Definition of done: `composer style:check && composer phpstan && composer test && npm run lint:js && npm test &&
  npm run build && npm run test:wp` (wp-env on 8892/8893), CI green, `vendor/bin/phpunit --filter
  'Fetch|Url|Credential|Staged'`, and the browser walk `tests/e2e/run.mjs` (the Sources tab changes).

## Review Focus

1. **A step killed in the middle of a download** (plan Review Focus 2): the next step resumes, no partial file is
   staged, and the lease expires.
2. **Rotated salts or a changed `FLUX_IMPORTER_ENCRYPTION_KEY`** (plan Review Focus 3): `CREDENTIAL_MISSING`, never a
   garbled header.
3. **SSRF:** numeric IPv4 forms, IPv4-mapped IPv6, redirects, DNS rebinding.

## Task 1: Failing tests

**Files:** `tests/Unit/Sources/Provider/FetchRunnerTest.php`, `tests/Unit/Sources/Url/UrlProviderTest.php`,
`tests/Unit/Security/{UrlGuardTest,CredentialStoreTest}.php`, `tests/WordPress/Sources/StagedFilesTest.php`,
`tests/Support/FakeTransport.php`.

- [ ] Write the brief's tests, plus `UrlProviderTest`'s 503 `CONNECT_FAILED` case (Ruling 28), and run them: all fail.

## Task 2: Secrets

**Files:** `src/Security/{SecretBox,CredentialStore,CredentialError}.php`, tests beside them.

**Interfaces:**
```php
final class SecretBox { public static function fromWordPress(): self; public function seal(string $plain): string;
    public function open(string $sealed): ?string; }
final class CredentialStore { public function set(string $name, string $value, string $kind, ?string $header = null): void;
    public function get(string $name): ?string; public function credential(string $name): ?array; public function has(string $name): bool;
    public function delete(string $name): bool; /** @return list<array{name,kind,header?,needsValue?}> */ public function list(): array; }
```

- [ ] `SecretBox` (spec U5), `CredentialStore` (U4, U6, U7).

## Task 3: The guard and the transport

**Files:** `src/Security/{UrlGuard,ResolvedUrl}.php`, `src/Sources/Url/{HttpTransport,CurlTransport,TransportResult}.php`.

**Interfaces:**
```php
final class UrlGuard { public function __construct(bool $allowPrivateNetwork, ?Closure $resolver = null);
    public static function forSite(): self; /** @throws ProviderError */ public function check(string $url): ResolvedUrl;
    /** @throws ProviderError */ public static function normalise(string $url): string; }
interface HttpTransport { public function get(ResolvedUrl $target, array $headers, float $headersDeadline, float $deadline,
    Closure $onHead, Closure $onBody): TransportResult; }
```

- [ ] `UrlGuard` (U8-U11), `CurlTransport` (U10, U12) with a test against PHP's built-in server.

## Task 4: Providers, staging and the runner

**Files:** `src/Sources/Provider/*`, `src/Sources/Url/UrlProvider.php`, `src/Sources/StagedFiles.php`,
`src/Storage/Repositories/SourceRepository.php`, `src/Storage/Database/Migrator.php` (version 7).

**Interfaces:** the brief's `SourceProviderInterface`, `FetchStepInput`, `FetchStepResult`, `LastFetch`,
`FetchLimits`, `ProviderError` (default status 503, spec U20), `ProviderRegistry` (filter
`flux_importer/source_providers`), and:
```php
final class FetchRunner { public function step(string $sourceId, bool $force = false): FetchOutcome;
    public function run(string $sourceId, bool $force = false, ?Closure $progress = null): FetchOutcome; }
```

- [ ] `UrlProvider` (U13, U14, U16, U19, U21), `StagedFiles` (U18), `SourceRepository` (U1, U3), `FetchRunner`
  (U15, U17, U22).

## Task 5: Routes, CLI and admin

**Files:** `src/Api/Endpoints/{SourcesEndpoint,CredentialsEndpoint,JobsEndpoint}.php`, `src/Cli/FetchCommand.php`,
`src/Plugin.php`, `uninstall.php`, `assets/admin/js/imports/home/sources/*`.

- [ ] Routes (U1, U3, U6, U23, U24), `wp flux-importer fetch`, the Add a source dialog.

## Task 6: Verify

- [ ] Definition of done, the filter, the browser walk.
