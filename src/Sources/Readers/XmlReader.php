<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Readers;

use Generator;

/**
 * XML (EmDash's `xmlReader`, sources/xml.ts): the elements at the `/` path `source.records` (`feed/item`: every
 * `item` whose ancestors are exactly `feed`), found by tracking tags, quoted attribute values, comments, CDATA and
 * processing instructions, each parsed by XmlRecordParser. A DOCTYPE with an internal subset or an external DTD is
 * refused (`xml_dtd_not_allowed`), as is an XML declaration naming an encoding other than UTF-8.
 */
final class XmlReader implements ReaderInterface
{
    private const PROLOG_PI_MAX = 1024;

    private const BANG_FORMS = ['--', '[CDATA[', 'DOCTYPE'];

    /** @var list<string> */
    private array $path = [];

    private int $parents = 0;

    private string $mode = 'text';

    /** @var list<string> */
    private array $stack = [];

    private int $matched = 0;

    private bool $rootSeen = false;

    private bool $closed = false;

    private bool $located = false;

    private string $name = '';

    private string $record = '';

    private string $tag = '';

    private string $pi = '';

    private int $markupStart = 0;

    private int $quote = 0;

    private int $run = 0;

    private string $bang = '';

    private string $doctype = '';

    private bool $inRecord = false;

    private int $recordStart = 0;

    private int $seq = 0;

    private bool $keepBlankText = false;

    /** @var list<array{seq: int, end: int, value?: mixed, error?: array{code: string, message: string}}> */
    private array $out = [];

    /** @var array{offset: int, seq: int} */
    private array $position = ['offset' => 0, 'seq' => 0];

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $options `keepBlankText` keeps whitespace-only text (XLSX).
     * @return Generator<int, mixed>
     */
    public function records(string $path, array $source, array $options): Generator
    {
        $scanner = new self();
        $scanner->path = explode('/', (string) ($source['records'] ?? ''));
        $scanner->parents = count($scanner->path) - 1;
        $scanner->keepBlankText = (bool) ($options['keepBlankText'] ?? false);
        [$start, $seq] = CsvReader::start($options);
        $this->position = ['offset' => $start, 'seq' => $seq];
        $scanner->seq = $seq;
        if ($start > 0) {
            // Resuming after a record (EmDash's XmlScanner): the open elements are the records path's parents.
            $scanner->stack = array_slice($scanner->path, 0, $scanner->parents);
            $scanner->matched = $scanner->parents;
            $scanner->rootSeen = true;
            $scanner->located = true;
        }
        try {
            $end = $start;
            foreach (ByteSource::chunks($path, true, $start) as $offset => $bytes) {
                try {
                    $scanner->feed($bytes, $offset);
                } finally {
                    foreach ($scanner->drain() as $record) {
                        $seq = $record['seq'] + 1;
                        $this->position = ['offset' => $record['end'], 'seq' => $seq];
                        yield $record['seq'] => self::value($record);
                    }
                }
                $end = $offset + strlen($bytes);
            }
            $scanner->finish($end);
        } catch (SourceError $e) {
            yield $seq => new ReaderError($seq, $e->sourceCode, $e->getMessage(), true);
        }
    }

    public function position(): array
    {
        return $this->position;
    }

    /**
     * @param array{seq: int, end: int, value?: mixed, error?: array{code: string, message: string}} $record
     */
    private static function value(array $record): mixed
    {
        return JsonReader::value($record);
    }

    /**
     * @return list<array{seq: int, end: int, value?: mixed, error?: array{code: string, message: string}}>
     */
    private function drain(): array
    {
        $out = $this->out;
        $this->out = [];

        return $out;
    }

    /**
     * @throws SourceError
     */
    private function feed(string $bytes, int $offset): void
    {
        $length = strlen($bytes);
        for ($i = 0; $i < $length; ++$i) {
            if ('text' === $this->mode && $this->rootSeen && ! $this->closed) {
                // Fast path through text.
                $run = strcspn($bytes, '<', $i);
                if ($run > 0) {
                    if ($this->inRecord) {
                        $this->record .= substr($bytes, $i, $run);
                        if ($offset + $i + $run - $this->recordStart >= ByteSource::MAX_RECORD_BYTES) {
                            throw self::syntax(self::tooLarge('record'), $this->recordStart);
                        }
                    }
                    $i += $run;
                    if ($i >= $length) {
                        break;
                    }
                }
            }
            $this->step($bytes[$i], $offset + $i);
        }
    }

