<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Readers;

use FluxImporter\Utils\Utf8;
use RuntimeException;

/**
 * One XML record element as EmDash reads it (sources/xml-record.ts): an element without attributes or child elements
 * is its text; otherwise an object with `@attributes`, child elements (repeats as a list) and `#text` when the text
 * isn't blank. The record element is always an object. Comments and processing instructions are ignored, CDATA is
 * text, and only the five predefined entities and character references are decoded.
 *
 * @phpstan-type Frame array{
 *     name: string, attrs: list<array{0: string, 1: string}>, children: array<string, list<mixed>>, text: string
 * }
 */
final class XmlRecordParser
{
    private const NOT_BLANK = '/[^ \t\r\n]/';

    private const PREDEFINED = ['lt' => '<', 'gt' => '>', 'amp' => '&', 'quot' => '"', 'apos' => "'"];

    private string $src = '';

    private int $i = 0;

    /**
     * Parses one record's bytes; a failure is the record's problem (`invalid_record`).
     *
     * @return array{value?: mixed, error?: array{code: string, message: string}}
     */
    public static function parse(string $bytes, bool $keepBlankText = false): array
    {
        if (null === ByteSource::utf8($bytes)) {
            return ['error' => ['code' => 'invalid_record', 'message' => 'The record is not valid UTF-8']];
        }
        try {
            return ['value' => (new self())->record($bytes, $keepBlankText)];
        } catch (RuntimeException $e) {
            return ['error' => ['code' => 'invalid_record', 'message' => 'Invalid XML: ' . $e->getMessage()]];
        }
    }

    /**
     * @throws RuntimeException On markup the record can't hold.
     */
    private function record(string $xml, bool $keepBlankText): mixed
    {
        $this->src = (string) preg_replace('/\r\n?/', "\n", $xml);
        $this->i = 0;
        /** @var list<Frame> $stack */
        $stack = [];
        $src = $this->src;
        $length = strlen($src);
        if ('<' !== ($src[0] ?? '')) {
            self::fail('A record must start with an element');
        }
        for (;;) {
            if ($this->i >= $length) {
                self::fail('Unexpected end of record');
            }
            if (str_starts_with(substr($src, $this->i, 4), '<!--')) {
                $this->i += 4;
                $this->skipPast('-->', 'comment');
            } elseif ('<![CDATA[' === substr($src, $this->i, 9)) {
                $this->i += 9;
                $cdata = $this->skipPast(']]>', 'CDATA section');
                if ([] !== $stack) {
                    $stack[count($stack) - 1]['text'] .= $cdata;
                }
            } elseif ('<?' === substr($src, $this->i, 2)) {
                $this->i += 2;
                $this->skipPast('?>', 'processing instruction');
            } elseif ('<!' === substr($src, $this->i, 2)) {
                self::fail('Declarations are not allowed inside a record');
            } elseif ('</' === substr($src, $this->i, 2)) {
                $this->i += 2;
                $closing = $this->name();
                $this->space();
                if ('>' !== ($src[$this->i] ?? '')) {
                    self::fail(sprintf('Expected ">" after </%s', ByteSource::shortName($closing)));
                }
                ++$this->i;
                /** @var Frame|null $frame */
                $frame = array_pop($stack);
                if (null === $frame || $frame['name'] !== $closing) {
                    self::fail(sprintf('Unexpected </%s>', ByteSource::shortName($closing)));
                }
                $value = self::finish($frame, [] === $stack, $keepBlankText);
                if ([] === $stack) {
                    if (1 === preg_match(self::NOT_BLANK, substr($src, $this->i))) {
                        self::fail('Content after the record element');
                    }
                    return $value;
                }
                $stack[count($stack) - 1]['children'][$frame['name']][] = $value;
            } elseif ('<' === $src[$this->i]) {
                ++$this->i;
                $frame = ['name' => $this->name(), 'attrs' => [], 'children' => [], 'text' => ''];
                $seen = [];
                for (;;) {
                    $before = $this->i;
                    $this->space();
                    if ('/>' === substr($src, $this->i, 2) || '>' === ($src[$this->i] ?? '')) {
                        break;
                    }
                    if ($this->i === $before) {
                        $shown = ByteSource::shortName($frame['name']);
                        self::fail(sprintf('Expected a space before attribute in <%s>', $shown));
                    }
                    $attr = $this->name();
                    $quoted = ByteSource::shortName($attr);
                    $this->space();
                    if ('=' !== ($src[$this->i] ?? '')) {
                        self::fail(sprintf('Expected "=" after attribute %s', $quoted));
                    }
                    ++$this->i;
                    $this->space();
                    $quote = $src[$this->i] ?? '';
                    if ('"' !== $quote && "'" !== $quote) {
                        self::fail(sprintf('Attribute %s must be quoted', $quoted));
                    }
                    ++$this->i;
                    $raw = $this->skipPast($quote, 'attribute ' . $quoted);
                    if (str_contains($raw, '<')) {
                        self::fail(sprintf('"<" is not allowed in attribute %s', $quoted));
                    }
                    if (isset($seen[$attr])) {
                        self::fail(sprintf('Duplicate attribute %s', $quoted));
                    }
                    $seen[$attr] = true;
                    $frame['attrs'][] = [$attr, self::decodeEntities($raw)];
                }
                if ('/' === $src[$this->i]) {
                    $this->i += 2;
                    if ([] === $stack) {
                        $value = self::finish($frame, true, $keepBlankText);
                        if (1 === preg_match(self::NOT_BLANK, substr($src, $this->i))) {
                            self::fail('Content after the record element');
                        }
                        return $value;
                    }
                    $child = self::finish($frame, false, $keepBlankText);
                    $stack[count($stack) - 1]['children'][$frame['name']][] = $child;
                } else {
                    ++$this->i;
                    // A cap inside the record too (contract §1): an unbounded stack of nested arrays crashes PHP
                    // when it is freed. The record fails; the job goes on.
                    if (count($stack) >= ByteSource::MAX_NESTING) {
                        self::fail(sprintf('Elements are nested deeper than %d levels', ByteSource::MAX_NESTING));
                    }
                    $stack[] = $frame;
                }
            } else {
                $next = strpos($src, '<', $this->i);
                $raw = substr($src, $this->i, (false === $next ? $length : $next) - $this->i);
                $this->i += strlen($raw);
                if ([] === $stack) {
                    self::fail('Text outside the record element');
                }
                $stack[count($stack) - 1]['text'] .= self::decodeEntities($raw);
            }
        }
    }

