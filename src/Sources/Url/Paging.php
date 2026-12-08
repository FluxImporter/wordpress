<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Url;

use FluxImporter\Media\MediaUrl;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\ProviderError;
use stdClass;

/**
 * API paging for URL sources (`source.paging`, `template-format.md` §10; EmDash `sources/paging.ts`): the template
 * problems, the next request of each kind, a page read once, and what each page adds to the merged staged file. The
 * URL provider (`UrlProvider`) makes the requests and keeps where a paged fetch stands between steps; this class never
 * touches the network.
 *
 * A paged fetch is `{format, records, paging}`: the template's `source.paging` with its format and records path.
 */
final class Paging
{
    /** `start` at most: JavaScript's largest safe integer, as on EmDash, so `start` plus the page index stays an int. */
    public const MAX_SAFE_INTEGER = 9007199254740991;

    public const MAX_PAGES = 1000;

    public const DEFAULT_PAGES = 100;

    /** The largest `size` of an `offset` kind. */
    public const MAX_SIZE = 10000;

    /** The formats `source.paging` is valid for. */
    public const FORMATS = ['json', 'jsonl'];

    /** Each kind's keys. */
    private const KEYS = [
        'link'   => ['kind', 'maxPages'],
        'next'   => ['kind', 'path', 'maxPages'],
        'page'   => ['kind', 'param', 'start', 'maxPages'],
        'offset' => ['kind', 'param', 'size', 'sizeParam', 'maxPages'],
    ];

    private const BOM = "\xEF\xBB\xBF";

    /** JSON nesting a page may have: the readers allow 1,000 levels. */
    private const DEPTH = 1100;

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * The template problems of `source.paging` (§10 "Problems"), each `[path, message]`: at `source.paging` for a
     * value that isn't an object or a format that doesn't page; at `source.paging.kind` for a missing or unknown kind,
     * or `next` on JSON Lines; at `source.paging.<key>` for a missing, mistyped or out-of-range key, and for each key
     * the kind doesn't take.
     *
     * @return list<array{string, string}>
     */
    public static function problems(mixed $paging, string $format): array
    {
        $at = 'source.paging';
        $p = self::map($paging);
        if (null === $p) {
            return [[$at, 'Invalid input: expected object']];
        }
        $out = [];
        if (! in_array($format, self::FORMATS, true)) {
            $out[] = [$at, 'source.paging is only allowed for json and jsonl'];
        }
        $kind = $p['kind'] ?? null;
        if (! is_string($kind) || ! array_key_exists($kind, self::KEYS)) {
            $out[] = [$at . '.kind', 'Invalid input: kind is one of "link", "next", "page" or "offset"'];
            return $out;
        }
        if ('next' === $kind && 'jsonl' === $format) {
            $out[] = [
                $at . '.kind',
                'A "next" kind reads its URL from a JSON document; use another kind for jsonl',
            ];
        }
        foreach (array_keys($p) as $key) {
            if (! in_array($key, self::KEYS[$kind], true)) {
                $out[] = [$at . '.' . $key, sprintf('Unknown key "%s"', $key)];
            }
        }
        $text = static function (string $key) use ($p, $at, &$out): void {
            $value = $p[$key] ?? null;
            if (! is_string($value) || '' === $value) {
                $out[] = [$at . '.' . $key, sprintf('%s is a non-empty string', $key)];
            }
        };
        $whole = static function (string $key, int $min, int $max, bool $required) use ($p, $at, &$out): void {
            if (! array_key_exists($key, $p)) {
                if ($required) {
                    $out[] = [$at . '.' . $key, sprintf('%s is required', $key)];
                }
                return;
            }
            if (null === self::integer($p[$key], $min, $max)) {
                $out[] = [$at . '.' . $key, PHP_INT_MAX === $max
                    ? sprintf('%s is a whole number, %d or more', $key, $min)
                    : sprintf('%s is a whole number from %d to %s', $key, $min, number_format($max))];
            }
        };
        if ('next' === $kind) {
            $text('path');
        }
        if ('page' === $kind || 'offset' === $kind) {
            $text('param');
        }
        if ('page' === $kind) {
            $whole('start', 0, self::MAX_SAFE_INTEGER, false);
        }
        if ('offset' === $kind) {
            $whole('size', 1, self::MAX_SIZE, true);
            if (array_key_exists('sizeParam', $p)) {
                $text('sizeParam');
                if (is_string($p['sizeParam']) && ($p['param'] ?? null) === $p['sizeParam']) {
                    $out[] = [$at . '.sizeParam', 'sizeParam must differ from param'];
                }
            }
        }
        $whole('maxPages', 1, self::MAX_PAGES, false);

        return $out;
    }

