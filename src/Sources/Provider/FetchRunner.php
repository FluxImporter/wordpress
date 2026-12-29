<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Provider;

use Closure;
use FluxImporter\Importer\StepBudget;
use FluxImporter\Media\AttachmentRefresher;
use FluxImporter\Media\DownloadAuthoriser;
use FluxImporter\Security\CredentialError;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthProtocols;
use FluxImporter\Security\OAuthTokenSource;
use FluxImporter\Security\OAuthTokenStore;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Sources\Url\Paging;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Storage\Repositories\SourceRepository;
use RuntimeException;
use Throwable;

/**
 * Fetches a source in steps (plan P5, spec U15-U17; EmDash `fetchSource`, `plugin/sources.ts:785-845`).
 *
 * Each `step()` takes a lease on the source row (compare-and-set on its revision), runs one provider step within the
 * step budget, and records where the fetch stands on the row (`fetchState`: the step, the time used, the provider's
 * cursor and the part file). A step that is killed (PHP's time limit) leaves its lease to run out; the next call
 * counts that step's time and resumes from the part file, or starts the download again when the part file a saved step
 * left is gone (a step killed after it staged the file but before it saved the row). A complete fetch is checked
 * (`checkResult`, `plugin/sources.ts:596-626`), moved into the staged store and saved as `lastFetch`; a failure is
 * saved as `lastError`, deletes the part file and leaves `lastFetch` as it was.
 *
 * The whole fetch has 120 s, or the total a provider declares (`DeclaresLimits`, 120 to 270 s; connectors.md §6). A
 * provider's step can read the previous fetch's staged file (`FetchStepInput::previousFile()`, connectors.md §4.2).
 *
 * **Pins** (EmDash `withPin`, `plugin/sources.ts:777-815`). A provider's step may report config values to remember,
 * such as an SFTP host key from the first successful key exchange: `pin` on its result (`FetchStepResult::withPin()`)
 * or on the `ProviderError` it throws. They are saved in the same write as the step's result: after a `more` step too,
 * so the next step already checks the pinned key. Only keys the config lacks are added (a stored pin is never
 * replaced, and `credentials` is never pinned), the merged config is re-parsed with the provider's `parseConfig`, and a
 * pin it refuses is dropped without failing the fetch. A result that doesn't check out (`PROVIDER_BAD_RESULT`) pins
 * nothing. The row's `pinnedKeys` lists the keys pinned this way, which a schedule's source pin leaves out
 * (`Scheduler::sourcePin`); the admin's Forget clears one through `PATCH sources/{id}`.
 *
 * **OAuth credentials** (connectors.md §10.5, Wave 5). A credential that is `oauth2-client` or `oauth2-code` reaches
 * the provider as a token source (`FetchStepInput::tokens()`), never as a secret. A step whose token source finds
 * another request refreshing the credential yields instead of sleeping: the step ends with `retryAt` 2 s later, its
 * cursor and part file kept, and `run()` waits until then.
 *
 * **Warnings** (connectors.md D49). A step's `FetchStepResult::$warnings` are gathered across the fetch's steps (on
 * `fetchState` until it ends) and kept on its `LastFetch::$warnings`, at most 20, each cut to 500 characters; a
 * provider never sees them in `previous`.
 *
 * **File fields** (connectors.md §2.8, §4.2, Wave 5 train 5B). A provider reads the upload a `file` field names with
 * `FetchStepInput::file()`, which `files()` resolves; the runner never refuses a fetch for a field with no upload.
 */
final class FetchRunner
{
    /** Added to a step's length for the lease, for the request's own work around it. */
    public const LEASE_GRACE_SECONDS = 30.0;

    /**
     * A step a web request runs (a route, a WP-Cron tick, the cron endpoint) stops here when the download can resume,
     * under a proxy's timeout (slice 4, spec C15, Ruling 20).
     */
    public const WEB_YIELD_SECONDS = 25.0;

    /** A host whose limit can be raised to this runs the whole fetch in one step (P5). */
    public const ONE_STEP_LIMIT = 150;

