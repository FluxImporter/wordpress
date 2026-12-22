<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * A provider that can turn an attachment's `refresh` reference into a fresh download URL (connectors.md §3.3 and D16,
 * template-format.md §12.2; EmDash `SourceProvider.refreshAttachment`). Notion's file links last an hour, and a real
 * run can start long after its fetch.
 *
 * The import asks the provider of the job's source before downloading an attachment, or an HTML image with an
 * attachment id, that isn't in the media map: when its `expiresAt` is less than 300 s away, or once after a download
 * refused with `400`, `401`, `403`, `404` or `410`. A job without a source, or whose provider doesn't implement this,
 * keeps the message "The attachment link may have expired: fetch the source again." So do a `null` answer, a thrown
 * error, and a URL the media guard refuses. The core never reads `refresh` itself.
 *
 * The Pro providers check the licence here, as in `fetchStep()`.
 */
interface RefreshesAttachments
{
    /**
     * A fresh link for `$refresh`, or null when there is none (the file is gone, or is now external).
     *
     * @param  array<string, mixed>  $config  The source's config, as `parseConfig` returned it.
     * @param  array<string, string> $secrets Each credential `config.credentials` names, by its secret's name.
     * @param  string                $refresh The attachment's `refresh`: 1 to 500 characters.
     * @return array{url: string, expiresAt?: string}|null `expiresAt` is ISO 8601, when the new link stops working.
     */
    public function refreshAttachment(array $config, array $secrets, string $refresh): ?array;
}