    /**
     * The paged fetch a template's `source` block asks for, or null: none without `source.paging`, for a format that
     * doesn't page, or for paging that isn't valid (a job then reports it).
     *
     * @return array{format: string, records: ?string, paging: array<string, mixed>}|null
     */
    public static function of(mixed $source): ?array
    {
        $s = self::map($source);
        if (null === $s || ! array_key_exists('paging', $s)) {
            return null;
        }
        $format = is_string($s['format'] ?? null) ? $s['format'] : 'csv';
        $paging = self::map($s['paging']);
        if (null === $paging || [] !== self::problems($paging, $format)) {
            return null;
        }
        $records = $s['records'] ?? null;

        return [
            'format' => $format,
            'records' => is_string($records) && 'json' === $format ? $records : null,
            'paging' => $paging,
        ];
    }

    /**
     * What a paged fetch's file depends on, as one string (EmDash `pagedKey`): the format, the records path and the
     * paging, without `maxPages` (a fetch that succeeded read every page whatever it was) and with `start` filled in.
     * Saved as `lastFetch.paged`, so a job can tell a whole feed from page 1.
     *
     * @param array{format: string, records: ?string, paging: array<string, mixed>} $paged
     */
    public static function key(array $paged): string
    {
        $p = $paged['paging'];
        $fields = ['kind' => $p['kind']];
        if ('next' === $p['kind']) {
            $fields['path'] = $p['path'];
        }
        if ('page' === $p['kind']) {
            $fields['param'] = $p['param'];
            $fields['start'] = (int) ($p['start'] ?? 1);
        }
        if ('offset' === $p['kind']) {
            $fields['param'] = $p['param'];
            $fields['size'] = (int) $p['size'];
            if (isset($p['sizeParam'])) {
                $fields['sizeParam'] = $p['sizeParam'];
            }
        }

        return (string) wp_json_encode([$paged['format'], $paged['records'], $fields], self::JSON_FLAGS);
    }

    /**
     * @param array<string, mixed> $paging
     */
    public static function maxPages(array $paging): int
    {
        return (int) ($paging['maxPages'] ?? self::DEFAULT_PAGES);
    }

    /**
     * The first request: the source URL, with the `page` or `offset` kind's parameters set.
     *
     * @param array<string, mixed> $paging
     */
    public static function firstUrl(array $paging, string $source): string
    {
        return self::numbered($paging, $source, 0, 0) ?? $source;
    }

    /**
     * `$url` with the query parameter `$name` set to `$value` (§10 "Requests"): the first occurrence of the name keeps
     * its place and takes the value, later ones are removed, and it is appended when there is none. Every other
     * parameter keeps its text and order, the fragment is kept, and the name is form-encoded.
     */
    public static function withParam(string $url, string $name, int $value): string
    {
        $hash = strpos($url, '#');
        $fragment = false === $hash ? '' : substr($url, $hash);
        $rest = false === $hash ? $url : substr($url, 0, $hash);
        $question = strpos($rest, '?');
        $base = false === $question ? $rest : substr($rest, 0, $question);
        $query = false === $question ? '' : substr($rest, $question + 1);
        $pair = self::formEncode($name) . '=' . $value;
        $kept = [];
        $placed = false;
        foreach ('' === $query ? [] : explode('&', $query) as $piece) {
            $eq = strpos($piece, '=');
            if (urldecode(false === $eq ? $piece : substr($piece, 0, $eq)) !== $name) {
                $kept[] = $piece;
            } elseif (! $placed) {
                $kept[] = $pair;
                $placed = true;
            }
        }
        if (! $placed) {
            $kept[] = $pair;
        }

        return $base . '?' . implode('&', $kept) . $fragment;
    }