    private const CAS_ATTEMPTS = 5;

    /** @var Closure(): float */
    private readonly Closure $now;

    /** @var Closure(): float */
    private readonly Closure $stepSeconds;

    /** @var Closure(): int */
    private readonly Closure $maxBytes;

    /** @var Closure(float): void */
    private readonly Closure $sleep;

    private readonly FileFields $files;

    /**
     * @param Closure(): float|null     $now         The clock, in seconds.
     * @param Closure(): float|null     $stepSeconds One step's length; `defaultStepSeconds()` by default.
     * @param Closure(): int|null       $maxBytes    The size limit; `wp_max_upload_size()` by default.
     * @param OAuthTokenStore|null      $oauth       The OAuth tokens; none, and OAuth credentials can't be used.
     * @param Closure(float): void|null $sleep       How `run()` waits for a step's `retryAt`.
     * @param FileFields|null           $files       The file fields' uploads; beside the staged files by default.
     */
    public function __construct(
        private readonly SourceRepository $sources,
        private readonly ProviderRegistry $providers,
        private readonly CredentialStore $credentials,
        private readonly StagedFiles $staged,
        ?Closure $now = null,
        ?Closure $stepSeconds = null,
        ?Closure $maxBytes = null,
        private readonly ?OAuthTokenStore $oauth = null,
        ?Closure $sleep = null,
        ?FileFields $files = null
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
        $this->stepSeconds = $stepSeconds ?? static fn (): float => self::defaultStepSeconds();
        $this->maxBytes = $maxBytes ?? static fn (): int => (int) wp_max_upload_size();
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
        $this->files = $files ?? new FileFields($staged->baseDir(), $sources, $this->now);
    }

    /**
     * The source providers, whose forms bound the keys a schedule's source pin leaves out for push.
     */
    public function providers(): ProviderRegistry
    {
        return $this->providers;
    }

    /**
     * The file fields' uploads (connectors.md §2.8): what `sources/files` stages, and their retention.
     */
    public function files(): FileFields
    {
        return $this->files;
    }

