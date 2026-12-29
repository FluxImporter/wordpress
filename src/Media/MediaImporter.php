<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Media;

use Closure;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Importer\ImportedHtml;
use FluxImporter\Jobs\Journal;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Url\HttpTransport;
use WP_Error;
use WP_Post;

/**
 * Media from URLs (EmDash's `findMedia` and `obtainMedia`, `engine/media.ts`; spec I5-I11): a URL becomes an attachment
 * once and is reused.
 *
 * - The URL map: each attachment the importer stored keeps, per URL it came from, `META_URL_PREFIX` + the SHA-256 of
 *   the URL = `{url, etag, lastModified, jobId, fetchedAt}`, so a lookup reads the `meta_key` index.
 * - An attachment object (template-format.md §12.2) is mapped by its key instead (`Attachment::key()`, `a` + the
 *   SHA-256 of its `id`): the attachment keeps the key's row in `META_MEDIA_PREFIX` + the key, which the lookup reads
 *   through the `meta_key` index, and the key itself in `META_MEDIA_KEY` (one row per key), as §12.2 names it. A hit
 *   is reused whatever the attachment's `url` says now: Airtable's change on every fetch and expire within hours.
 * - The SHA-256 of its bytes (`META_SHA256`, and in the key `META_SHA256_<hex>` for a one-probe lookup): a download
 *   whose bytes an attachment already has reuses it.
 * - `refresh` asks again with the stored validators, at most once per job.
 * - A real job that writes a record using an attachment it did not create notes that on it (`META_USED_BY`, one row
 *   at most: fix round 2, N1): a rollback of the job that created it keeps it (WordPress Ruling 39).
 * - A new attachment is tracked (journalled, hashed, mapped) before its image sizes are made, under `META_SIZES`: a
 *   crash while making them leaves a tracked attachment. Its sizes are tried once more, from what WordPress saved,
 *   and after a second crash it keeps its dimensions without them (fix round 1, I3; fix round 2, N4).
 *
 * A job's step works through a `session()`: its job, journal, author, upload limit and media deadline. Within one,
 * each URL is obtained once, a failing URL is fetched once, and a download other than the step's first needs at least
 * `MIN_LEFT_SECONDS` left, or `MediaDeferred` is thrown.
 *
 * Expiring links (template-format.md §12.2, Wave 3): with the job's `AttachmentRefresher` (`refreshWith()`), an
 * attachment that has a `refresh` reference and isn't in the media map gets a fresh link before its download when its
 * `expiresAt` is less than `AttachmentRefresher::LEAD_SECONDS` away, or once after a download refused with one of
 * `AttachmentRefresher::STATUSES`. The fresh link is checked as any media URL; without one the download's message
 * says the link may have expired. A refresh counts as part of its download against the step's time.
 *
 * Downloads that need the source's credentials (template-format.md §12.3, Wave 7): with the step's
 * `DownloadAuthoriser` (`authoriseWith()`), an attachment with `auth: "source"` (or an HTML image with an attachment id
 * and `data-flux-attachment-auth="source"`) that is downloaded gets the header the job's source provider supplies for
 * its URL's origin, sent only to that origin. After a `401` from that origin it asks once more (`fresh`) and downloads
 * again; a second `401`, or no fresh header, refuses the origin for the step, so later downloads to it fail without a
 * request. Only then does a Wave 3 refresh run; its URL is downloaded without a header on a refused origin. A header
 * call counts against the step's time as a download does, and a token source that can't answer now defers the record.
 * Such a download's refusal adds one sentence: `CREDENTIALS_HINT` for a `401`, `PERMISSION_HINT` for a `403`,
 * `EXPIRED_HINT` for a `404` or `410`. No header reaches a message, the media map or a log.
 */
final class MediaImporter
{
    public const META_SHA256 = '_flux_importer_sha256';

    public const META_URL_PREFIX = '_flux_importer_url_';

    /** Each attachment object key (`Attachment::key()`) the attachment was stored for (template-format.md §12.2). */
    public const META_MEDIA_KEY = '_flux_importer_media_key';

    /** + an attachment object key: its row, as `META_URL_PREFIX` + hash is a URL's. */
    public const META_MEDIA_PREFIX = '_flux_importer_media_';

    /** What a refused download of an attachment object adds to its message (template-format.md §12.2). */
    public const EXPIRED_HINT = 'The attachment link may have expired: fetch the source again.';

