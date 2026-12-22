<?php

declare(strict_types=1);

// Files that can be larger than memory are streamed in chunks with PHP's stream functions: WP_Filesystem only
// reads and writes whole files (Plugin Check).
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread

namespace FluxImporter\Media;

/**
 * What a downloaded file is (EmDash's `sniffMime`, `looksLikeMarkup`, `mediaTypeOf`, `mediaFilename`,
 * `sources/media-fetch.ts`; spec I9), and whether the site takes it: EmDash's upload allowlist and the types
 * WordPress allows (`get_allowed_mime_types()`), an image type for an `image` mapping.
 */
final class MediaTypes
{
    /** EmDash's `UPLOAD_ALLOWLIST`; entries ending in `/` match as prefixes. SVG is left out on purpose. */
    public const ALLOWLIST = [
        'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif', 'image/jxl', 'video/', 'audio/',
        'application/pdf',
    ];

    public const MAX_FILENAME_LENGTH = 100;

    /** The extension a file is stored under, by type. */
    public const EXTENSIONS = [
        'image/png' => '.png',
        'image/jpeg' => '.jpg',
        'image/gif' => '.gif',
        'image/webp' => '.webp',
        'image/avif' => '.avif',
        'image/jxl' => '.jxl',
        'application/pdf' => '.pdf',
        'video/mp4' => '.mp4',
        'video/quicktime' => '.mov',
        'video/webm' => '.webm',
        'video/x-matroska' => '.mkv',
        'video/ogg' => '.ogv',
        'audio/ogg' => '.ogg',
        'audio/mpeg' => '.mp3',
        'audio/wav' => '.wav',
        'audio/mp4' => '.m4a',
    ];

    /** Audio and video types by URL extension, for a response that names no type. */
    private const EXTENSION_TYPES = [
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'mov' => 'video/quicktime',
        'webm' => 'video/webm',
        'mkv' => 'video/x-matroska',
        'ogv' => 'video/ogg',
        'ogg' => 'audio/ogg',
        'oga' => 'audio/ogg',
        'mp3' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
    ];

    /** ISO base media brands of MP4 and 3GPP video; an unknown brand is not guessed at. */
    private const MP4_BRANDS = [
        'isom', 'iso2', 'iso3', 'iso4', 'iso5', 'iso6', 'mp41', 'mp42', 'mp71', 'avc1', 'dash', 'M4V ', 'M4VH',
        'M4VP', '3gp4', '3gp5', '3gp6', '3gp7', '3ge6', '3ge7', '3gg6', '3g2a', '3g2b', '3g2c', 'f4v ',
    ];

    /** ISO base media brands that are images (HEIF/AVIF). */
    private const IMAGE_BRANDS = [
        'avif' => 'image/avif',
        'avis' => 'image/avif',
        'heic' => 'image/heic',
        'heix' => 'image/heic',
        'hevc' => 'image/heic',
        'hevx' => 'image/heic',
        'mif1' => 'image/heif',
        'msf1' => 'image/heif',
    ];

    private const MEDIA_TYPE = '/^[a-z0-9][a-z0-9.+-]*\/[a-z0-9][a-z0-9.+-]*$/D';

    /**
     * The type the bytes show, or null when they match none of the formats the importer knows.
     */
    public static function sniff(string $bytes): ?string
    {
        $at = static fn (int $offset, string $text): bool => substr($bytes, $offset, strlen($text)) === $text;
        if ($at(0, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }
        if ($at(0, "\xff\xd8\xff")) {
            return 'image/jpeg';
        }
        if ($at(0, 'GIF87a') || $at(0, 'GIF89a')) {
            return 'image/gif';
        }
        if ($at(0, 'RIFF') && $at(8, 'WEBP')) {
            return 'image/webp';
        }
        if ($at(0, 'RIFF') && $at(8, 'WAVE')) {
            return 'audio/wav';
        }
        if ($at(4, 'ftyp')) {
            return self::ftyp($bytes);
        }
        if ($at(0, "\xff\x0a") || $at(0, "\x00\x00\x00\x0cJXL \x0d\x0a\x87\x0a")) {
            return 'image/jxl';
        }
        if ($at(0, '%PDF-')) {
            return 'application/pdf';
        }
        if ($at(0, "\x1a\x45\xdf\xa3")) {
            return str_contains(substr($bytes, 4, 60), 'webm') ? 'video/webm' : 'video/x-matroska';
        }
        if ($at(0, 'OggS')) {
            return str_contains(substr($bytes, 0, 128), "\x80theora") ? 'video/ogg' : 'audio/ogg';
        }
        if ($at(0, 'ID3')) {
            return 'audio/mpeg';
        }
        if (strlen($bytes) > 1 && "\xff" === $bytes[0] && 0xe2 === (ord($bytes[1]) & 0xe6)) {
            return 'audio/mpeg';
        }

        return null;
    }

    /**
     * Whether the file starts with `<` after a byte order mark and whitespace (HTML, SVG, XML), or holds nothing but
     * whitespace. The whole file is read past leading whitespace, so padding can't hide markup.
     */
    public static function looksLikeMarkup(string $path): bool
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen, Generic.PHP.ForbiddenFunctions.Found
        $handle = fopen($path, 'rb');
        if (false === $handle) {
            return false;
        }
        try {
            $first = true;
            $size = 0;
            while (! feof($handle)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fread
                $chunk = (string) fread($handle, 65536);
                $size += strlen($chunk);
                if ($first) {
                    $first = false;
                    if (str_starts_with($chunk, "\xef\xbb\xbf")) {
                        $chunk = substr($chunk, 3);
                    } elseif (str_starts_with($chunk, "\xfe\xff") || str_starts_with($chunk, "\xff\xfe")) {
                        $chunk = substr($chunk, 2);
                    }
                }
                $rest = ltrim($chunk, "\x00\x09\x0a\x0c\x0d\x20");
                if ('' !== $rest) {
                    return '<' === $rest[0];
                }
            }

            return $size > 0;
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose
            fclose($handle);
        }
    }

