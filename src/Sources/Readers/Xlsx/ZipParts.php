<?php

declare(strict_types=1);

// Files that can be larger than memory are streamed in chunks with PHP's stream functions: WP_Filesystem only
// reads and writes whole files (Plugin Check).
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fread
// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Readers\Xlsx;

use Generator;
use ZipArchive;

/**
 * The parts of a zip archive held in memory, as EmDash's `ZipArchive` reads them (`sources/zip.ts`): the directory
 * is parsed here, so what is refused doesn't depend on the inflater; stored and deflate entries, no encryption, no
 * ZIP64, one disk. A part is inflated by `ext-zip` when it is loaded, else by zlib (spec X3), in chunks, and refused
 * once more bytes arrive than its entry declared.
 *
 * @phpstan-type Entry array{index: int, raw: string, flags: int, method: int, compressed: int, size: int, local: int}
 */
final class ZipParts
{
    public const MAX_ENTRY_BYTES = 104857600;
    public const MAX_RATIO = 200;

    private const EOCD = 0x06054b50;
    private const ZIP64_LOCATOR = 0x07064b50;
    private const CENTRAL = 0x02014b50;
    private const LOCAL = 0x04034b50;
    private const EOCD_SIZE = 22;
    private const COMMENT_MAX = 0xffff;
    private const STORED = 0;
    private const DEFLATED = 8;
    /** Traditional (bit 0) and strong (bit 6) encryption. */
    private const ENCRYPTED = 0x41;
    /** An OLE compound file: an encrypted workbook or an old .xls file. */
    private const CFB = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    private const CHUNK = 65536;
    /** Compressed bytes fed to zlib at a time: deflate expands at most about 1032 times, so about 4 MiB out. */
    private const FEED = 4096;
    private const CORRUPT = 'The zip archive is truncated or corrupt';
    private const ZIP64 = 'ZIP64 archives are not supported';

    private ?ZipArchive $zip = null;

    /**
     * @param array<string, Entry> $entries
     */
    private function __construct(
        private readonly string $bytes,
        private readonly string $path,
        private readonly array $entries,
        private readonly bool $zipArchive,
        private readonly int $maxEntryBytes
    ) {
    }

    /**
     * @param string $bytes      The archive.
     * @param string $path       The same archive on disk, which `ext-zip` opens.
     * @param bool   $zipArchive Whether to inflate with `ext-zip` when it is loaded.
     * @throws XlsxError When the archive can't be read.
     */
    public static function open(
        string $bytes,
        string $path,
        bool $zipArchive = true,
        int $maxEntryBytes = self::MAX_ENTRY_BYTES
    ): self {
        if (str_starts_with($bytes, self::CFB)) {
            throw new XlsxError(
                'The file is an encrypted workbook or an old .xls file; save it as an unencrypted .xlsx workbook',
            );
        }
        $eocd = self::endOfDirectory($bytes);
        if ($eocd < 0) {
            throw new XlsxError(
                strlen($bytes) >= 4 && self::LOCAL === self::u32($bytes, 0)
                    ? self::CORRUPT
                    : 'The file is not an .xlsx workbook (it is not a zip archive)',
            );
        }
        $disk = self::u16($bytes, $eocd + 4);
        $directoryDisk = self::u16($bytes, $eocd + 6);
        $entriesHere = self::u16($bytes, $eocd + 8);
        $count = self::u16($bytes, $eocd + 10);
        $directorySize = self::u32($bytes, $eocd + 12);
        $directoryOffset = self::u32($bytes, $eocd + 16);
        if (
            ($eocd >= 20 && self::ZIP64_LOCATOR === self::u32($bytes, $eocd - 20))
            || 0xffff === $count
            || 0xffffffff === $directorySize
            || 0xffffffff === $directoryOffset
        ) {
            throw new XlsxError(self::ZIP64);
        }
        if (0 !== $disk || 0 !== $directoryDisk || $entriesHere !== $count) {
            throw new XlsxError('Zip archives split across several disks are not supported');
        }
        if ($directoryOffset + $directorySize > $eocd) {
            throw new XlsxError(self::CORRUPT);
        }
        $entries = [];
        $at = $directoryOffset;
        for ($i = 0; $i < $count; ++$i) {
            if ($at + 46 > $eocd || self::CENTRAL !== self::u32($bytes, $at)) {
                throw new XlsxError(self::CORRUPT);
            }
            $nameLength = self::u16($bytes, $at + 28);
            $entry = [
                'index' => $i,
                'raw' => '',
                'flags' => self::u16($bytes, $at + 8),
                'method' => self::u16($bytes, $at + 10),
                'compressed' => self::u32($bytes, $at + 20),
                'size' => self::u32($bytes, $at + 24),
                'local' => self::u32($bytes, $at + 42),
            ];
            if (in_array(0xffffffff, [$entry['compressed'], $entry['size'], $entry['local']], true)) {
                throw new XlsxError(self::ZIP64);
            }
            if ($at + 46 + $nameLength > $eocd) {
                throw new XlsxError(self::CORRUPT);
            }
            $entry['raw'] = substr($bytes, $at + 46, $nameLength);
            $name = self::normalName($entry['raw']);
            if (null !== $name && ! isset($entries[$name])) {
                $entries[$name] = $entry;
            }
            $at += 46 + $nameLength + self::u16($bytes, $at + 30) + self::u16($bytes, $at + 32);
        }

        return new self($bytes, $path, $entries, $zipArchive && class_exists(ZipArchive::class), $maxEntryBytes);
    }