    /**
     * @throws SourceError
     */
    private function step(string $c, int $pos): void
    {
        if ($this->inRecord) {
            if ($pos - $this->recordStart >= ByteSource::MAX_RECORD_BYTES) {
                throw self::syntax(self::tooLarge('record'), $this->recordStart);
            }
            $this->record .= $c;
        }
        $space = ' ' === $c || "\t" === $c || "\n" === $c || "\r" === $c;
        switch ($this->mode) {
            case 'text':
                if ('<' === $c) {
                    $this->markupStart = $pos;
                    $this->mode = 'lt';
                } elseif (! $this->rootSeen && ! $space) {
                    throw self::syntax('Text before the root element; is this an XML file?', $pos);
                } elseif ($this->closed && ! $space) {
                    throw self::syntax('Content after the root element', $pos);
                }
                return;
            case 'lt':
                if ('/' === $c) {
                    $this->name = '';
                    $this->mode = 'endName';
                } elseif ('!' === $c) {
                    $this->bang = '';
                    $this->mode = 'bang';
                } elseif ('?' === $c) {
                    $this->pi = '';
                    $this->run = 0;
                    $this->mode = 'pi';
                } elseif ($space || '>' === $c || '<' === $c) {
                    throw self::syntax('Invalid tag', $this->markupStart);
                } else {
                    $this->name = $c;
                    $this->tag = '<' . $c;
                    $this->mode = 'startName';
                }
                return;
            case 'startName':
            case 'inTag':
            case 'attrValue':
            case 'selfClose':
                $this->inStartTag($c, $pos, $space);
                return;
            case 'endName':
                if (! $this->inRecord && $pos - $this->markupStart >= ByteSource::MAX_RECORD_BYTES) {
                    throw self::syntax(self::tooLarge('tag'), $this->markupStart);
                }
                if ($space) {
                    $this->mode = 'endSpace';
                } elseif ('>' === $c) {
                    $this->endTag($pos);
                } elseif ('<' === $c) {
                    throw self::syntax('"<" inside a tag', $pos);
                } else {
                    $this->name .= $c;
                }
                return;
            case 'endSpace':
                if ('>' === $c) {
                    $this->endTag($pos);
                } elseif (! $space) {
                    throw self::syntax('Invalid end tag', $this->markupStart);
                }
                return;
            case 'bang':
                $this->bang .= $c;
                if ('--' === $this->bang) {
                    $this->run = 0;
                    $this->mode = 'comment';
                } elseif ('[CDATA[' === $this->bang) {
                    if (! $this->rootSeen || $this->closed) {
                        throw self::syntax('CDATA outside the root element', $this->markupStart);
                    }
                    $this->run = 0;
                    $this->mode = 'cdata';
                } elseif ('DOCTYPE' === $this->bang) {
                    if ($this->rootSeen) {
                        throw self::syntax('A DOCTYPE inside the document', $this->markupStart);
                    }
                    $this->doctype = '';
                    $this->mode = 'doctype';
                } elseif (! $this->bangCanContinue()) {
                    throw self::syntax(sprintf('Unknown markup "<!%s"', $this->bang), $this->markupStart);
                }
                return;
            case 'comment':
                if ('>' === $c && $this->run >= 2) {
                    $this->mode = 'text';
                } else {
                    $this->run = '-' === $c ? $this->run + 1 : 0;
                }
                return;
            case 'cdata':
                if ('>' === $c && $this->run >= 2) {
                    $this->mode = 'text';
                } else {
                    $this->run = ']' === $c ? $this->run + 1 : 0;
                }
                return;
            case 'pi':
                if ('>' === $c && 1 === $this->run) {
                    $this->mode = 'text';
                    if (! $this->rootSeen) {
                        $this->checkDeclaration();
                    }
                    return;
                }
                $this->run = '?' === $c ? 1 : 0;
                if (! $this->rootSeen && strlen($this->pi) < self::PROLOG_PI_MAX) {
                    $this->pi .= $c;
                }
                return;
            case 'doctype':
                if ('[' === $c) {
                    $message = 'DOCTYPE with an internal subset is not allowed';
                    throw new SourceError('xml_dtd_not_allowed', $message, $this->markupStart);
                }
                if ('>' !== $c) {
                    if (strlen($this->doctype) >= self::PROLOG_PI_MAX) {
                        throw new SourceError(
                            'xml_dtd_not_allowed',
                            'The DOCTYPE is too long to check; DTDs are not allowed',
                            $this->markupStart,
                        );
                    }
                    $this->doctype .= $c;
                    return;
                }
                if (count(preg_split('/\s+/', trim($this->doctype)) ?: []) > 1) {
                    $message = 'DOCTYPE with an external DTD is not allowed';
                    throw new SourceError('xml_dtd_not_allowed', $message, $this->markupStart);
                }
                $this->mode = 'text';
                return;
        }
    }