    /**
     * The file's type, decided by its bytes (`mediaTypeOf`): markup is refused whatever the header says; a type the
     * bytes show wins; otherwise a `video/*` or `audio/*` `Content-Type` is taken, an image or PDF header the bytes
     * don't confirm is refused, and only a missing or `application/octet-stream` header falls back to the URL's
     * extension (audio and video only).
     *
     * @return array{ok: true, mime: string}|array{ok: false, message: string}
     */
    public static function of(string $path, ?string $contentType, string $url): array
    {
        if (self::looksLikeMarkup($path)) {
            return ['ok' => false, 'message' => 'The file is markup (HTML, SVG or XML), which is never imported'];
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, Generic.PHP.ForbiddenFunctions.Found -- a local file's first bytes
        $head = (string) file_get_contents($path, false, null, 0, 128);
        $sniffed = self::sniff($head);
        if (null !== $sniffed) {
            return ['ok' => true, 'mime' => $sniffed];
        }
        $header = strtolower(trim(explode(';', (string) $contentType)[0]));
        if ('' !== $header && 1 !== preg_match(self::MEDIA_TYPE, $header)) {
            return ['ok' => false, 'message' => 'The server sent a content type that is not valid'];
        }
        if (str_starts_with($header, 'video/') || str_starts_with($header, 'audio/')) {
            return ['ok' => true, 'mime' => $header];
        }
        if (str_starts_with($header, 'image/') || 'application/pdf' === $header) {
            return ['ok' => false, 'message' => 'The type the server declared does not match the file'];
        }
        if ('' === $header || 'application/octet-stream' === $header) {
            $byExtension = self::EXTENSION_TYPES[self::extension($url)] ?? null;
            return null === $byExtension
                ? ['ok' => false, 'message' => 'The file\'s type could not be recognized']
                : ['ok' => true, 'mime' => $byExtension];
        }

        return ['ok' => false, 'message' => 'The site does not accept the type the server declared'];
    }

    /**
     * Why a file of type `$mime` can't be stored for a mapping of `$kind`, or null (EmDash's `mediaTypeProblem`): it
     * must be in EmDash's allowlist and among the types WordPress allows, and an image for an `image` mapping.
     *
     * @param list<string>|null $allowed The types WordPress allows; `get_allowed_mime_types()` by default.
     */
    public static function problem(string $mime, string $kind, ?array $allowed = null): ?string
    {
        $type = strtolower(trim(explode(';', $mime)[0]));
        $allowed ??= array_values(get_allowed_mime_types());
        $listed = false;
        foreach (self::ALLOWLIST as $entry) {
            $listed = $listed || (str_ends_with($entry, '/') ? str_starts_with($type, $entry) : $type === $entry);
        }
        if (! $listed || ! in_array($type, $allowed, true)) {
            return sprintf('The site does not accept %s uploads', $type);
        }
        if ('image' === $kind && ! str_starts_with($type, 'image/')) {
            return sprintf('An image mapping can\'t take %s', $type);
        }

        return null;
    }

    /**
     * The library filename (`mediaFilename`): `$name` (an attachment's `filename`, template-format.md §12.2) or else
     * the URL's last path segment, percent-decoded, reduced to `[A-Za-z0-9._-]`, at most 100 characters, `media` when
     * nothing is left, its extension replaced by the type's own (`.bin` for a type without one).
     */
    public static function filename(string $url, string $mime, ?string $name = null): string
    {
        $path = '/' . (string) wp_parse_url($url, PHP_URL_PATH);
        $last = $name ?? rawurldecode(substr($path, (int) strrpos($path, '/') + 1));
        $extension = self::EXTENSIONS[$mime] ?? '.bin';
        $stem = (string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $last);
        $stem = (string) preg_replace('/\.[A-Za-z0-9]{1,10}$/D', '', $stem);
        $stem = (string) preg_replace('/^[.-]+|[.-]+$/D', '', $stem);
        $stem = substr($stem, 0, self::MAX_FILENAME_LENGTH - strlen($extension));
        $stem = (string) preg_replace('/[.-]+$/D', '', $stem);

        return ('' === $stem ? 'media' : $stem) . $extension;
    }

    private static function ftyp(string $bytes): ?string
    {
        $brand = substr($bytes, 8, 4);
        $size = min((int) (unpack('N', str_pad(substr($bytes, 0, 4), 4, "\0"))[1] ?? 0), 64, strlen($bytes));
        for ($at = 16; $at + 4 <= $size; $at += 4) {
            $compatible = substr($bytes, $at, 4);
            if ('avif' === $compatible || 'avis' === $compatible) {
                return 'image/avif';
            }
        }
        if (isset(self::IMAGE_BRANDS[$brand])) {
            return self::IMAGE_BRANDS[$brand];
        }
        if ('qt  ' === $brand) {
            return 'video/quicktime';
        }
        if ('M4A ' === $brand || 'M4B ' === $brand) {
            return 'audio/mp4';
        }

        return in_array($brand, self::MP4_BRANDS, true) ? 'video/mp4' : null;
    }

    private static function extension(string $url): string
    {
        $path = '/' . (string) wp_parse_url($url, PHP_URL_PATH);
        $last = substr($path, (int) strrpos($path, '/') + 1);
        $dot = strrpos($last, '.');

        return false === $dot ? '' : strtolower(substr($last, $dot + 1));
    }
}
