<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Readers;

use FluxImporter\Expressions\JsonValue;
use JsonException;

/**
 * EmDash's `JsonScanner` (sources/json.ts): finds the records array (the top-level array, or the array at the
 * records path, skipping the values of other keys unparsed) and parses each element's bytes on its own, so a bad
 * record fails alone. Reading stops at the array's closing bracket. Fed one byte at a time; `drain()` takes the
 * records completed so far.
 */
final class JsonScanner
{
    private string $mode = 'top';

    private int $depth = 0;

    private string $key = '';

    private int $keyStart = 0;

    private bool $keyEscaped = false;

    private string $currentKey = '';

    /** @var list<int> The closers ValueExtent expects. */
    private array $closers = [];

    private bool $inString = false;

    private bool $escaped = false;

    private bool $scalar = false;

    private bool $started = false;

    private string $buf = '';

    private int $start = 0;

    private int $seq = 0;

    /** @var list<array{seq: int, end: int, value?: mixed, error?: array{code: string, message: string}}> */
    private array $out = [];

    /**
     * From `$startOffset` above 0 the scanner resumes inside the records array, after a record (spec J5), numbering
     * from `$startSeq`.
     *
     * @param list<string> $path The records path's keys; empty for a top-level array.
     */
    public function __construct(
        private readonly array $path,
        int $startOffset = 0,
        private readonly int $startSeq = 0
    ) {
        $this->mode = $startOffset > 0 ? 'resume' : 'top';
        $this->seq = $startSeq;
    }

    public function done(): bool
    {
        return 'done' === $this->mode;
    }

    /**
     * @return list<array{seq: int, end: int, value?: mixed, error?: array{code: string, message: string}}>
     */
    public function drain(): array
    {
        $out = $this->out;
        $this->out = [];

        return $out;
    }

    /**
     * @throws SourceError
     */
    public function feed(string $bytes, int $offset): void
    {
        $length = strlen($bytes);
        for ($i = 0; $i < $length && 'done' !== $this->mode; ++$i) {
            if ('inValue' === $this->mode && $this->inString && ! $this->escaped) {
                // Fast path through string contents.
                $run = strcspn($bytes, '"\\', $i);
                if ($run > 0) {
                    $this->buf .= substr($bytes, $i, $run);
                    $i += $run;
                    if ($offset + $i - $this->start >= ByteSource::MAX_RECORD_BYTES) {
                        throw self::syntax(self::tooLarge('record'), $this->start);
                    }
                    if ($i >= $length) {
                        break;
                    }
                }
            }
            $this->step(ord($bytes[$i]), $offset + $i);
        }
    }

    /**
     * @throws SourceError When input ends inside the records.
     */
    public function finish(int $end): void
    {
        if ('inValue' === $this->mode && $this->scalar) {
            $this->emit($end);
            $this->mode = 'afterValue';
        }
        switch ($this->mode) {
            case 'done':
                return;
            case 'top':
                throw new SourceError('invalid_source', 'The document is empty', $end);
            case 'inValue':
                throw self::syntax('Unterminated record', $this->start);
            case 'expectValue':
            case 'afterValue':
            case 'resume':
                throw self::syntax('Unterminated array', $end);
            default:
                throw self::syntax('Unexpected end of input', $end);
        }
    }

    /**
     * Parses one record's bytes (`parseJsonRecord`): a failure is the record's problem. An integer beyond 2^53 is
     * kept as its source text when the record holds 16 digits in a row, as `keepUnsafeIntegers` does.
     *
     * @return array{value?: mixed, error?: array{code: string, message: string}}
     */
    public static function parseRecord(string $bytes): array
    {
        if (null === ByteSource::utf8($bytes)) {
            return ['error' => ['code' => 'invalid_record', 'message' => 'The record is not valid UTF-8']];
        }
        $text = $bytes;
        if (1 === preg_match('/\d{16}/', $text)) {
            $text = (string) preg_replace_callback(
                '/"(?:[^"\\\\]|\\\\.)*"|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/s',
                static function (array $m): string {
                    if ('"' === $m[0][0]) {
                        return $m[0];
                    }
                    $n = (float) $m[0];
                    if (is_finite($n) && floor($n) === $n && abs($n) > 9007199254740991.0) {
                        return '"' . $m[0] . '"';
                    }

                    return $m[0];
                },
                $text,
            );
        }
        try {
            return ['value' => JsonValue::decode($text)];
        } catch (JsonException $e) {
            return ['error' => ['code' => 'invalid_record', 'message' => 'Invalid JSON: ' . $e->getMessage()]];
        }
    }