    /**
     * @throws SourceError
     */
    private function inStartTag(string $c, int $pos, bool $space): void
    {
        if (! $this->inRecord && $pos - $this->markupStart >= ByteSource::MAX_RECORD_BYTES) {
            throw self::syntax(self::tooLarge('tag'), $this->markupStart);
        }
        if (! $this->inRecord) {
            $this->tag .= $c;
        }
        switch ($this->mode) {
            case 'startName':
                if ($space) {
                    $this->mode = 'inTag';
                } elseif ('/' === $c) {
                    $this->mode = 'selfClose';
                } elseif ('>' === $c) {
                    $this->startTag(false, $pos);
                } elseif ('<' === $c) {
                    throw self::syntax('"<" inside a tag', $pos);
                } else {
                    $this->name .= $c;
                }
                return;
            case 'inTag':
                if ('"' === $c || "'" === $c) {
                    $this->quote = ord($c);
                    $this->mode = 'attrValue';
                } elseif ('/' === $c) {
                    $this->mode = 'selfClose';
                } elseif ('>' === $c) {
                    $this->startTag(false, $pos);
                } elseif ('<' === $c) {
                    throw self::syntax('"<" inside a tag', $pos);
                }
                return;
            case 'attrValue':
                if (ord($c) === $this->quote) {
                    $this->mode = 'inTag';
                }
                return;
            case 'selfClose':
                if ('>' !== $c) {
                    throw self::syntax('Expected ">" after "/"', $pos);
                }
                $this->startTag(true, $pos);
                return;
        }
    }

    /**
     * @throws SourceError
     */
    private function tagName(): string
    {
        if ('' === $this->name || null === ByteSource::utf8($this->name)) {
            throw self::syntax('Invalid element name', $this->markupStart);
        }

        return $this->name;
    }

    /**
     * @throws SourceError
     */
    private function startTag(bool $selfClosing, int $pos): void
    {
        $this->mode = 'text';
        $name = $this->tagName();
        $depth = count($this->stack);
        if (! $this->inRecord && 1 !== preg_match(SourcePaths::XML_NAME, $name)) {
            throw self::syntax(sprintf('Invalid element name "%s"', ByteSource::shortName($name)), $this->markupStart);
        }
        if ($this->inRecord) {
            if (! $selfClosing) {
                $this->stack[] = $name;
            }
            return;
        }
        if (! $selfClosing && $depth >= ByteSource::MAX_NESTING) {
            $message = sprintf('Elements are nested deeper than %d levels', ByteSource::MAX_NESTING);
            throw self::syntax($message, $this->markupStart);
        }
        if (0 === $depth) {
            if ($this->closed) {
                throw self::syntax('More than one root element', $this->markupStart);
            }
            $this->rootSeen = true;
            if ($name !== $this->path[0]) {
                throw new SourceError(
                    'invalid_source',
                    sprintf('The root element is <%s>, not <%s>', ByteSource::shortName($name), $this->path[0]),
                    $this->markupStart,
                );
            }
            if ($selfClosing) {
                $message = sprintf('The root element <%s/> is empty', ByteSource::shortName($name));
                throw new SourceError('invalid_source', $message, $pos);
            }
            $this->stack[] = $name;
            $this->matched = 1;
            if (1 === $this->parents) {
                $this->located = true;
            }
            return;
        }
        if ($depth < $this->parents && $this->matched === $depth && $name === $this->path[$depth]) {
            if ($selfClosing) {
                return;
            }
            $this->stack[] = $name;
            $this->matched = $depth + 1;
            if ($this->matched === $this->parents) {
                $this->located = true;
            }
            return;
        }
        if ($depth === $this->parents && $this->matched === $depth && $name === $this->path[$depth]) {
            $this->recordStart = $this->markupStart;
            $this->record = $this->tag;
            if ($selfClosing) {
                $this->emit($pos + 1);
                return;
            }
            $this->stack[] = $name;
            $this->inRecord = true;
            return;
        }
        if (! $selfClosing) {
            $this->stack[] = $name;
        }
    }