    /** What a `401` (or a refused origin) adds for a download that needs the source's credentials (§12.3). */
    public const CREDENTIALS_HINT = 'This file needs the source\'s credentials: check the source\'s sign-in, and that'
        . ' Flux Importer Pro is active.';

    /** What a `403` adds for a download that needs the source's credentials (§12.3). */
    public const PERMISSION_HINT = 'The source doesn\'t allow this file: check that the source\'s account can read it,'
        . ' and that Flux Importer Pro is active.';

    /** The statuses that add `EXPIRED_HINT`. */
    private const EXPIRED_STATUSES = [403, 404, 410];

    /** The first real job, other than the one that created it, that wrote a record using the attachment (Ruling 39). */
    public const META_USED_BY = '_flux_importer_used_by_job';

    /**
     * `pending` while the sizes wait for a later step; `running` while they are made, and `retrying` while they are
     * made again after a crash (a crash leaves either).
     */
    public const META_SIZES = '_flux_importer_sizes';

    /** Temporary files older than this are a crashed step's, and swept. */
    private const STALE_TEMP_SECONDS = 3600;

    /** The step's media deadline is its end plus this much (EmDash's `mediaDeadline`, the budget plus 20 s). */
    public const DEADLINE_GRACE_SECONDS = 20.0;

    /** The least time a download other than the step's first may start with (EmDash's `MEDIA_MIN_LEFT_MS`). */
    public const MIN_LEFT_SECONDS = 5.0;

    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @var Closure(): float */
    private readonly Closure $steady;

    private readonly MediaFetcher $fetcher;

    private int $jobId = 0;

    private bool $journaled = false;

    private int $authorId = 0;

    private int $maxBytes = 0;

    private float $deadline = 0.0;

    /** The session's deadline on the steady clock, or null for the wall clock's only. */
    private ?float $steadyDeadline = null;

    private int $seq = 0;

    private int $downloads = 0;

    private bool $dryRun = false;

    /** @var array{seq: int, failed: array<string, array{code: string, message: string}>}|null */
    private ?array $carried = null;

    /** @var array<string, int> Attachments obtained in this session, by URL or attachment object key. */
    private array $obtained = [];

    /** @var array<string, array{code: string, message: string}> URLs (or keys) that failed in this session. */
    private array $failed = [];

    /** @var array<int, true> Attachments this session created. */
    private array $created = [];

    /** The job's refresher for expiring links, or null for none. */
    private ?AttachmentRefresher $refresher = null;

    /** The step's authoriser for downloads that need the source's credentials, or null for none. */
    private ?DownloadAuthoriser $authoriser = null;

    /**
     * @param (Closure(): float)|null $clock  Unix seconds; `microtime(true)` by default.
     * @param (Closure(): float)|null $steady A steady clock in seconds, for the steady deadline; `hrtime()` by default.
     */
    public function __construct(
        UrlGuard $guard,
        HttpTransport $transport,
        private readonly Journal $journal,
        ?Closure $clock = null,
        ?Closure $steady = null
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->steady = $steady ?? static fn (): float => ImportBudget::steadyNow();
        $this->fetcher = new MediaFetcher($guard, $transport, $this->clock);
    }

    /**
     * A session for one step of a job: `$journaled` journals each new attachment at the record's seq, `$authorId`
     * owns it, `$maxBytes` limits a download, and no download outlives `$deadline` (Unix seconds) or `$steadyDeadline`
     * (on the steady clock, so a wall clock stepped back doesn't stretch it). A dry run's session writes nothing. Each
     * session sweeps the temporary files a crashed step left.
     */
    public function session(
        int $jobId,
        bool $journaled,
        int $authorId,
        int $maxBytes,
        float $deadline,
        bool $dryRun = false,
        ?float $steadyDeadline = null
    ): self {
        self::sweep();
        $session = clone $this;
        $session->jobId = $jobId;
        $session->journaled = $journaled;
        $session->authorId = $authorId;
        $session->maxBytes = $maxBytes;
        $session->deadline = $deadline;
        $session->steadyDeadline = $steadyDeadline;
        $session->seq = 0;
        $session->downloads = 0;
        $session->obtained = [];
        $session->failed = [];
        $session->created = [];
        $session->dryRun = $dryRun;
        $session->carried = null;
        $session->refresher = null;
        $session->authoriser = null;

        return $session;
    }

    /**
     * What a deferred record's downloads failed with in the step before (`MediaDeferred::$failed`): the record at
     * `$seq` fails them again without a download.
     *
     * @param array<string, array{code: string, message: string}> $failed
     */
    public function carry(int $seq, array $failed): void
    {
        $this->carried = ['seq' => $seq, 'failed' => array_slice($failed, 0, MediaDeferred::MAX_CARRIED, true)];
    }

