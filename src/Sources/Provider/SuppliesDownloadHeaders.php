<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * A provider that can supply the `Authorization` header a file of its source needs (connectors.md §3.6,
 * template-format.md §12.3, Wave 7; EmDash `SourceProvider.downloadHeaders`). Akeneo's media files and Drupal's
 * private files are served only to a signed-in client.
 *
 * The import asks the provider of the job's source for a header before downloading an attachment with
 * `auth: "source"`, or an HTML image with an attachment id and `data-flux-attachment-auth="source"`, that isn't in the
 * media map (or is a hit with `refresh: true`): at most once per origin per step, again only after a `401` from that
 * origin (with `$fresh`), and at most `Media\DownloadAuthoriser::MAX_CALLS` times per step. The core sends the header
 * only to that origin, drops it at the first redirect to another, and never stores, logs or shows it. A job without a
 * source, a dry run, a rollback and a provider that doesn't implement this get no call.
 *
 * The provider answers null for any origin that isn't its source's own, and checks the licence first, as in
 * `fetchStep()`. Its own failures may throw: the core keeps only null for that origin for the step, never the error or
 * its message. The exceptions are a token source's busy error (`ProviderError::waiting()`) and its too-little-time
 * error (`ProviderError::tooLate()`), which it lets through unchanged: the core then defers the record.
 */
interface SuppliesDownloadHeaders
{
    /**
     * The header for one origin, or null when the provider has none for it.
     *
     * @param  array<string, mixed>       $config  The source's config, as parseConfig returned it.
     * @param  array<string, string>      $secrets Each credential config.credentials names, by its secret's name.
     * @param  array<string, TokenSource> $tokens  One token source per OAuth credential field.
     * @param  string                     $origin  The download URL's origin: scheme, lower-cased host, and port when
     *                                             not the default ("https://pim.example.com").
     * @param  bool                       $fresh   True only on the core's one re-ask after a 401: drop any cached
     *                                             token first (a token source's `invalidate()`).
     * @return array{authorization: string, expiresAt?: string}|null `expiresAt` (ISO 8601) when the credential stops
     *     working.
     */
    public function downloadHeaders(
        array $config,
        array $secrets,
        array $tokens,
        string $origin,
        bool $fresh = false
    ): ?array;
}