    /**
     * @throws SourceError
     */
    private function endTag(int $pos): void
    {
        $this->mode = 'text';
        $name = $this->tagName();
        $open = end($this->stack);
        if (false === $open) {
            throw self::syntax(sprintf('</%s> has no start tag', ByteSource::shortName($name)), $this->markupStart);
        }
        if ($name !== $open) {
            throw self::syntax(
                sprintf('Expected </%s>, found </%s>', ByteSource::shortName($open), ByteSource::shortName($name)),
                $this->markupStart,
            );
        }
        array_pop($this->stack);
        $depth = count($this->stack);
        if ($this->inRecord && $depth === $this->parents) {
            $this->inRecord = false;
            $this->emit($pos + 1);
        }
        if ($depth < $this->matched) {
            $this->matched = $depth;
        }
        if (0 === $depth) {
            $this->closed = true;
            if (! $this->located) {
                $parents = implode('/', array_slice($this->path, 0, $this->parents));
                throw new SourceError('invalid_source', sprintf('The document has no <%s> element', $parents), $pos);
            }
        }
    }

    private function emit(int $end): void
    {
        $this->out[] = ['seq' => $this->seq++, 'end' => $end]
            + XmlRecordParser::parse($this->record, $this->keepBlankText);
        $this->record = '';
    }

    /**
     * @throws SourceError
     */
    private function checkDeclaration(): void
    {
        $text = ByteSource::utf8($this->pi) ?? '';
        if (1 !== preg_match('/^xml\s/', $text)) {
            return;
        }
        if (
            1 === preg_match('/encoding\s*=\s*["\']([^"\']*)["\']/', $text, $m)
            && 1 !== preg_match('/^(utf-?8|us-ascii|ascii)$/iD', $m[1])
        ) {
            throw new SourceError(
                'unsupported_encoding',
                sprintf('The XML declaration names encoding "%s"; only UTF-8 is supported', $m[1]),
                0,
            );
        }
    }

    /**
     * @throws SourceError
     */
    private function finish(int $end): void
    {
        if (! $this->rootSeen) {
            throw new SourceError('invalid_source', 'The document has no root element', $end);
        }
        if ('text' !== $this->mode) {
            throw self::syntax('Unterminated markup', $this->markupStart);
        }
        if ($this->closed) {
            return;
        }
        $open = end($this->stack);
        throw self::syntax(
            sprintf('Unterminated element <%s>', ByteSource::shortName(false === $open ? '' : $open)),
            $this->inRecord ? $this->recordStart : $end,
        );
    }

    private static function syntax(string $message, int $offset): SourceError
    {
        return new SourceError('source_syntax', $message, $offset);
    }

    private static function tooLarge(string $what): string
    {
        return sprintf('A %s is larger than %d bytes', $what, ByteSource::MAX_RECORD_BYTES);
    }

    /** Whether the markup read so far after `<!` can still become a comment, CDATA or DOCTYPE. */
    private function bangCanContinue(): bool
    {
        foreach (self::BANG_FORMS as $form) {
            if (str_starts_with($form, $this->bang)) {
                return true;
            }
        }

        return false;
    }
}