    /**
     * The target of the first `Link` entry whose `rel` holds the token `next` (case-insensitive), or null. `$header`
     * is every `Link` field joined with ", ", as the transport gives them (EmDash `linkNext`).
     */
    public static function linkNext(?string $header): ?string
    {
        if (null === $header) {
            return null;
        }
        $s = $header;
        $n = strlen($s);
        $i = 0;
        while ($i < $n) {
            $open = strpos($s, '<', $i);
            if (false === $open) {
                return null;
            }
            $close = strpos($s, '>', $open + 1);
            if (false === $close) {
                return null;
            }
            $target = substr($s, $open + 1, $close - $open - 1);
            $rel = null;
            $j = $close + 1;
            while ($j < $n) {
                $c = $s[$j];
                if (',' === $c) {
                    $j++;
                    break;
                }
                if (';' !== $c) {
                    $j++;
                    continue;
                }
                $j++;
                $j += strspn($s, " \t", $j);
                $nameLength = strcspn($s, "=;, \t\r\n", $j);
                $name = substr($s, $j, $nameLength);
                $j += $nameLength;
                $j += strspn($s, " \t", $j);
                $value = '';
                if ($j < $n && '=' === $s[$j]) {
                    $j++;
                    $j += strspn($s, " \t", $j);
                    if ($j < $n && '"' === $s[$j]) {
                        $j++;
                        while ($j < $n && '"' !== $s[$j]) {
                            if ('\\' === $s[$j]) {
                                $j++;
                            }
                            $value .= $s[$j] ?? '';
                            $j++;
                        }
                        $j++;
                    } else {
                        $valueLength = strcspn($s, "; ,\t\r\n", $j);
                        $value = substr($s, $j, $valueLength);
                        $j += $valueLength;
                    }
                }
                if ('rel' === strtolower($name) && null === $rel) {
                    $rel = $value;
                }
            }
            $tokens = null === $rel ? [] : (array) preg_split('/[ \t]+/', $rel);
            foreach ($tokens as $token) {
                if ('next' === strtolower((string) $token)) {
                    return $target;
                }
            }
            $i = $j;
        }

        return null;
    }

    /**
     * The next request after a page requested at `$current`, or null when there is none (`link` and `next` only).
     * `$records` are the page's records, `$read` those of the pages before it, and `$index` its position from 0. A
     * relative next URL is resolved against `$current`. A next URL whose origin isn't `$origin` (the source URL's) is
     * refused before any request is made, so no credential goes there.
     *
     * @param  array<string, mixed>  $paging
     * @param  array<string, string> $headers The page's headers, names lower-cased.
     * @throws ProviderError PAGING_OTHER_HOST; INVALID_SOURCE for a next value that isn't a URL.
     */
    public static function nextUrl(
        array $paging,
        string $current,
        array $headers,
        mixed $body,
        int $records,
        int $read,
        int $index,
        string $origin
    ): ?string {
        $number = $index + 1;
        switch ($paging['kind']) {
            case 'page':
            case 'offset':
                return self::numbered($paging, $current, $number, $read + $records);
            case 'link':
                $target = self::linkNext($headers['link'] ?? null);
                break;
            default:
                $path = (string) $paging['path'];
                $value = self::at($body, $path);
                if (null === $value || '' === $value) {
                    return null;
                }
                if (! is_string($value)) {
                    throw self::invalid(
                        sprintf('Page %d\'s "%s" is %s, not a URL', $number, $path, self::kindOf($value)),
                    );
                }
                $target = $value;
        }
        if (null === $target) {
            return null;
        }
        $next = MediaUrl::resolve(trim($target), $current);
        if (null === $next || 1 !== preg_match('/^([A-Za-z][A-Za-z0-9+.\-]*):/', $next, $m)) {
            throw self::invalid(sprintf('Page %d\'s next URL is not a valid URL', $number));
        }
        $scheme = strtolower($m[1]);
        if ('http' !== $scheme && 'https' !== $scheme) {
            throw self::otherHost($number, sprintf('a %s: URL', $scheme), $origin);
        }
        $where = self::origin($next);
        if (null === $where) {
            throw self::invalid(sprintf('Page %d\'s next URL is not a valid URL', $number));
        }
        if ($where !== $origin) {
            throw self::otherHost($number, $where, $origin);
        }

        return $next;
    }

