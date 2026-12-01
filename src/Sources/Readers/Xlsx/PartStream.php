<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Readers\Xlsx;

use Generator;
use Throwable;

/**
 * A read-only stream over a part's inflated chunks, so `XMLReader` can read a part without the whole part in memory.
 * Its URLs are `flux-importer-xlsx-part://<n>`. A chunk source that throws ends the stream; the error is kept for
 * the reader to raise once `XMLReader` returns.
 *
 * phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- PHP names the stream wrapper methods.
 */
final class PartStream
{
    public const SCHEME = 'flux-importer-xlsx-part';

    /** @var resource|null Set by PHP. */
    public $context;

    /** @var array<int, array{chunks: Generator<int, string>, error: ?Throwable}> */
    private static array $sources = [];

    private static int $next = 0;

    private int $id = 0;

    /** The current chunk, read from `$at`. */
    private string $buffer = '';

    private int $at = 0;

    private bool $started = false;

    private bool $ended = false;

    /**
     * Opens a URL over `$chunks`; `release()` it when done.
     *
     * @param Generator<int, string> $chunks
     */
    public static function open(Generator $chunks): string
    {
        if (! in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
        $id = ++self::$next;
        self::$sources[$id] = ['chunks' => $chunks, 'error' => null];

        return self::SCHEME . '://' . $id;
    }

    /** Forgets the URL and returns the error its chunks threw, if any. */
    public static function release(string $url): ?Throwable
    {
        $id = self::idOf($url);
        $error = self::$sources[$id]['error'] ?? null;
        unset(self::$sources[$id]);

        return $error;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        unset($options, $opened);
        $this->id = self::idOf($path);

        return isset(self::$sources[$this->id]) && str_starts_with($mode, 'r');
    }

    public function stream_read(int $count): string
    {
        $exhausted = $this->at >= strlen($this->buffer);
        while ($exhausted && ! $this->ended) {
            $this->pull();
            $exhausted = $this->at >= strlen($this->buffer);
        }
        $out = (string) substr($this->buffer, $this->at, $count);
        $this->at += strlen($out);

        return $out;
    }

    public function stream_eof(): bool
    {
        return $this->ended && $this->at >= strlen($this->buffer);
    }

    /**
     * @return array<int|string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }

    /**
     * @return array<int|string, int>
     */
    public function url_stat(string $path, int $flags): array
    {
        unset($path, $flags);

        return [];
    }

    public function stream_close(): void
    {
        $this->buffer = '';
    }

    private function pull(): void
    {
        $source = self::$sources[$this->id] ?? null;
        if (null === $source) {
            $this->ended = true;
            return;
        }
        try {
            $chunks = $source['chunks'];
            if ($this->started) {
                $chunks->next();
            }
            $this->started = true;
            if (! $chunks->valid()) {
                $this->ended = true;
                return;
            }
            $this->buffer = (string) $chunks->current();
            $this->at = 0;
        } catch (Throwable $e) {
            self::$sources[$this->id]['error'] = $e;
            $this->ended = true;
        }
    }

    private static function idOf(string $url): int
    {
        return (int) substr($url, strlen(self::SCHEME) + 3);
    }
}