    /**
     * Asks `$refresher` for fresh links to the session's expiring attachments (Wave 3); null asks no one.
     */
    public function refreshWith(?AttachmentRefresher $refresher): void
    {
        $this->refresher = $refresher;
    }

    /**
     * Asks `$authoriser` for the headers of the session's downloads that need the source's credentials (Wave 7); null
     * asks no one. It belongs to this session (step) only.
     */
    public function authoriseWith(?DownloadAuthoriser $authoriser): void
    {
        $this->authoriser = $authoriser;
    }

    /**
     * The record whose media follow: its new attachments are journalled at `$seq`.
     */
    public function at(int $seq): void
    {
        $this->seq = $seq;
        if (null !== $this->carried && $this->carried['seq'] === $seq) {
            $this->failed = $this->carried['failed'] + $this->failed;
        }
    }

    /**
     * The URL map without the network (EmDash's `findMedia`): the attachment the URL became, a miss, or why the URL
     * can't be used (`media_blocked`, or `media_type_not_allowed` for an attachment a mapping of `$kind` can't take).
     * With an attachment object's `$key`, the attachment stored for that key, whatever `$url` is now.
     */
    public function lookup(string $url, string $kind = 'image', ?string $key = null): MediaResult
    {
        try {
            $this->fetcher->checkHost($url);
        } catch (MediaError $e) {
            return MediaResult::failed($e->errorCode, $e->getMessage());
        }
        $hit = $this->find($url, $key);

        return null === $hit ? MediaResult::miss() : $this->reuse($url, $hit['id'], $kind);
    }

    /**
     * Whether this job already refreshed the URL, or the attachment object's `$key` (a refresh asks at most once per
     * job).
     */
    public function refreshedByJob(string $url, ?string $key = null): bool
    {
        $hit = $this->find($url, $key);

        return null !== $hit && $this->jobId > 0 && (int) ($hit['row']['jobId'] ?? 0) === $this->jobId;
    }