    public function has(string $name): bool
    {
        return isset($this->entries[$name]);
    }

    /**
     * The part's uncompressed bytes in chunks. Refused before reading when the entry is encrypted, uses another
     * method, declares more than `$maxBytes` (at most the archive's entry limit) or expands more than 200 times;
     * refused while reading once more bytes arrive than it declared, or fewer.
     *
     * @return Generator<int, string>
     * @throws XlsxError
     */
    public function chunks(string $name, ?int $maxBytes = null): Generator
    {
        $entry = $this->entries[$name] ?? null;
        if (null === $entry) {
            throw new XlsxError('The workbook has no part ' . $name);
        }
        if (0 !== ($entry['flags'] & self::ENCRYPTED)) {
            throw new XlsxError('The workbook is encrypted');
        }
        if (self::STORED !== $entry['method'] && self::DEFLATED !== $entry['method']) {
            throw new XlsxError(sprintf(
                'The part %s uses compression method %d; only stored and deflate are supported',
                $name,
                $entry['method'],
            ));
        }
        $cap = min($maxBytes ?? $this->maxEntryBytes, $this->maxEntryBytes);
        if ($entry['size'] > $cap) {
            throw new XlsxError(sprintf('The part %s is larger than %d bytes', $name, $cap));
        }
        if ($entry['size'] > self::MAX_RATIO * max($entry['compressed'], 1)) {
            throw new XlsxError(sprintf(
                'The part %s expands more than %d times; the file may be a zip bomb',
                $name,
                self::MAX_RATIO,
            ));
        }
        $local = $entry['local'];
        if ($local + 30 > strlen($this->bytes) || self::LOCAL !== self::u32($this->bytes, $local)) {
            throw new XlsxError(self::CORRUPT);
        }
        $start = $local + 30 + self::u16($this->bytes, $local + 26) + self::u16($this->bytes, $local + 28);
        if ($start + $entry['compressed'] > strlen($this->bytes)) {
            throw new XlsxError(self::CORRUPT);
        }

        $count = 0;
        $source = $this->zipArchive ? $this->zipArchiveChunks($entry) : $this->zlibChunks($entry, $start, $name);
        foreach ($source as $chunk) {
            $count += strlen($chunk);
            if ($count > $entry['size']) {
                throw new XlsxError(sprintf('The part %s is larger than it declares', $name));
            }
            yield $chunk;
        }
        if ($count !== $entry['size']) {
            throw new XlsxError(sprintf('The part %s is corrupt', $name));
        }
    }

