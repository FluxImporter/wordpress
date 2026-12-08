<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Readers\Xlsx;

use FluxImporter\Sources\Readers\ByteSource;
use Generator;
use UnexpectedValueException;
use XMLReader;

/**
 * The elements at a path in a workbook part, as EmDash's `partElements` gives them (`sources/xlsx-workbook.ts`,
 * through `sources/xml.ts` and `sources/xml-record.ts`), read with `XMLReader` from the inflated part (spec X5, X6).
 *
 * An element is an array: `@name` for each attribute, each child element by name (repeats as a list), `#text` when
 * its text isn't empty; a child element without attributes or children is its text. Names are qualified names as
 * written. Nothing external is loaded: `LIBXML_NONET` only, and a DOCTYPE refuses the part.
 */
final class PartXml
{
    /** The largest element, counted on its names, attribute values and text. */
    public const MAX_ELEMENT_BYTES = ByteSource::MAX_RECORD_BYTES;

    private const DECLARATION_MAX = 1024;

    /**
     * Each element at `$path` ("worksheet/sheetData/row"): every element of the last name whose ancestors are exactly
     * the earlier names. With `$optional`, a part whose parent elements are missing has no elements.
     *
     * @return Generator<int, array<string, mixed>>
     * @throws XlsxError When the part is missing, too large or not valid XML.
     */
    public static function elements(
        ZipParts $parts,
        string $part,
        string $path,
        bool $optional = false,
        ?int $maxBytes = null
    ): Generator {
        self::requireXmlReader();
        $segments = explode('/', $path);
        $parents = count($segments) - 1;
        $url = PartStream::open(self::checked($parts->chunks($part, $maxBytes)));
        $reader = new XMLReader();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            if (! @$reader->open($url, null, LIBXML_NONET)) {
                self::raise($url, $part, 'The part could not be opened');
            }
            $stack = [];
            $matched = 0;
            $located = false;
            $rootSeen = false;
            $closed = false;
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            while (@$reader->read()) {
                $type = $reader->nodeType;
                if (XMLReader::DOC_TYPE === $type) {
                    throw self::invalid($part, 'DOCTYPE is not allowed');
                }
                if (XMLReader::END_ELEMENT === $type) {
                    array_pop($stack);
                    $depth = count($stack);
                    $matched = min($matched, $depth);
                    $closed = 0 === $depth;
                    if (0 === $depth && ! $located) {
                        if ($optional) {
                            self::raise($url, $part, null);
                            return;
                        }
                        throw self::invalid($part, sprintf(
                            'The document has no <%s> element',
                            implode('/', array_slice($segments, 0, $parents)),
                        ));
                    }
                    continue;
                }
                if (XMLReader::ELEMENT !== $type) {
                    continue;
                }
                $name = $reader->name;
                $empty = $reader->isEmptyElement;
                $depth = count($stack);
                if (0 === $depth) {
                    $rootSeen = true;
                    if ($name !== $segments[0]) {
                        throw self::invalid($part, sprintf(
                            'The root element is <%s>, not <%s>',
                            ByteSource::shortName($name),
                            $segments[0],
                        ));
                    }
                    if ($empty) {
                        throw self::invalid($part, sprintf('The root element <%s/> is empty', $name));
                    }
                    $stack[] = $name;
                    $matched = 1;
                    $located = $located || 1 === $parents;
                    continue;
                }
                if ($depth < $parents && $matched === $depth && $name === $segments[$depth]) {
                    if (! $empty) {
                        $stack[] = $name;
                        $matched = $depth + 1;
                        $located = $located || $matched === $parents;
                    }
                    continue;
                }
                if ($depth === $parents && $matched === $depth && $name === $segments[$depth]) {
                    $element = self::element($reader, $part);
                    if (null === $element) {
                        break;
                    }
                    libxml_use_internal_errors($previous);
                    yield $element;
                    libxml_use_internal_errors(true);
                    continue;
                }
                if (! $empty) {
                    $stack[] = $name;
                }
            }
            self::raise(
                $url,
                $part,
                $closed ? null : ($rootSeen ? 'Unterminated element' : 'The document has no root element'),
            );
        } finally {
            $reader->close();
            PartStream::release($url);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Refuses the workbook when `ext-xmlreader` isn't loaded, as `ZipParts` does without zip or zlib.
     *
     * @param  string $class The reader class, which tests replace.
     * @throws XlsxError
     */
    public static function requireXmlReader(string $class = XMLReader::class): void
    {
        if (! class_exists($class)) {
            throw new XlsxError('Reading .xlsx files needs the PHP extension xmlreader');
        }
    }

    /**
     * Ends a read: the error the part's chunks threw (a zip problem, as it is), else libxml's first error, else
     * `$fallback` when there is one.
     *
     * @throws XlsxError
     */
    private static function raise(string $url, string $part, ?string $fallback): void
    {
        $error = PartStream::release($url);
        if ($error instanceof XlsxError) {
            throw $error;
        }
        if (null !== $error) {
            throw self::invalid($part, $error->getMessage());
        }
        $errors = libxml_get_errors();
        if ([] !== $errors) {
            throw self::invalid($part, trim($errors[0]->message));
        }
        if (null !== $fallback) {
            throw self::invalid($part, $fallback);
        }
    }

    private static function invalid(string $part, string $message): XlsxError
    {
        return new XlsxError(sprintf('The part %s is not valid: %s', $part, $message));
    }

    /**
     * The element at the reader, read to its end; null when the part ends or fails inside it.
     *
     * @return array<string, mixed>|null
     * @throws XlsxError When the element is larger than 4 MiB.
     */
    private static function element(XMLReader $reader, string $part): ?array
    {
        $budget = self::MAX_ELEMENT_BYTES;
        $root = self::open($reader, $part, $budget);
        if ($reader->isEmptyElement) {
            return $root->record();
        }
        $frames = [$root];
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        while (@$reader->read()) {
            $type = $reader->nodeType;
            $top = $frames[count($frames) - 1];
            if (XMLReader::ELEMENT === $type) {
                $frame = self::open($reader, $part, $budget);
                if ($reader->isEmptyElement) {
                    $top->add($frame);
                } else {
                    $frames[] = $frame;
                }
            } elseif (XMLReader::END_ELEMENT === $type) {
                array_pop($frames);
                if ([] === $frames) {
                    return $top->record();
                }
                $frames[count($frames) - 1]->add($top);
            } elseif (
                XMLReader::TEXT === $type || XMLReader::CDATA === $type || XMLReader::WHITESPACE === $type
                || XMLReader::SIGNIFICANT_WHITESPACE === $type
            ) {
                $value = $reader->value;
                $budget -= strlen($value);
                if ($budget < 0) {
                    throw self::tooLarge($part);
                }
                $top->text .= $value;
            }
        }

        return null;
    }

    /**
     * @throws XlsxError
     */
    private static function open(XMLReader $reader, string $part, int &$budget): XmlFrame
    {
        $frame = new XmlFrame($reader->name);
        $budget -= strlen($frame->name);
        if ($reader->hasAttributes) {
            while ($reader->moveToNextAttribute()) {
                $frame->attrs[] = [$reader->name, $reader->value];
                $budget -= strlen($reader->name) + strlen($reader->value);
            }
            $reader->moveToElement();
        }
        if ($budget < 0) {
            throw self::tooLarge($part);
        }

        return $frame;
    }

    private static function tooLarge(string $part): XlsxError
    {
        return self::invalid(
            $part,
            sprintf('A record is larger than %d bytes', self::MAX_ELEMENT_BYTES),
        );
    }

    /**
     * The part's chunks, refused when it is UTF-16 or its XML declaration names another encoding than UTF-8
     * (`xml.ts` `checkDeclaration`).
     *
     * @param  Generator<int, string> $chunks
     * @return Generator<int, string>
     * @throws UnexpectedValueException
     */
    private static function checked(Generator $chunks): Generator
    {
        /** @var string|null $head */
        $head = '';
        foreach ($chunks as $chunk) {
            if (null === $head) {
                yield $chunk;
                continue;
            }
            $head .= $chunk;
            if (strlen($head) < self::DECLARATION_MAX + 8) {
                continue;
            }
            self::checkHead($head);
            yield $head;
            $head = null;
        }
        if (null !== $head) {
            self::checkHead($head);
            yield $head;
        }
    }

    /**
     * @throws UnexpectedValueException
     */
    private static function checkHead(string $head): void
    {
        if (str_starts_with($head, "\xFF\xFE") || str_starts_with($head, "\xFE\xFF")) {
            throw new UnexpectedValueException('The file is UTF-16; save it as UTF-8');
        }
        $text = str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head;
        if (1 !== preg_match('/^<\?xml\s([^?]{0,' . self::DECLARATION_MAX . '})\?>/', $text, $m)) {
            return;
        }
        if (
            1 === preg_match('/encoding\s*=\s*["\']([^"\']*)["\']/', $m[1], $e)
            && 1 !== preg_match('/^(utf-?8|us-ascii|ascii)$/i', $e[1])
        ) {
            throw new UnexpectedValueException(sprintf(
                'The XML declaration names encoding "%s"; only UTF-8 is supported',
                $e[1],
            ));
        }
    }
}