    /**
     * The attachment for `$url` (spec I11): a URL the map has as it is (unless `$refresh` and this job hasn't asked
     * again yet), else a download stored with `media_handle_sideload()`, or the attachment that already has its bytes.
     * A new attachment's parent is `$parentPostId` (0 for none yet: `attach()` sets it once the post exists) and a new
     * image takes `$alt`. A failure is the result's warning.
     *
     * An attachment object (template-format.md §12.2) gives its `$key`, which the map knows it by instead of the URL,
     * and its `$filename`, which names a new file. Its download refused with 403, 404 or 410 says the link may have
     * expired. Its `$refreshRef` and `$expiresAt` (Wave 3) let the session's refresher replace a link that expires
     * or is refused; a download still refused after a refresh, or with no fresh link, says so for any of
     * `AttachmentRefresher::STATUSES`. `$sourceAuth` (an attachment's `auth: "source"`, Wave 7) sends the header the
     * session's authoriser gives, and picks the refusal's sentence by its final status.
     *
     * @throws MediaDeferred     When the step has no time left for this download.
     * @throws MediaConfigError When the site can't store uploads at all.
     */
    public function fromUrl(
        string $url,
        ?string $alt,
        bool $refresh,
        int $parentPostId,
        string $kind = 'image',
        ?string $key = null,
        ?string $filename = null,
        ?string $refreshRef = null,
        ?string $expiresAt = null,
        bool $sourceAuth = false
    ): MediaResult {
        try {
            $url = MediaUrl::normalize($url);
            $this->fetcher->checkHost($url);
        } catch (MediaError $e) {
            return MediaResult::failed($e->errorCode, $e->getMessage());
        }
        $known = $key ?? $url;
        if (isset($this->obtained[$known])) {
            return $this->reuse($url, $this->obtained[$known], $kind);
        }
        if (isset($this->failed[$known])) {
            return MediaResult::failed($this->failed[$known]['code'], $this->failed[$known]['message']);
        }
        $hit = $this->find($url, $key);
        if (null !== $hit && (! $refresh || (int) ($hit['row']['jobId'] ?? 0) === $this->jobId)) {
            return $this->reuse($url, $hit['id'], $kind);
        }
        $first = 0 === $this->downloads;
        if (! $first && $this->left() < self::MIN_LEFT_SECONDS) {
            throw $this->deferred();
        }
        // Only an attachment object's link is refreshed, and only when the job's source can.
        $ref = null !== $key && null !== $refreshRef && true === $this->refresher?->active() ? $refreshRef : null;
        $asked = false;
        $expiry = null === $ref || null === $expiresAt ? null : Attachment::expiry($expiresAt);
        if (null !== $ref && null !== $expiry && $expiry - ($this->clock)() < AttachmentRefresher::LEAD_SECONDS) {
            $asked = true;
            $url = $this->refreshed($ref) ?? $url;
        }
        $this->downloads++;
        // Wave 7: only an attachment's download (or an HTML image's with an attachment id) asks for a header.
        $auth = $sourceAuth && null !== $key && true === $this->authoriser?->active() ? $this->authoriser : null;
        // A refused origin fails a download without a request; a refreshed link is still downloaded once.
        $refusedFails = true;
        // The header the re-ask after a `401` gave, for the next request.
        $reasked = null;
        while (true) {
            $fetched = null;
            $header = null;
            $fresh = null !== $reasked;
            try {
                if (null !== $auth) {
                    if (null !== $reasked) {
                        $header = $reasked;
                        $reasked = null;
                    } elseif (! $auth->isRefused($url)) {
                        $header = $this->header($auth, $url, false, $first);
                    } elseif ($refusedFails) {
                        throw self::refusedOrigin($url);
                    }
                }
                $now = ($this->clock)();
                $left = $this->left();
                $fetched = $this->fetcher->fetch(
                    $url,
                    $kind,
                    $this->maxBytes,
                    // The step's first download always gets its chance, so every step makes progress.
                    $now + ($first ? max($left, self::MIN_LEFT_SECONDS) : $left),
                    null === $hit ? null : self::validator($hit['row']['etag'] ?? null),
                    null === $hit ? null : self::validator($hit['row']['lastModified'] ?? null),
                    $header,
                );
                if (304 === $fetched['status']) {
                    if (null === $hit) {
                        return MediaResult::failed('media_http_error', 'The server answered HTTP 304');
                    }
                    $this->remember($hit['id'], $url, ['jobId' => $this->jobId] + $hit['row'], $key);
                    $this->obtained[$known] = $hit['id'];
                    return $this->reuse($url, $hit['id'], $kind);
                }
                $type = MediaTypes::of($fetched['path'], $fetched['contentType'], $fetched['finalUrl']);
                $mime = $type['ok'] ? $type['mime'] : null;
                $problem = null === $mime ? ($type['message'] ?? '') : MediaTypes::problem($mime, $kind);
                if (null === $mime || null !== $problem) {
                    $issue = ['code' => 'media_type_not_allowed', 'message' => $url . ': ' . $problem];
                    // A file no mapping can take is fetched once per session; one only an image mapping refuses is not.
                    if (null === $mime || null !== MediaTypes::problem($mime, 'file')) {
                        $this->failed[$known] = $issue;
                    }
                    return MediaResult::failed($issue['code'], $issue['message']);
                }
                $sha = (string) hash_file('sha256', $fetched['path']);
                $id = $this->byHash($sha);
                $new = null === $id;
                if (null === $id) {
                    $name = MediaTypes::filename($fetched['finalUrl'], $mime, $filename);
                    $id = $this->store($fetched['path'], $name, $sha, $parentPostId);
                    if ($id instanceof MediaError) {
                        $this->failed[$known] = $id->issue();
                        return MediaResult::failed($id->errorCode, $id->getMessage());
                    }
                    if ('image' === $kind && null !== $alt && '' !== $alt) {
                        update_post_meta($id, '_wp_attachment_image_alt', wp_slash($alt));
                    }
                }
                if (null !== $hit && $hit['id'] !== $id) {
                    // The URL (or key) now names other bytes: its map row moves, and the old attachment stays in the
                    // library.
                    $this->forget($hit['id'], $url, $key);
                }
                $this->remember($id, $url, [
                    'url' => $url,
                    'etag' => $fetched['etag'],
                    'lastModified' => $fetched['lastModified'],
                    'jobId' => $this->jobId,
                ], $key);
                $this->obtained[$known] = $id;
                if ($new) {
                    // Tracked and mapped: now the sizes, unless the step is past its deadline (the step's first
                    // download always gets them), when the record waits and the next step makes them as it reuses
                    // the attachment.
                    if (! $first && $this->left() < 0.0) {
                        throw $this->deferred();
                    }
                    $this->sizes($id);
                }

                return $this->reuse($url, $id, $kind);
            } catch (MediaError $e) {
                // A download the step's deadline cut short is not the file's fault: the next step tries again.
                if ($e->deadline && ! $first) {
                    throw $this->deferred();
                }
                $headerRefused = null !== $header && 401 === $e->httpStatus && self::sameOrigin($e->origin, $url);
                if (null !== $auth && $headerRefused) {
                    // The header's own origin refused it (§12.3 step 6): once per origin, a fresh header and one more
                    // request; a fresh header refused too, or none, refuses the origin for the step.
                    if ($fresh) {
                        $auth->refuse($url);
                    } else {
                        $reasked = $this->header($auth, $url, true, $first);
                        if (null !== $reasked) {
                            continue;
                        }
                    }
                }
                if (null !== $ref && ! $asked && in_array($e->httpStatus, AttachmentRefresher::STATUSES, true)) {
                    // Refused: one fresh link, downloaded in this call, unless the step has no time left for it.
                    if (! $first && $this->left() < self::MIN_LEFT_SECONDS) {
                        throw $this->deferred();
                    }
                    $asked = true;
                    $link = $this->refreshed($ref);
                    if (null !== $link) {
                        $url = $link;
                        $refusedFails = false;
                        continue;
                    }
                }
                $issue = $e->issue();
                $issue['message'] .= self::hint($e->httpStatus, null !== $key, $sourceAuth, $asked);
                $this->failed[$known] = $issue;
                return MediaResult::failed($issue['code'], $issue['message']);
            } finally {
                if (200 === ($fetched['status'] ?? null) && is_file($fetched['path'])) {
                    wp_delete_file($fetched['path']);
                }
            }
        }
    }