    /**
     * A URL's origin as §10 "Same origin" compares it: scheme, host (lower-cased, internationalised names as ASCII)
     * and port, the scheme's default port filled in. Null for a URL that can't be read.
     */
    public static function origin(string $url): ?string
    {
        try {
            $parsed = UrlGuard::parse($url);
        } catch (ProviderError) {
            return null;
        }
        $host = str_contains($parsed['host'], ':') ? '[' . $parsed['host'] . ']' : $parsed['host'];

        return $parsed['scheme'] . '://' . $host . ':' . $parsed['port'];
    }

    /**
     * What a requested URL is compared by, to find a next URL that repeats one: the URL as it is requested, without
     * its fragment (never sent), hashed so the fetch's state stays small.
     */
    public static function requestKey(string $url): string
    {
        try {
            $url = UrlGuard::parse($url)['url'];
        } catch (ProviderError) {
            $url = (string) preg_replace('/#.*$/s', '', $url);
        }

        return sha1($url);
    }

    /**
     * Reads a page once. JSON: its document (objects as `stdClass`, so `{}` stays an object) and its records, at
     * `$records` or the document itself; page 1 must have an array there, and a later page with none, or `null`, has
     * no records. JSON Lines: its non-blank lines, each ended by an LF. A byte order mark at the start is dropped.
     *
     * @return array{body: mixed, records: int, items: list<mixed>, lines: string}
     * @throws ProviderError INVALID_SOURCE for invalid JSON or a records value of another type.
     */
    public static function parsePage(string $format, ?string $records, string $bytes, int $index): array
    {
        if (str_starts_with($bytes, self::BOM)) {
            $bytes = substr($bytes, 3);
        }
        if ('jsonl' === $format) {
            return self::parseLines($bytes);
        }
        $number = $index + 1;
        $body = json_decode($bytes, false, self::DEPTH);
        if (JSON_ERROR_NONE !== json_last_error()) {
            throw self::invalid(sprintf('Page %d is not valid JSON: %s', $number, json_last_error_msg()));
        }
        [$found, $value] = self::recordsValue($body, $records);
        if (is_array($value)) {
            return ['body' => $body, 'records' => count($value), 'items' => array_values($value), 'lines' => ''];
        }
        $where = null === $records ? 'The document' : '"' . $records . '"';
        if (0 === $index) {
            throw self::invalid(! $found
                ? sprintf('Page 1 has no "%s"', (string) $records)
                : sprintf('Page 1: %s is %s, not an array of records', $where, self::kindOf($value)));
        }
        // A later page without records ends the feed like an empty page.
        if (! $found || null === $value) {
            return ['body' => $body, 'records' => 0, 'items' => [], 'lines' => ''];
        }
        throw self::invalid(
            sprintf('Page %d: %s is %s, not an array of records', $number, $where, self::kindOf($value)),
        );
    }

    /**
     * The merged file around its records, from page 1's document: what comes before the records array (its `[`
     * included) and after it, written compactly (`wp_json_encode`, §10 "Merged staged file"). Without a records path
     * the document is the array.
     *
     * @return array{string, string}
     * @throws ProviderError INVALID_SOURCE when the document can't be written back.
     */
    public static function frame(mixed $body, ?string $records): array
    {
        if (null === $records) {
            return ['[', ']'];
        }
        $marker = 'flux-records-' . bin2hex(random_bytes(12));
        $keys = explode('.', $records);
        $last = (string) array_pop($keys);
        $parent = $body;
        foreach ($keys as $key) {
            $parent = $parent->{$key};
        }
        $parent->{$last} = $marker;
        $text = wp_json_encode($body, self::JSON_FLAGS);
        $quoted = '"' . $marker . '"';
        $at = is_string($text) ? strpos($text, $quoted) : false;
        if (! is_string($text) || false === $at) {
            throw self::invalid('Page 1 could not be written back as JSON');
        }

        return [substr($text, 0, $at) . '[', ']' . substr($text, $at + strlen($quoted))];
    }

    /**
     * Records as they continue the merged array: their compact JSON without its brackets.
     *
     * @param  list<mixed> $items
     * @throws ProviderError INVALID_SOURCE when they can't be written back.
     */
    public static function itemsJson(array $items): string
    {
        $text = wp_json_encode($items, self::JSON_FLAGS);
        if (! is_string($text)) {
            throw self::invalid('A page\'s records could not be written back as JSON');
        }

        return substr($text, 1, -1);
    }