    /**
     * @throws SourceError
     */
    private function step(int $b, int $pos): void
    {
        switch ($this->mode) {
            case 'top':
                if (self::space($b)) {
                    return;
                }
                if ([] === $this->path) {
                    if (0x5B === $b) {
                        $this->mode = 'resume';
                        return;
                    }
                    throw new SourceError(
                        'invalid_source',
                        0x7B === $b
                            ? 'The document is an object; set source.records to the path of its records array'
                            : sprintf('The document is %s, not an array of records', self::describe($b)),
                        $pos,
                    );
                }
                if (0x7B === $b) {
                    $this->mode = 'keyOrEnd';
                    return;
                }
                throw new SourceError(
                    'invalid_source',
                    sprintf(
                        'The document is %s; source.records "%s" needs an object',
                        self::describe($b),
                        implode('.', $this->path),
                    ),
                    $pos,
                );
            case 'keyOrEnd':
            case 'key':
                if (self::space($b)) {
                    return;
                }
                if (0x22 === $b) {
                    $this->key = '';
                    $this->keyStart = $pos;
                    $this->mode = 'inKey';
                    return;
                }
                if (0x7D === $b && 'keyOrEnd' === $this->mode) {
                    $this->notFound($pos);
                }
                throw self::syntax('Expected a key', $pos);
            case 'inKey':
                if ($pos - $this->keyStart >= ByteSource::MAX_RECORD_BYTES) {
                    throw self::syntax('A key is too long', $this->keyStart);
                }
                if ($this->keyEscaped) {
                    $this->keyEscaped = false;
                } elseif (0x5C === $b) {
                    $this->keyEscaped = true;
                } elseif (0x22 === $b) {
                    $this->currentKey = $this->decodeKey();
                    $this->mode = 'colon';
                    return;
                }
                $this->key .= chr($b);
                return;
            case 'colon':
                if (self::space($b)) {
                    return;
                }
                if (0x3A !== $b) {
                    throw self::syntax('Expected ":"', $pos);
                }
                $this->mode = 'memberValue';
                return;
            case 'memberValue':
                if (self::space($b)) {
                    return;
                }
                if ($this->currentKey === ($this->path[$this->depth] ?? null)) {
                    $here = implode('.', array_slice($this->path, 0, $this->depth + 1));
                    if ($this->depth === count($this->path) - 1) {
                        if (0x5B === $b) {
                            $this->mode = 'resume';
                            return;
                        }
                        $message = sprintf('"%s" is %s, not an array', $here, self::describe($b));
                        throw new SourceError('invalid_source', $message, $pos);
                    }
                    if (0x7B !== $b) {
                        $message = sprintf('"%s" is %s, not an object', $here, self::describe($b));
                        throw new SourceError('invalid_source', $message, $pos);
                    }
                    ++$this->depth;
                    $this->mode = 'keyOrEnd';
                    return;
                }
                if (0x2C === $b || 0x7D === $b || 0x5D === $b || 0x3A === $b) {
                    throw self::syntax(sprintf('Unexpected "%s"', chr($b)), $pos);
                }
                $this->resetExtent();
                $this->mode = 'skip';
                $this->extent($b, $pos);
                return;
            case 'skip':
                $r = $this->extent($b, $pos);
                if ('done' === $r) {
                    $this->mode = 'afterMember';
                } elseif ('before' === $r) {
                    $this->mode = 'afterMember';
                    $this->step($b, $pos);
                }
                return;
            case 'afterMember':
                if (self::space($b)) {
                    return;
                }
                if (0x2C === $b) {
                    $this->mode = 'key';
                } elseif (0x7D === $b) {
                    $this->notFound($pos);
                } else {
                    throw self::syntax('Expected "," or "}"', $pos);
                }
                return;
            case 'resume':
            case 'expectValue':
                if (self::space($b)) {
                    return;
                }
                if ('resume' === $this->mode && 0x5D === $b) {
                    $this->mode = 'done';
                    return;
                }
                // A cursor sits after a record, where a comma follows; the array's start has none.
                if ('resume' === $this->mode && 0x2C === $b && $this->seq > 0 && $this->seq === $this->startSeq) {
                    $this->mode = 'expectValue';
                    return;
                }
                $this->startValue($b, $pos);
                return;
            case 'inValue':
                $this->inValue($b, $pos);
                return;
            case 'afterValue':
                if (self::space($b)) {
                    return;
                }
                if (0x2C === $b) {
                    $this->mode = 'expectValue';
                } elseif (0x5D === $b) {
                    $this->mode = 'done';
                } else {
                    throw self::syntax('Expected "," or "]" after a record', $pos);
                }
                return;
        }
    }