    /**
     * The header for a download that needs the source's credentials (§12.3 steps 3 and 7). A call to the provider,
     * other than for the step's first download, needs `MIN_LEFT_SECONDS` left; a token source that can't answer now
     * defers the record too, keeping nothing of its error.
     *
     * @throws MediaDeferred When the call can't be made or answered in this step.
     */
    private function header(DownloadAuthoriser $auth, string $url, bool $fresh, bool $first): ?string
    {
        if (! $first && $this->left() < self::MIN_LEFT_SECONDS && $auth->wouldCall($url, $fresh)) {
            throw $this->deferred();
        }
        try {
            return $auth->headerFor($url, $fresh);
        } catch (ProviderError) {
            // `waiting()` or `tooLate()`, the only errors the authoriser lets through.
            throw $this->deferred();
        }
    }

    /**
     * A refused origin's download: a `401` received without a request (§12.3 step 6).
     */
    private static function refusedOrigin(string $url): MediaError
    {
        return new MediaError(
            'media_http_error',
            'Not downloaded: this server refused the source\'s credentials earlier in this import',
            401,
            DownloadAuthoriser::origin($url),
        );
    }

    /**
     * Whether `$origin` (a failed request's) is `$url`'s.
     */
    private static function sameOrigin(?string $origin, string $url): bool
    {
        try {
            return null !== $origin && DownloadAuthoriser::origin($url) === $origin;
        } catch (ProviderError) {
            return false;
        }
    }

    /**
     * The sentence a refused download of an attachment adds, if any (§12.2, §12.3 step 8): for one that needs the
     * source's credentials, `CREDENTIALS_HINT` for a `401`, `PERMISSION_HINT` for a `403`; otherwise `EXPIRED_HINT`
     * for a `403` (unless it needs the credentials), `404` or `410`, or after a refresh for any of
     * `AttachmentRefresher::STATUSES`. One sentence at most.
     */
    private static function hint(?int $status, bool $attachment, bool $sourceAuth, bool $refreshed): string
    {
        if (! $attachment) {
            return '';
        }
        if ($sourceAuth && 401 === $status) {
            return '. ' . self::CREDENTIALS_HINT;
        }
        if ($sourceAuth && 403 === $status) {
            return '. ' . self::PERMISSION_HINT;
        }
        $expired = in_array($status, self::EXPIRED_STATUSES, true)
            || ($refreshed && in_array($status, AttachmentRefresher::STATUSES, true));

        return $expired ? '. ' . self::EXPIRED_HINT : '';
    }

    /**
     * A fresh link for the refresh reference, checked as any media URL, or null when there is none.
     */
    private function refreshed(string $ref): ?string
    {
        $link = $this->refresher?->refresh($ref);
        if (null === $link) {
            return null;
        }
        try {
            $url = MediaUrl::normalize($link['url']);
            $this->fetcher->checkHost($url);
        } catch (MediaError) {
            return null;
        }

        return $url;
    }

