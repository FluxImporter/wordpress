<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

/**
 * What one fetch step did. While `done` is false, `bytes` is how much of the body is on disk so far; once done,
 * `changed` says whether new content was staged and `fetch` is the source's new `lastFetch`.
 */
final class FetchOutcome
{
    public function __construct(
        public readonly bool $done,
        public readonly int $step,
        public readonly int $bytes,
        public readonly ?bool $changed = null,
        public readonly ?LastFetch $fetch = null
    ) {
    }

    /**
     * EmDash's `FetchOutcome` (`plugin/sources.ts:150-155`), plus `done` and `step`.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if (! $this->done || null === $this->fetch) {
            return ['done' => false, 'step' => $this->step, 'bytes' => $this->bytes];
        }

        return [
            'done'     => true,
            'step'     => $this->step,
            'changed'  => (bool) $this->changed,
            'stagedId' => $this->fetch->stagedId,
            'bytes'    => $this->fetch->bytes,
            'sha256'   => $this->fetch->sha256,
        ];
    }
}