    /**
     * @throws SourceError
     */
    private function startValue(int $b, int $pos): void
    {
        if (0x2C === $b || 0x3A === $b || 0x5D === $b || 0x7D === $b) {
            throw self::syntax(sprintf('Unexpected "%s"', chr($b)), $pos);
        }
        $this->resetExtent();
        $this->start = $pos;
        $this->buf = '';
        $this->mode = 'inValue';
        $this->inValue($b, $pos);
    }

    /**
     * @throws SourceError
     */
    private function inValue(int $b, int $pos): void
    {
        if ($pos - $this->start >= ByteSource::MAX_RECORD_BYTES) {
            throw self::syntax(sprintf('A record is larger than %d bytes', ByteSource::MAX_RECORD_BYTES), $this->start);
        }
        $r = $this->extent($b, $pos);
        if ('before' === $r) {
            $this->emit($pos);
            $this->mode = 'afterValue';
            $this->step($b, $pos);
            return;
        }
        $this->buf .= chr($b);
        if ('done' === $r) {
            $this->emit($pos + 1);
            $this->mode = 'afterValue';
        }
    }

    private function emit(int $end): void
    {
        $this->out[] = ['seq' => $this->seq++, 'end' => $end] + self::parseRecord($this->buf);
        $this->buf = '';
    }

    private function resetExtent(): void
    {
        $this->closers = [];
        $this->inString = false;
        $this->escaped = false;
        $this->scalar = false;
        $this->started = false;
    }

    /**
     * `ValueExtent.step`: "more" when `$b` belongs to the value, "done" when it ends it, "before" when the value
     * ended before it (a scalar ends at the first space, comma, colon, quote or bracket after it).
     *
     * @throws SourceError
     */
    private function extent(int $b, int $pos): string
    {
        if (! $this->started) {
            $this->started = true;
            if (0x22 === $b) {
                $this->inString = true;
            } elseif (0x7B === $b) {
                $this->open(0x7D, $pos);
            } elseif (0x5B === $b) {
                $this->open(0x5D, $pos);
            } else {
                $this->scalar = true;
            }
            return 'more';
        }
        if ($this->inString) {
            if ($this->escaped) {
                $this->escaped = false;
            } elseif (0x5C === $b) {
                $this->escaped = true;
            } elseif (0x22 === $b) {
                $this->inString = false;
                if ([] === $this->closers) {
                    return 'done';
                }
            }
            return 'more';
        }
        if ($this->scalar) {
            $ends = self::space($b) || in_array($b, [0x2C, 0x3A, 0x22, 0x5B, 0x7B, 0x5D, 0x7D], true);

            return $ends ? 'before' : 'more';
        }
        if (0x22 === $b) {
            $this->inString = true;
        } elseif (0x7B === $b) {
            $this->open(0x7D, $pos);
        } elseif (0x5B === $b) {
            $this->open(0x5D, $pos);
        } elseif (0x7D === $b || 0x5D === $b) {
            if (array_pop($this->closers) !== $b) {
                throw self::syntax(sprintf('Unexpected "%s"', chr($b)), $pos);
            }
            if ([] === $this->closers) {
                return 'done';
            }
        }

        return 'more';
    }

    /**
     * @throws SourceError
     */
    private function open(int $closer, int $pos): void
    {
        if (count($this->closers) >= ByteSource::MAX_NESTING) {
            throw self::syntax(sprintf('Nesting is deeper than %d levels', ByteSource::MAX_NESTING), $pos);
        }
        $this->closers[] = $closer;
    }

    /**
     * @throws SourceError
     */
    private function notFound(int $pos): never
    {
        $where = 0 === $this->depth ? '' : sprintf(' in "%s"', implode('.', array_slice($this->path, 0, $this->depth)));
        $message = sprintf('Key "%s"%s not found', $this->path[$this->depth], $where);
        throw new SourceError('invalid_source', $message, $pos);
    }

    /**
     * @throws SourceError
     */
    private function decodeKey(): string
    {
        if (null !== ByteSource::utf8($this->key)) {
            $decoded = json_decode('"' . $this->key . '"', false, 2);
            if (is_string($decoded)) {
                return $decoded;
            }
        }
        throw self::syntax('Invalid key', $this->keyStart);
    }

    private static function space(int $b): bool
    {
        return 0x20 === $b || 0x09 === $b || 0x0A === $b || 0x0D === $b;
    }

    private static function describe(int $b): string
    {
        return match ($b) {
            0x7B => 'an object',
            0x5B => 'an array',
            0x22 => 'a string',
            0x74, 0x66 => 'a boolean',
            0x6E => 'null',
            default => 'a number',
        };
    }

    private static function syntax(string $message, int $offset): SourceError
    {
        return new SourceError('source_syntax', $message, $offset);
    }

    private static function tooLarge(string $what): string
    {
        return sprintf('A %s is larger than %d bytes', $what, ByteSource::MAX_RECORD_BYTES);
    }
}