    /**
     * Makes `$postId` the parent of an attachment this job created without one (a create's media is downloaded before
     * its post exists).
     */
    public function attach(int $attachmentId, int $postId): void
    {
        $attachment = get_post($attachmentId);
        if (! $attachment instanceof WP_Post || 0 !== $attachment->post_parent || $postId <= 0) {
            return;
        }
        if ($this->own($attachmentId)) {
            wp_update_post(['ID' => $attachmentId, 'post_parent' => $postId]);
        }
    }

    /**
     * Notes that this job wrote a record using an attachment the importer stored and this job did not create (Ruling
     * 39): a rollback of the job that created it keeps it. One row says it, whichever job wrote it, so scheduled runs
     * add none (fix round 2, N1).
     */
    public function used(int $attachmentId): void
    {
        if (
            $this->dryRun || $this->jobId <= 0 || '' === get_post_meta($attachmentId, self::META_SHA256, true)
            || [] !== get_post_meta($attachmentId, self::META_USED_BY) || $this->own($attachmentId)
        ) {
            return;
        }
        add_post_meta($attachmentId, self::META_USED_BY, (string) $this->jobId, true);
    }

    /**
     * Whether this job created the attachment.
     */
    private function own(int $attachmentId): bool
    {
        return isset($this->created[$attachmentId]) || (
            $this->journaled && null !== $this->journal->forObject($this->jobId, Journal::ATTACHMENT, $attachmentId)
        );
    }

    /**
     * The URL map's meta key of a normalized URL.
     */
    public static function key(string $url): string
    {
        return self::META_URL_PREFIX . hash('sha256', $url);
    }

    /**
     * A hit as a result, when a mapping of `$kind` can take it.
     */
    private function reuse(string $url, int $id, string $kind): MediaResult
    {
        $problem = MediaTypes::problem((string) get_post_mime_type($id), $kind);
        if (null !== $problem) {
            return MediaResult::failed('media_type_not_allowed', $url . ': ' . $problem);
        }
        $notice = null;
        if (! $this->dryRun && $this->jobId > 0 && ! isset($this->created[$id])) {
            $notice = $this->finishSizes($id, $url);
        }
        $src = wp_get_attachment_url($id);

        return new MediaResult($id, false === $src ? null : $src, null, $notice);
    }