    /**
     * Whether the records path names a value (own keys of objects only), and that value; the document without one.
     *
     * @return array{bool, mixed}
     */
    private static function recordsValue(mixed $doc, ?string $records): array
    {
        if (null === $records) {
            return [true, $doc];
        }
        $current = $doc;
        foreach (explode('.', $records) as $key) {
            if (! $current instanceof stdClass || ! property_exists($current, $key)) {
                return [false, null];
            }
            $current = $current->{$key};
        }

        return [true, $current];
    }

    /**
     * The value at a `from`-style path (dot-separated keys) in a document read with objects as `stdClass`; walking
     * stops at an array, which is the result (`SourcePaths::resolve`). Null when the path names nothing.
     */
    private static function at(mixed $doc, string $path): mixed
    {
        $current = $doc;
        foreach (explode('.', $path) as $key) {
            if (is_array($current)) {
                return $current;
            }
            if (! $current instanceof stdClass || ! property_exists($current, $key)) {
                return null;
            }
            $current = $current->{$key};
        }

        return $current;
    }

    /**
     * A JSON Lines page: a line is the bytes between two LFs; one of only spaces, tabs and CRs is blank and dropped;
     * every other is kept byte for byte, ended by an LF.
     *
     * @return array{body: null, records: int, items: list<mixed>, lines: string}
     */
    private static function parseLines(string $bytes): array
    {
        $lines = '';
        $records = 0;
        foreach (explode("\n", $bytes) as $line) {
            if ('' === trim($line, " \t\r")) {
                continue;
            }
            $lines .= $line . "\n";
            $records++;
        }

        return ['body' => null, 'records' => $records, 'items' => [], 'lines' => $lines];
    }

    /**
     * The URL of the request at `$index` (from 0) of a `page` or `offset` kind, after `$read` records; null for the
     * other kinds. An offset is the records read so far, not `index * size` (EmDash Ruling 33).
     *
     * @param array<string, mixed> $paging
     */
    private static function numbered(array $paging, string $url, int $index, int $read): ?string
    {
        if ('page' === $paging['kind']) {
            return self::withParam($url, (string) $paging['param'], (int) ($paging['start'] ?? 1) + $index);
        }
        if ('offset' !== $paging['kind']) {
            return null;
        }
        $at = self::withParam($url, (string) $paging['param'], $read);

        return isset($paging['sizeParam'])
            ? self::withParam($at, (string) $paging['sizeParam'], (int) $paging['size'])
            : $at;
    }

    /** `application/x-www-form-urlencoded`: alphanumerics and `*-._` stay, a space is `+`. */
    private static function formEncode(string $text): string
    {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- form encoding, as URLSearchParams.
        return str_replace('%2A', '*', urlencode($text));
    }

    /**
     * An integer from `$min` to `$max` (a whole float counts), or null.
     */
    private static function integer(mixed $value, int $min, int $max): ?int
    {
        if (is_float($value) && floor($value) === $value && abs($value) <= 9007199254740991.0) {
            $value = (int) $value;
        }

        return is_int($value) && $value >= $min && $value <= $max ? $value : null;
    }

    /**
     * An object as a PHP array with string keys, or null.
     *
     * @return array<string, mixed>|null
     */
    private static function map(mixed $value): ?array
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        } elseif (! is_array($value) || array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    private static function kindOf(mixed $value): string
    {
        return match (true) {
            null === $value => 'null',
            is_array($value) => 'an array',
            $value instanceof stdClass => 'an object',
            is_bool($value) => 'a boolean',
            is_int($value), is_float($value) => 'a number',
            default => 'a string',
        };
    }

    private static function invalid(string $message): ProviderError
    {
        return new ProviderError('INVALID_SOURCE', $message, 400);
    }

    private static function otherHost(int $number, string $where, string $origin): ProviderError
    {
        return new ProviderError('PAGING_OTHER_HOST', sprintf(
            'Page %d\'s next page is on %s, not on the source\'s %s',
            $number,
            self::shown($where),
            self::shown($origin),
        ), 400);
    }

    /**
     * An origin as people read it: the scheme's default port left out.
     */
    private static function shown(string $origin): string
    {
        return (string) preg_replace(['#^(https://.*):443$#', '#^(http://.*):80$#'], '$1', $origin);
    }
}
