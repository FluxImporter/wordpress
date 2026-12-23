<?php

declare(strict_types=1);

namespace FluxImporter\Media;

use FluxImporter\Sources\Provider\RefreshesAttachments;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use Throwable;

/**
 * Fresh links for a job's expiring attachments (template-format.md §12.2, Wave 3; EmDash's `cachedRefresher`,
 * `engine/refresh.ts`): it asks the job's source provider (`RefreshesAttachments`) once per `refresh` reference, and at
 * most `MAX` times per job. A job's steps each build one, given the count the steps before made (kept in the job's
 * stats), so the cap holds for the whole job. A job without a source, or whose provider can't refresh, asks nothing.
 *
 * A `null` answer, a thrown error (its message could quote a secret, so it isn't kept) and a malformed answer are all
 * null, and cached as such: no refresh is made twice for one attachment. `MediaImporter` checks the fresh URL as any
 * media URL and decides when to ask.
 */
final class AttachmentRefresher
{
    /** Refreshes per job (EmDash's `MAX_REFRESHES_PER_JOB`). */
    public const MAX = 1000;

    /** A link with less than this left, or past it, is refreshed before its download (EmDash's `REFRESH_LEAD_MS`). */
    public const LEAD_SECONDS = 300;

    /** A download refused with one of these is refreshed once and tried again (EmDash's `REFRESH_STATUSES`). */
    public const STATUSES = [400, 401, 403, 404, 410];

    /** @var array<string, array{url: string, expiresAt?: string}|null> Each reference asked in this step. */
    private array $cache = [];

    /**
     * @param array<string, mixed>  $config
     * @param array<string, string> $secrets
     */
    private function __construct(
        private readonly ?RefreshesAttachments $provider,
        private readonly array $config,
        private readonly array $secrets,
        private int $made
    ) {
    }

    /**
     * The refresher of a job whose source is `$provider`'s, with the source's config and secrets (null for a job
     * without a source). `$made` is the refreshes the job's earlier steps made.
     *
     * @param array<string, mixed>  $config
     * @param array<string, string> $secrets
     */
    public static function forJob(
        ?SourceProviderInterface $provider,
        array $config,
        array $secrets,
        int $made = 0
    ): self {
        return new self(
            $provider instanceof RefreshesAttachments ? $provider : null,
            $config,
            $secrets,
            max(0, $made),
        );
    }

    /**
     * Whether it can ask anyone at all.
     */
    public function active(): bool
    {
        return null !== $this->provider;
    }

    /**
     * The refreshes the job has made, this step's included.
     */
    public function made(): int
    {
        return $this->made;
    }

    /**
     * A fresh link for `$ref`, or null: none from the provider, no provider, or the job's cap reached.
     *
     * @return array{url: string, expiresAt?: string}|null
     */
    public function refresh(string $ref): ?array
    {
        if (null === $this->provider) {
            return null;
        }
        if (array_key_exists($ref, $this->cache)) {
            return $this->cache[$ref];
        }
        if ($this->made >= self::MAX) {
            return null;
        }
        ++$this->made;
        try {
            $answer = $this->provider->refreshAttachment($this->config, $this->secrets, $ref);
        } catch (Throwable) {
            $answer = null;
        }
        $link = null;
        if (is_array($answer) && is_string($answer['url'] ?? null) && '' !== $answer['url']) {
            $link = ['url' => $answer['url']];
            if (is_string($answer['expiresAt'] ?? null)) {
                $link['expiresAt'] = $answer['expiresAt'];
            }
        }

        $this->cache[$ref] = $link;

        return $link;
    }
}