    /**
     * @param Frame $frame
     */
    private static function finish(array $frame, bool $isRecord, bool $keepBlankText): mixed
    {
        $text = $frame['text'];
        if (! $isRecord && [] === $frame['attrs'] && [] === $frame['children']) {
            return $text;
        }
        $entries = [];
        foreach ($frame['attrs'] as [$name, $value]) {
            $entries['@' . $name] = $value;
        }
        foreach ($frame['children'] as $name => $values) {
            $entries[(string) $name] = 1 === count($values) ? $values[0] : $values;
        }
        if ($keepBlankText ? '' !== $text : 1 === preg_match(self::NOT_BLANK, $text)) {
            $entries['#text'] = $text;
        }

        return [] === $entries ? \FluxImporter\Expressions\JsonValue::emptyObject() : $entries;
    }

    private function name(): string
    {
        if (1 !== preg_match('/[^\s\/>=<"\'&!?]+/A', $this->src, $m, 0, $this->i)) {
            self::fail(sprintf('Expected a name at character %d', $this->i));
        }
        $this->i += strlen($m[0]);
        if (1 !== preg_match(SourcePaths::XML_NAME, $m[0])) {
            self::fail(sprintf('Invalid name "%s"', ByteSource::shortName($m[0])));
        }

        return $m[0];
    }

    private function space(): void
    {
        $this->i += strspn($this->src, " \t\n\r", $this->i);
    }

    private function skipPast(string $end, string $what): string
    {
        $at = strpos($this->src, $end, $this->i);
        if (false === $at) {
            self::fail('Unterminated ' . $what);
        }
        $body = substr($this->src, $this->i, $at - $this->i);
        $this->i = $at + strlen($end);

        return $body;
    }

    private static function decodeEntities(string $raw): string
    {
        if (! str_contains($raw, '&')) {
            return $raw;
        }

        return (string) preg_replace_callback(
            '/&([^;&\s<]{0,32})(;?)/u',
            static function (array $m): string {
                [, $name, $semicolon] = $m;
                if ('' === $semicolon) {
                    self::fail('"&" must start an entity such as &amp;');
                }
                if (isset(self::PREDEFINED[$name])) {
                    return self::PREDEFINED[$name];
                }
                $code = -1;
                if (1 === preg_match('/^#x([0-9a-fA-F]{1,6})$/D', $name, $hex)) {
                    $code = (int) hexdec($hex[1]);
                } elseif (1 === preg_match('/^#([0-9]{1,7})$/D', $name, $dec)) {
                    $code = (int) $dec[1];
                }
                if (-1 === $code) {
                    self::fail(sprintf('Unknown entity &%s;', $name));
                }
                $valid = 0x9 === $code || 0xA === $code || 0xD === $code
                    || ($code >= 0x20 && $code <= 0x10FFFF && ! ($code >= 0xD800 && $code <= 0xDFFF));
                if (! $valid) {
                    self::fail(sprintf('Invalid character reference &%s;', $name));
                }

                return Utf8::chr($code);
            },
            $raw,
        );
    }

    private static function fail(string $message): never
    {
        throw new RuntimeException($message);
    }
}