    /**
     * The attachment the URL map names for `$url`, or for an attachment object's `$key`, outside the Trash, and its
     * row.
     *
     * @return array{id: int, row: array<string, mixed>}|null
     */
    private function find(string $url, ?string $key = null): ?array
    {
        global $wpdb;
        // An attachment object's key has its own row key, as a URL does, so either lookup reads the meta_key index.
        $rowKey = self::rowKey($url, $key);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the media map's lookup, by meta_key
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id DESC LIMIT 5",
            $rowKey,
        ));
        foreach ((array) $rows as $row) {
            $id = (int) ($row->post_id ?? 0);
            $post = get_post($id);
            if ($post instanceof WP_Post && 'attachment' === $post->post_type && 'trash' !== $post->post_status) {
                $data = get_post_meta($id, $rowKey, true);
                return ['id' => $id, 'row' => is_array($data) ? $data : []];
            }
        }

        return null;
    }

    /**
     * The attachment the importer stored with these bytes (spec I6): one probe of the `meta_key` index (fix round 1,
     * M3), over the importer's own attachments only.
     */
    private function byHash(string $sha): ?int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the dedupe after a download
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id"
            . " WHERE m.meta_key = %s AND p.post_type = 'attachment' AND p.post_status <> 'trash'"
            . ' ORDER BY m.post_id LIMIT 1',
            self::META_SHA256 . '_' . $sha,
        ));

        return [] === $ids ? null : (int) $ids[0];
    }

    /**
     * Stores the file as an attachment without its image sizes, and tracks it at once: journalled, hashed, its sizes
     * marked `pending` (fix round 1, I3). The caller maps the URL, then makes the sizes (`sizes()`).
     *
     * @throws MediaConfigError When the uploads folder can't be used.
     */
    private function store(string $path, string $filename, string $sha, int $parent): int|MediaError
    {
        $uploads = wp_upload_dir();
        if (false !== $uploads['error'] && '' !== (string) $uploads['error']) {
            throw new MediaConfigError('WordPress cannot store media: ' . $uploads['error']);
        }
        // `wp_handle_sideload()` moves the file it is given: a copy keeps the download for the caller to delete. Its
        // name starts as the download's, so a crash leaves it to the sweep.
        $copy = $path . '.upload';
        if (! copy($path, $copy)) {
            return new MediaError('media_upload_failed', 'WordPress refused the upload: the file could not be copied');
        }
        $upload = ['name' => $filename, 'tmp_name' => $copy, 'error' => 0, 'size' => (int) filesize($copy)];
        // As `media_handle_sideload()`: the upload goes in the month folder of the post it belongs to.
        $post = $parent > 0 ? get_post($parent) : null;
        $time = $post instanceof WP_Post && (int) substr($post->post_date, 0, 4) > 0 ? $post->post_date : null;
        if (! function_exists('wp_handle_sideload')) {
            // Only wp-admin loads it; a REST request, WP-Cron and WP-CLI don't.
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $file = wp_handle_sideload($upload, ['test_form' => false], $time);
        if (is_file($copy)) {
            wp_delete_file($copy);
        }
        if (isset($file['error'])) {
            return new MediaError('media_upload_failed', 'WordPress refused the upload: ' . $file['error']);
        }
        // As `media_handle_sideload()`: the title and caption a photo carries (IPTC, EXIF), else the file's name.
        $title = (string) preg_replace('/\.[^.]+$/', '', wp_basename($file['file']));
        $caption = '';
        self::imageFunctions();
        $embedded = wp_read_image_metadata($file['file']);
        if (is_array($embedded)) {
            $named = trim((string) ($embedded['title'] ?? ''));
            $title = '' !== $named && ! is_numeric(sanitize_title($named)) ? $named : $title;
            $caption = trim((string) ($embedded['caption'] ?? ''));
        }
        $id = wp_insert_attachment([
            'post_mime_type' => $file['type'],
            'guid' => $file['url'],
            'post_title' => sanitize_text_field($title),
            // The photo's caption is text from the feed's file: never trusted with scripts.
            'post_content' => ImportedHtml::content($caption),
            'post_status' => 'inherit',
            'post_author' => $this->authorId,
        ], $file['file'], max(0, $parent), true);
        if ($id instanceof WP_Error) {
            wp_delete_file($file['file']);
            return new MediaError('media_upload_failed', 'WordPress refused the upload: ' . $id->get_error_message());
        }
        $this->created[$id] = true;
        if ($this->journaled) {
            $this->journal->attachment($this->jobId, $this->seq, $id);
        }
        update_post_meta($id, self::META_SHA256, $sha);
        update_post_meta($id, self::META_SHA256 . '_' . $sha, '1');
        update_post_meta($id, self::META_SIZES, 'pending');

        return $id;
    }

    /**
     * Makes the attachment's image sizes and metadata. `META_SIZES` says `running` meanwhile, so a crash in the image
     * editor (memory, time) is not repeated: `finishSizes()` then settles for the dimensions.
     */
    private function sizes(int $id): void
    {
        update_post_meta($id, self::META_SIZES, 'running');
        wp_update_attachment_metadata($id, self::generateMetadata($id, (string) get_attached_file($id)));
        delete_post_meta($id, self::META_SIZES);
    }

    /**
     * An attachment whose sizes are not made yet, while the step has time: `pending` ones are made now; `running` ones
     * were cut short (a crash, a killed step) and are made once more from what WordPress saved (`retrying`); ones whose
     * second try was cut short too keep what WordPress saved and get their dimensions, with a notice
     * (`media_sizes_skipped`; fix round 2, N4).
     *
     * @return array{code: string, message: string}|null
     */
    private function finishSizes(int $id, string $url): ?array
    {
        $state = get_post_meta($id, self::META_SIZES, true);
        if ('retrying' === $state) {
            $this->dimensions($id);
            delete_post_meta($id, self::META_SIZES);
            return ['code' => 'media_sizes_skipped', 'message' => $url
                . ': WordPress stopped twice while making its image sizes; it is used at its full size'];
        }
        $short = $this->left() < self::MIN_LEFT_SECONDS;
        if ($short || ! in_array($state, ['pending', 'running'], true)) {
            return null;
        }
        if ('pending' === $state) {
            $this->sizes($id);
            return null;
        }
        update_post_meta($id, self::META_SIZES, 'retrying');
        if (wp_attachment_is_image($id)) {
            // Core's own resume: it makes only the sizes the saved metadata lacks.
            self::imageFunctions();
            $resumed = wp_update_image_subsizes($id);
            if ($resumed instanceof WP_Error) {
                $this->dimensions($id);
            }
        } else {
            wp_update_attachment_metadata($id, self::generateMetadata($id, (string) get_attached_file($id)));
        }
        delete_post_meta($id, self::META_SIZES);

        return null;
    }

    /**
     * WordPress's image functions (`wp_read_image_metadata()`, `wp_generate_attachment_metadata()`,
     * `wp_update_image_subsizes()`), which only wp-admin loads; the caller calls one straight after.
     */
    private static function imageFunctions(): void
    {
        if (! function_exists('wp_generate_attachment_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
        }
    }

    /**
     * WordPress's metadata for the attachment, from `wp_generate_attachment_metadata()` (wp-admin's `image.php`).
     * For a video or an audio file that function reads the file's metadata with `wp_read_video_metadata()` or
     * `wp_read_audio_metadata()`, which only wp-admin's `media.php` defines: a REST request, WP-Cron and WP-CLI don't
     * load it, so it is loaded here, right before the call that uses it.
     *
     * @return array<string, mixed>
     */
    private static function generateMetadata(int $id, string $file): array
    {
        self::imageFunctions();
        $media = wp_attachment_is('video', $id) || wp_attachment_is('audio', $id);
        if ($media && ! function_exists('wp_read_video_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
        }

        return wp_generate_attachment_metadata($id, $file);
    }

    /**
     * Adds the file's path, dimensions and size to the metadata WordPress saved, keeping the rest (the sizes it made,
     * a `-scaled` copy's `original_image`), so deleting the attachment deletes all its files.
     */
    private function dimensions(int $id): void
    {
        $file = (string) get_attached_file($id);
        $meta = wp_get_attachment_metadata($id);
        $meta = is_array($meta) ? $meta : [];
        $meta['file'] ??= _wp_relative_upload_path($file);
        $size = ! isset($meta['width'], $meta['height']) && is_file($file) ? wp_getimagesize($file) : false;
        if (is_array($size)) {
            $meta['width'] = (int) $size[0];
            $meta['height'] = (int) $size[1];
        }
        if (! isset($meta['filesize']) && is_file($file)) {
            $meta['filesize'] = (int) filesize($file);
        }
        wp_update_attachment_metadata($id, $meta);
    }

    /**
     * The deferral, carrying what failed for good in this step.
     */
    /**
     * The seconds the session has left: to its wall-clock deadline, or to its steady one when that comes first.
     */
    private function left(): float
    {
        $left = $this->deadline - ($this->clock)();

        return null === $this->steadyDeadline ? $left : min($left, $this->steadyDeadline - ($this->steady)());
    }

    private function deferred(): MediaDeferred
    {
        return new MediaDeferred(array_slice($this->failed, 0, MediaDeferred::MAX_CARRIED, true));
    }

    /**
     * Deletes the importer's temporary files a crashed step left (older than an hour; fix round 1, M10).
     */
    private static function sweep(): void
    {
        $limit = time() - self::STALE_TEMP_SECONDS;
        foreach (glob(get_temp_dir() . 'flux-media-*') ?: [] as $file) {
            if (is_file($file) && (int) filemtime($file) < $limit) {
                wp_delete_file($file);
            }
        }
    }

    /**
     * Keeps the URL's map row on the attachment, or an attachment object's key and its row.
     *
     * @param array<string, mixed> $row
     */
    private function remember(int $id, string $url, array $row, ?string $key = null): void
    {
        $row['url'] = $url;
        $row['fetchedAt'] = gmdate('Y-m-d\TH:i:s\Z', (int) ($this->clock)());
        update_post_meta($id, self::rowKey($url, $key), wp_slash($row));
        if (null !== $key && ! in_array($key, get_post_meta($id, self::META_MEDIA_KEY), true)) {
            add_post_meta($id, self::META_MEDIA_KEY, $key);
        }
    }

    /**
     * Takes the URL's map row, or an attachment object's key and its row, off the attachment.
     */
    private function forget(int $id, string $url, ?string $key): void
    {
        delete_post_meta($id, self::rowKey($url, $key));
        if (null !== $key) {
            delete_post_meta($id, self::META_MEDIA_KEY, $key);
        }
    }

    /**
     * The meta key of the map row: the URL's, or an attachment object key's.
     */
    private static function rowKey(string $url, ?string $key): string
    {
        return null === $key ? self::key($url) : self::META_MEDIA_PREFIX . $key;
    }

    private static function validator(mixed $value): ?string
    {
        return is_string($value) && '' !== $value ? $value : null;
    }
}
