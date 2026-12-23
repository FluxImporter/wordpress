<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * What one fetch step did. While `done` is false, `bytes` is how much of the body is on disk so far; once done,
 * `changed` says whether new content was staged and `fetch` is the source's new `lastFetch`. `retryAt` (epoch
 * seconds): the step waited on another request's OAuth refresh and yielded; the next step goes on no sooner
 * (connectors.md §10.5). `retryAfter` is the same wait in seconds from now, which the admin's fetch loop uses, so a
 * browser clock that differs from the server's doesn't matter; the CLI and the Scheduler use `retryAt`.
 */
final class FetchOutcome
{
    public function __construct(
        public readonly bool $done,
        public readonly int $step,
        public readonly int $bytes,
        public readonly ?bool $changed = null,
        public readonly ?LastFetch $fetch = null,
        public readonly ?float $retryAt = null,
        public readonly ?float $retryAfter = null
    ) {
    }

    /**
     * EmDash's `FetchOutcome` (`plugin/sources.ts:150-155`), plus `done` and `step`; `pagesRead`, the page requests a
     * URL source's fetch made (1 without paging), as EmDash's `sources/fetch` answers it; `contentType`, the media
     * type a URL source's server named, when it named one.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if (! $this->done || null === $this->fetch) {
            $out = ['done' => false, 'step' => $this->step, 'bytes' => $this->bytes];
            if (null !== $this->retryAt) {
                $out['retryAt'] = $this->retryAt;
                $out['retryAfter'] = $this->retryAfter ?? 0.0;
            }
            return $out;
        }

        $out = [
            'done'     => true,
            'step'     => $this->step,
            'changed'  => (bool) $this->changed,
            'stagedId' => $this->fetch->stagedId,
            'bytes'    => $this->fetch->bytes,
            'sha256'   => $this->fetch->sha256,
        ];
        if (null !== $this->fetch->pages) {
            $out['pagesRead'] = $this->fetch->pages;
        }
        if (null !== $this->fetch->contentType) {
            $out['contentType'] = $this->fetch->contentType;
        }

        return $out;
    }
}