    /**
     * One step's length (P5): the whole fetch (120 s) where PHP has no time limit, or `set_time_limit()` can raise it
     * to 150 s; otherwise `StepBudget::seconds()`.
     */
    public static function defaultStepSeconds(): float
    {
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < self::ONE_STEP_LIMIT && function_exists('set_time_limit')) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a host may disable it.
            if (false !== @set_time_limit(self::ONE_STEP_LIMIT)) {
                $limit = (int) ini_get('max_execution_time');
            }
        }
        if (0 === $limit || $limit >= self::ONE_STEP_LIMIT) {
            return (float) FetchLimits::TOTAL_SECONDS;
        }

        return StepBudget::seconds($limit);
    }

    /**
     * Runs the next step of the source's fetch, starting one when none is under way. `$yieldSeconds` (a web request's
     * `WEB_YIELD_SECONDS`) ends a step whose download can resume that much after it starts. `$paged` (`Paging::of()`
     * of a template's source block) fetches a URL source's pages as one feed; a fetch under way with other paging is
     * dropped and started again with this one.
     *
     * @param  array{format: string, records: ?string, paging: array<string, mixed>}|null $paged
     * @throws ProviderError When the fetch fails (saved as `lastError`), the source is missing (`NOT_FOUND`), or
     *                       another request holds the lease (`FETCH_IN_PROGRESS`).
     */
    public function step(
        string $sourceId,
        bool $force = false,
        ?float $yieldSeconds = null,
        ?array $paged = null
    ): FetchOutcome {
        $now = $this->clock();
        $row = $this->sources->find($sourceId);
        if (null === $row) {
            throw new ProviderError('NOT_FOUND', sprintf('Source %s not found', $sourceId), 404);
        }
        $state = $row['fetchState'];
        if (is_array($state) && (float) ($state['lockUntil'] ?? 0) > $now) {
            throw self::busy();
        }
        $stepSeconds = (float) ($this->stepSeconds)();
        // Only a URL source pages (EmDash Ruling 35): a connector source's fetch ignores it.
        if (UrlProvider::KIND !== (string) $row['kind']) {
            $paged = null;
        }
        // A fetch under way with other paging is replaced, but its part file is deleted only once this request holds
        // the lease: another request may lease the row first and still be writing it (review I1).
        $replaced = null;
        if (is_array($state) && ! self::samePaging($state['paged'] ?? null, $paged)) {
            $replaced = $state;
            $state = null;
        }
        if (is_array($state)) {
            // The same feed, maybe with another maxPages or key order: the caller's applies from here on.
            $state['paged'] = $paged;
        }
        if (! is_array($state)) {
            $state = [
                'step'        => 0,
                'startedAt'   => $now,
                'force'       => $force,
                'usedSeconds' => 0.0,
                'cursor'      => null,
                'part'        => $this->staged->newPartName(),
                'paged'       => $paged,
            ];
        } elseif (isset($state['stepStartedAt'])) {
            // The last step was killed: its time counts, up to a whole step.
            $state['usedSeconds'] = (float) $state['usedSeconds'] + min(
                max(0.0, $now - (float) $state['stepStartedAt']),
                (float) ($state['stepSeconds'] ?? $stepSeconds),
            );
        }
        if (isset($state['partBytes']) && ! $this->partExists((string) $state['part'])) {
            // The part file a saved step left is gone: a step staged it and was killed before it saved the row. Its
            // cursor counts bytes that are no longer there, so resuming would write only the rest and pass the
            // result's check. The download starts again, saved with the lease before the provider writes anything.
            $state['cursor'] = null;
            unset($state['partBytes']);
        }
        $state['step'] = (int) $state['step'] + 1;
        $state['stepStartedAt'] = $now;
        $state['stepSeconds'] = $stepSeconds;
        $state['lockUntil'] = $now + $stepSeconds + self::LEASE_GRACE_SECONDS;
        $leased = $this->sources->update($sourceId, (int) $row['revision'], ['fetchState' => $state]);
        if (null === $leased) {
            throw self::busy();
        }
        if (null !== $replaced) {
            $this->discard($replaced);
        }

        try {
            return $this->run1($leased, $state, $yieldSeconds);
        } catch (ProviderError $e) {
            $this->fail($leased, (string) $state['part'], $e);
            throw $e;
        }
    }

    /**
     * Runs steps until the fetch ends (WP-CLI, tests).
     *
     * @param  (Closure(FetchOutcome): void)|null                                         $progress Called after each
     *                                                                                               step that leaves
     *                                                                                               work.
     * @param  array{format: string, records: ?string, paging: array<string, mixed>}|null $paged    As step() takes.
     * @throws ProviderError As step() does.
     */
    public function run(
        string $sourceId,
        bool $force = false,
        ?Closure $progress = null,
        ?array $paged = null
    ): FetchOutcome {
        do {
            $outcome = $this->step($sourceId, $force, null, $paged);
            if (! $outcome->done && null !== $progress) {
                $progress($outcome);
            }
            if (null !== $outcome->retryAt && $outcome->retryAt > $this->clock()) {
                ($this->sleep)($outcome->retryAt - $this->clock());
            }
        } while (! $outcome->done);

        return $outcome;
    }

    /**
     * Whether two fetches read the same feed: no paging, or paging with the same `Paging::key()` (format, records
     * path and paging, without `maxPages`, whatever the keys' order).
     *
     * @param array{format: string, records: ?string, paging: array<string, mixed>}|null $paged
     */
    private static function samePaging(mixed $stored, ?array $paged): bool
    {
        if (null === $stored || null === $paged) {
            return null === $stored && null === $paged;
        }
        $was = Paging::of($stored);

        return null !== $was && Paging::key($was) === Paging::key($paged);
    }

    /**
     * Forgets the fetch under way, deleting its part file (a source that was reconfigured or deleted).
     *
     * @param array<string, mixed>|null $state The row's `fetchState`.
     */
    public function discard(?array $state): void
    {
        if (is_string($state['part'] ?? null)) {
            $this->staged->deletePart($state['part']);
        }
    }

    /**
     * Deletes a staged file unless a source still names it.
     */
    public function deleteIfUnused(string $stagedId): void
    {
        if (! $this->sources->usesStaged($stagedId)) {
            $this->staged->delete($stagedId);
        }
    }

    /**
     * @param  array<string, mixed> $row   The row, leased.
     * @param  array<string, mixed> $state Its fetch state.
     * @throws ProviderError When the step fails.
     */
    private function run1(array $row, array $state, ?float $yieldSeconds): FetchOutcome
    {
        $kind = (string) $row['kind'];
        $provider = $this->providers->get($kind);
        if (null === $provider) {
            throw new ProviderError(
                'PROVIDER_MISSING',
                sprintf('No source provider is registered for kind "%s"', $kind),
                409,
            );
        }
        $limits = new FetchLimits(
            ($this->maxBytes)(),
            (float) $state['stepSeconds'],
            (float) $state['usedSeconds'],
            totalSeconds: $provider instanceof DeclaresLimits ? $provider->totalSeconds() : FetchLimits::TOTAL_SECONDS,
            yieldSeconds: $yieldSeconds,
        );
        // The fetch's deadline, which an OAuth refresh must leave room in before it starts (connectors.md §10.4): the
        // whole fetch's, not the step's, since a host's short PHP limit would otherwise block every refresh.
        $deadline = (float) $state['stepStartedAt'] + $limits->remainingSeconds();
        [$config, $secrets, $tokens] = $this->inputs($row, $provider, $deadline);
        if (UrlProvider::KIND === $kind && is_array($state['paged'] ?? null)) {
            $config['paged'] = $state['paged'];
        }
        $force = true === $state['force'];
        $last = $row['lastFetch'];
        // The core's record of the previous fetch's warnings (connectors.md D49) isn't the provider's to read.
        $previous = $last instanceof LastFetch && ! $force && $this->staged->exists($last->stagedId)
            ? $last->with(['warnings' => null])
            : null;
        if ($limits->remainingSeconds() <= 0.0) {
            throw ProviderError::fetchFailed(sprintf('The download did not finish within %d s', $limits->totalSeconds));
        }
        try {
            $partPath = $this->staged->partPath((string) $state['part']);
        } catch (RuntimeException $e) {
            throw ProviderError::fetchFailed($e->getMessage());
        }
        $input = new FetchStepInput(
            $config,
            $secrets,
            $previous,
            $force,
            is_array($state['cursor'] ?? null) ? $state['cursor'] : null,
            $partPath,
            $limits,
            $this->now,
            null === $previous ? null : $this->staged->path($previous->stagedId),
            $tokens,
            $this->files,
            (string) $row['id'],
        );
        try {
            $result = $provider->fetchStep($input);
        } catch (ProviderError $e) {
            if (null !== $e->retryAt) {
                return $this->waiting($row, $state, $partPath, $e->retryAt);
            }
            throw $e->httpStatus >= 400 && $e->httpStatus <= 599
                ? $e
                : new ProviderError($e->errorCode, $e->getMessage(), 503, $e->responseStatus, $e->remote, $e->pin);
        } catch (Throwable) {
            // Its message could quote a secret.
            throw new ProviderError('PROVIDER_FAILED', 'The source provider failed');
        }
        $elapsed = max(0.0, $this->clock() - (float) $state['stepStartedAt']);
        $state['usedSeconds'] = (float) $state['usedSeconds'] + $elapsed;
        $pins = $this->pinPatch($row, $result->pin);
        // connectors.md D49: every step's warnings, kept on the fetch state until the fetch ends.
        $warnings = LastFetch::warningsOf(array_merge(
            is_array($state['warnings'] ?? null) ? $state['warnings'] : [],
            $result->warnings,
        ));

        if (FetchStepResult::MORE === $result->kind) {
            unset($state['stepStartedAt'], $state['lockUntil'], $state['partBytes'], $state['warnings']);
            if (null !== $warnings) {
                $state['warnings'] = $warnings;
            }
            $state['cursor'] = $result->cursor;
            clearstatcache(true, $partPath);
            $bytes = is_file($partPath) ? (int) filesize($partPath) : null;
            if (null !== $bytes) {
                // The next step checks that the part file is still there (see step()).
                $state['partBytes'] = $bytes;
            }
            $this->save($row, ['fetchState' => $state] + $pins);
            return new FetchOutcome(false, (int) $state['step'], $bytes ?? 0);
        }

        $fetch = $this->checked($result, $previous, $partPath)->with(['warnings' => $warnings]);
        if (FetchStepResult::UNCHANGED === $result->kind) {
            $this->staged->deletePart((string) $state['part']);
            $this->save($row, ['lastFetch' => $fetch, 'lastError' => null, 'fetchState' => null] + $pins);
            return new FetchOutcome(true, (int) $state['step'], $fetch->bytes, false, $fetch);
        }

        try {
            $stagedId = $this->staged->stage($partPath);
        } catch (RuntimeException $e) {
            throw ProviderError::fetchFailed($e->getMessage());
        }
        $fetch = $fetch->with(['stagedId' => $stagedId, 'records' => null]);
        try {
            $this->save($row, ['lastFetch' => $fetch, 'lastError' => null, 'fetchState' => null] + $pins);
        } catch (ProviderError $e) {
            $this->staged->delete($stagedId);
            throw $e;
        }
        if ($last instanceof LastFetch && $last->stagedId !== $stagedId) {
            $this->deleteIfUnused($last->stagedId);
        }

        return new FetchOutcome(true, (int) $state['step'], $fetch->bytes, true, $fetch);
    }

    /**
     * Ends a step that waited on another request's OAuth refresh (connectors.md §10.5): the fetch stays where it was,
     * its lease given up, and the next step goes on at `$retryAt`.
     *
     * @param  array<string, mixed> $row
     * @param  array<string, mixed> $state
     * @throws ProviderError CONFLICT.
     */
    private function waiting(array $row, array $state, string $partPath, float $retryAt): FetchOutcome
    {
        $used = max(0.0, $this->clock() - (float) $state['stepStartedAt']);
        $state['usedSeconds'] = (float) $state['usedSeconds'] + $used;
        unset($state['stepStartedAt'], $state['lockUntil'], $state['partBytes']);
        clearstatcache(true, $partPath);
        $bytes = is_file($partPath) ? (int) filesize($partPath) : null;
        if (null !== $bytes) {
            // As a step that ends with more to do: the next step checks the part file is still there (see step()).
            $state['partBytes'] = $bytes;
        }
        $this->save($row, ['fetchState' => $state]);
        $after = round(max(0.0, $retryAt - $this->clock()), 3);

        return new FetchOutcome(false, (int) $state['step'], $bytes ?? 0, null, null, $retryAt, $after);
    }

    /**
     * The refresher of a job that reads the source (template-format.md §12.2, Wave 3): its provider, config and
     * secrets, read now, when the provider refreshes attachments (`RefreshesAttachments`). A source that is gone, a
     * kind no longer registered, or a credential that can't be read refreshes nothing, so the import falls back to the
     * expired-link message. `$made` is the refreshes the job made so far.
     */
    public function refresher(string $sourceId, int $made = 0): AttachmentRefresher
    {
        $row = $this->sources->find($sourceId);
        $provider = null === $row ? null : $this->providers->get((string) $row['kind']);
        if (null === $row || ! $provider instanceof RefreshesAttachments) {
            return AttachmentRefresher::forJob(null, [], [], $made);
        }
        try {
            [$config, $secrets] = $this->inputs($row, $provider);
        } catch (ProviderError) {
            return AttachmentRefresher::forJob(null, [], [], $made);
        }

        return AttachmentRefresher::forJob($provider, $config, $secrets, $made);
    }

    /**
     * The download authoriser of a job step that reads the source (template-format.md §12.3, connectors.md §3.6,
     * Wave 7): its provider, config and secrets, read now, when the provider supplies download headers
     * (`SuppliesDownloadHeaders`), and its token sources built as `inputs()` builds a fetch's, for each header call:
     * `OAuthTokenSource`'s deadline is a constructor argument, and each call has its own (`DownloadAuthoriser`), with a
     * header call's allowance (a 15 s token request and a 5 s write margin). A source that is gone, a kind no longer
     * registered, or a credential that can't be read, or that needs Flux Importer Pro while it isn't active, asks
     * nothing, so the download goes without a header.
     *
     * @param Closure(): float $clock         The job runner's wall clock, Unix seconds: the one both deadlines are on.
     * @param float            $mediaDeadline The step's media deadline, Unix seconds.
     * @param float            $stopAt        The step's stop point (its lease's end less the lease margin).
     */
    public function authoriser(
        string $sourceId,
        Closure $clock,
        float $mediaDeadline,
        float $stopAt
    ): DownloadAuthoriser {
        $row = $this->sources->find($sourceId);
        $provider = null === $row ? null : $this->providers->get((string) $row['kind']);
        if (null === $row || ! $provider instanceof SuppliesDownloadHeaders) {
            return DownloadAuthoriser::none();
        }
        try {
            [$config, $secrets] = $this->inputs($row, $provider);
        } catch (ProviderError) {
            return DownloadAuthoriser::none();
        }
        $tokens = fn (float $deadline): array => $this->inputs($row, $provider, $deadline, true)[2];

        return DownloadAuthoriser::forJob($provider, $config, $secrets, $tokens, $clock, $mediaDeadline, $stopAt);
    }

    /**
     * The provider's config, secrets and token sources: for a URL source, its URL and its header or OAuth credential;
     * for another kind, its config and each credential `config.credentials` names (`plugin/sources.ts:527-546`,
     * `:718-722`), an OAuth credential as a token source.
     *
     * @param  array<string, mixed> $row
     * @param  float|null           $deadline The fetch's deadline, for the token sources; null outside a fetch.
     * @param  bool                 $header   The token sources are a download header call's (`authoriser()`).
     * @return array{array<string, mixed>, array<string, string>, array<string, TokenSource>}
     * @throws ProviderError CREDENTIAL_MISSING, CREDENTIALS_UNAVAILABLE.
     */
    private function inputs(
        array $row,
        SourceProviderInterface $provider,
        ?float $deadline = null,
        bool $header = false
    ): array {
        if (UrlProvider::KIND === $provider->kind()) {
            // The source's id names it in a message that tells how to fetch it with WP-CLI.
            $config = ['url' => (string) $row['url'], 'sourceId' => (string) $row['id']];
            $secrets = [];
            if (is_string($row['credential']) && $this->isOAuth($row['credential'])) {
                $token = $this->tokenSource($row['credential'], $deadline, $header);
                return [$config, $secrets, ['credential' => $token]];
            }
            if (is_string($row['credential'])) {
                $credential = $this->credential($row['credential']);
                if (CredentialStore::HEADER !== $credential['kind']) {
                    throw new ProviderError('CREDENTIAL_MISSING', sprintf(
                        'Credential "%s" is a secret, not a header credential',
                        $row['credential'],
                    ), 409);
                }
                $config['credentialHeader'] = (string) ($credential['header'] ?? '');
                $secrets['credential'] = $credential['value'];
            }
            return [$config, $secrets, []];
        }
        $config = is_array($row['config']) ? $row['config'] : [];
        $secrets = [];
        $tokens = [];
        foreach (is_array($config['credentials'] ?? null) ? $config['credentials'] : [] as $secret => $name) {
            if ($this->isOAuth((string) $name)) {
                $tokens[(string) $secret] = $this->tokenSource((string) $name, $deadline, $header);
                continue;
            }
            $secrets[(string) $secret] = $this->credential((string) $name)['value'];
        }

        return [$config, $secrets, $tokens];
    }

    private function isOAuth(string $name): bool
    {
        $info = $this->credentials->info($name);

        return null !== $info && in_array($info['kind'], CredentialStore::OAUTH_KINDS, true);
    }

    /**
     * A token source for the credential: a fetch's, or with `$header` a download header call's, whose refresh needs
     * `DownloadAuthoriser::TOKEN_ALLOWANCE_SECONDS` before its deadline instead of a fetch's 40 s.
     *
     * @throws ProviderError PRO_REQUIRED without a protocol, before any request.
     */
    private function tokenSource(string $name, ?float $deadline, bool $header = false): TokenSource
    {
        $protocol = OAuthProtocols::get();
        if (null === $protocol || null === $this->oauth) {
            throw ProviderError::proRequired();
        }

        return new OAuthTokenSource(
            $name,
            $this->credentials,
            $this->oauth,
            $protocol,
            $this->now,
            $deadline,
            $header ? DownloadAuthoriser::TOKEN_REQUEST_SECONDS : null,
            $header ? DownloadAuthoriser::TOKEN_WRITE_MARGIN_SECONDS : null,
        );
    }

    /**
     * @return array{kind: string, header?: string, value: string}
     * @throws ProviderError CREDENTIAL_MISSING when it is gone or can't be decrypted; CREDENTIALS_UNAVAILABLE.
     */
    private function credential(string $name): array
    {
        try {
            $credential = $this->credentials->credential($name);
        } catch (CredentialError $e) {
            throw new ProviderError($e->errorCode, $e->getMessage(), $e->status);
        }
        if (null === $credential) {
            throw new ProviderError('CREDENTIAL_MISSING', $this->credentials->has($name)
                ? sprintf('Credential "%s" can\'t be read, as the site\'s keys changed; set its value again', $name)
                : sprintf('Credential "%s" does not exist', $name), 409);
        }

        return $credential;
    }

    /**
     * The provider's result, checked against what this fetch wrote (`checkResult`): changed, the part file with its
     * exact size and SHA-256; unchanged, the previous fetch's file, hash and size. Anything else could point the row at
     * another file or skip new content as already imported.
     *
     * @throws ProviderError PROVIDER_BAD_RESULT.
     */
    private function checked(FetchStepResult $result, ?LastFetch $previous, string $partPath): LastFetch
    {
        $fetch = $result->fetch;
        $bad = new ProviderError(
            'PROVIDER_BAD_RESULT',
            'The source provider returned a fetch result that does not match what it fetched',
        );
        if (null === $fetch || ! LastFetch::validState($fetch->state)) {
            throw $bad;
        }
        if (FetchStepResult::UNCHANGED === $result->kind) {
            if (
                null === $previous || $fetch->stagedId !== $previous->stagedId
                || $fetch->sha256 !== $previous->sha256 || $fetch->bytes !== $previous->bytes
            ) {
                throw $bad;
            }
            return null === $fetch->records && null !== $previous->records
                ? $fetch->with(['records' => $previous->records])
                : $fetch;
        }
        clearstatcache(true, $partPath);
        if (
            ! is_file($partPath) || (int) filesize($partPath) !== $fetch->bytes
            || hash_file('sha256', $partPath) !== $fetch->sha256
        ) {
            throw $bad;
        }

        return $fetch;
    }

    /**
     * The write that keeps a provider's pin (see the class): the config with the keys it lacked added and re-parsed,
     * and `pinnedKeys` with them; empty when there is nothing to add, the pin isn't a map of strings or names
     * `credentials`, the source is a URL source, or `parseConfig` refuses the merged config.
     *
     * @param  array<string, mixed>         $row The row the step leased.
     * @param  array<array-key, mixed>|null $pin The provider's pin.
     * @return array{config?: array<string, mixed>, pinnedKeys?: list<string>}
     */
    private function pinPatch(array $row, ?array $pin): array
    {
        $kind = (string) $row['kind'];
        if (null === $pin || [] === $pin || UrlProvider::KIND === $kind) {
            return [];
        }
        foreach ($pin as $key => $value) {
            if (! is_string($key) || 'credentials' === $key || ! is_string($value)) {
                return [];
            }
        }
        $provider = $this->providers->get($kind);
        $config = is_array($row['config']) ? $row['config'] : [];
        $added = array_diff_key($pin, $config);
        if (null === $provider || [] === $added) {
            return [];
        }
        try {
            $parsed = $provider->parseConfig($config + $added);
        } catch (Throwable) {
            return [];
        }
        $keys = is_array($row['pinnedKeys'] ?? null) ? $row['pinnedKeys'] : [];
        foreach (array_keys($added) as $key) {
            if (array_key_exists($key, $parsed)) {
                $keys[] = (string) $key;
            }
        }
        $keys = array_values(array_unique(array_map('strval', $keys)));
        sort($keys, SORT_STRING);

        return ['config' => $parsed, 'pinnedKeys' => $keys];
    }

    /**
     * Writes onto the newest row while it is the same source with the same fetch: another write (a rename) only
     * moves the revision. A source deleted or reconfigured meanwhile is `CONFLICT`.
     *
     * @param  array<string, mixed> $read  The row the step leased.
     * @param  array<string, mixed> $patch
     * @throws ProviderError CONFLICT.
     */
    private function save(array $read, array $patch): void
    {
        for ($attempt = 0; $attempt < self::CAS_ATTEMPTS; $attempt++) {
            $current = $this->sources->find((string) $read['id']);
            if (null === $current || ! self::sameFetch($current, $read)) {
                throw new ProviderError('CONFLICT', 'The source was deleted or reconfigured during the fetch', 409);
            }
            if (null !== $this->sources->update((string) $read['id'], (int) $current['revision'], $patch)) {
                return;
            }
        }
        throw new ProviderError('CONFLICT', 'The source kept changing during the fetch; try again', 409);
    }

    /**
     * Saves a failure as `lastError` and ends the fetch. Best effort: a source deleted or reconfigured meanwhile is
     * left alone.
     *
     * @param array<string, mixed> $row
     */
    private function fail(array $row, string $part, ProviderError $e): void
    {
        $this->staged->deletePart($part);
        $error = ['at' => LastFetch::iso($this->clock()), 'code' => $e->errorCode, 'message' => $e->getMessage()];
        if (null !== $e->responseStatus) {
            $error['status'] = $e->responseStatus;
        }
        if (null !== $e->remote) {
            $error['remote'] = $e->remote;
        }
        try {
            $this->save($row, ['lastError' => $error, 'fetchState' => null] + $this->pinPatch($row, $e->pin));
        } catch (ProviderError $conflict) {
            // Reconfigured or deleted: the error belongs to the old setup.
            unset($conflict);
        }
    }

    /**
     * Whether two rows are the same source in the same step of the same fetch: kind, URL, credential, config, part
     * file and step. A step that outlived its lease, which a later step took over, can't save over that step's part
     * file.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function sameFetch(array $a, array $b): bool
    {
        return $a['kind'] === $b['kind'] && $a['url'] === $b['url'] && $a['credential'] === $b['credential']
            && wp_json_encode($a['config']) === wp_json_encode($b['config'])
            && ($a['fetchState']['part'] ?? null) === ($b['fetchState']['part'] ?? null)
            && ($a['fetchState']['step'] ?? null) === ($b['fetchState']['step'] ?? null);
    }

    private function partExists(string $part): bool
    {
        try {
            $path = $this->staged->partPath($part);
        } catch (RuntimeException) {
            // run1() fails the fetch on it.
            return true;
        }
        clearstatcache(true, $path);

        return is_file($path);
    }

    private static function busy(): ProviderError
    {
        return new ProviderError(
            'FETCH_IN_PROGRESS',
            'A step of this source\'s fetch is running; try again in a few seconds',
            409,
        );
    }

    private function clock(): float
    {
        return (float) ($this->now)();
    }
}