    /**
     * @param  Entry $entry
     * @return Generator<int, string>
     */
    private function zipArchiveChunks(array $entry): Generator
    {
        if (null === $this->zip) {
            $zip = new ZipArchive();
            if (true !== $zip->open($this->path, ZipArchive::RDONLY)) {
                throw new XlsxError(self::CORRUPT);
            }
            $this->zip = $zip;
        }
        // By index where PHP has it (8.2), so two entries of one name can't be confused; by name on 8.1.
        $stream = PHP_VERSION_ID >= 80200
            ? $this->zip->getStreamIndex($entry['index'])
            : $this->zip->getStream($entry['raw']);
        if (! is_resource($stream)) {
            throw new XlsxError(self::CORRUPT);
        }
        try {
            while (! feof($stream)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fread, WordPress.PHP.NoSilencedErrors.Discouraged
                $chunk = @fread($stream, self::CHUNK);
                if (false === $chunk) {
                    throw new XlsxError(sprintf('The part %s is corrupt', $entry['raw']));
                }
                if ('' !== $chunk) {
                    yield $chunk;
                }
            }
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
            fclose($stream);
        }
    }

    /**
     * @param  Entry $entry
     * @return Generator<int, string>
     */
    private function zlibChunks(array $entry, int $start, string $name): Generator
    {
        $end = $start + $entry['compressed'];
        if (self::STORED === $entry['method']) {
            for ($at = $start; $at < $end; $at += self::CHUNK) {
                yield substr($this->bytes, $at, min(self::CHUNK, $end - $at));
            }
            return;
        }
        if (! function_exists('inflate_init')) {
            throw new XlsxError('Reading .xlsx files needs the PHP extension zip or zlib');
        }
        $inflate = inflate_init(ZLIB_ENCODING_RAW);
        if (false === $inflate) {
            throw new XlsxError(sprintf('The part %s is corrupt', $name));
        }
        for ($at = $start; $at < $end; $at += self::FEED) {
            $last = $at + self::FEED >= $end;
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            $out = @inflate_add(
                $inflate,
                substr($this->bytes, $at, min(self::FEED, $end - $at)),
                $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH,
            );
            if (false === $out) {
                throw new XlsxError(sprintf('The part %s is corrupt', $name));
            }
            if ('' !== $out) {
                yield $out;
            }
        }
    }

    /** An entry name as used for lookups, or null for a name that could escape the archive. */
    private static function normalName(string $raw): ?string
    {
        $name = str_replace('\\', '/', $raw);
        if (str_starts_with($name, '/') || in_array('..', explode('/', $name), true)) {
            return null;
        }

        return $name;
    }

    /** The offset of the end-of-central-directory record, searched backwards past any comment. */
    private static function endOfDirectory(string $bytes): int
    {
        $last = strlen($bytes) - self::EOCD_SIZE;
        for ($at = $last; $at >= 0 && $at >= $last - self::COMMENT_MAX; --$at) {
            if (self::EOCD !== self::u32($bytes, $at)) {
                continue;
            }
            if ($at + self::EOCD_SIZE + self::u16($bytes, $at + 20) === strlen($bytes)) {
                return $at;
            }
        }

        return -1;
    }

    private static function u16(string $bytes, int $at): int
    {
        return ord($bytes[$at]) | (ord($bytes[$at + 1]) << 8);
    }

    private static function u32(string $bytes, int $at): int
    {
        return ord($bytes[$at]) | (ord($bytes[$at + 1]) << 8) | (ord($bytes[$at + 2]) << 16)
            | (ord($bytes[$at + 3]) << 24);
    }
}
