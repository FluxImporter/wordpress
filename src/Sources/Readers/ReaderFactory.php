<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Readers;

use InvalidArgumentException;

/**
 * The reader for a `source.format`.
 */
final class ReaderFactory
{
    /** @var array<string, \Closure(): ReaderInterface> */
    private array $readers;

    public function __construct()
    {
        $this->readers = [
            'csv' => static fn (): ReaderInterface => new CsvReader(),
            'json' => static fn (): ReaderInterface => new JsonReader(),
            'jsonl' => static fn (): ReaderInterface => new JsonlReader(),
            'xml' => static fn (): ReaderInterface => new XmlReader(),
            'xlsx' => static fn (): ReaderInterface => new XlsxReader(),
        ];
    }

    /**
     * @param \Closure(): ReaderInterface $make
     */
    public function register(string $format, \Closure $make): void
    {
        $this->readers[$format] = $make;
    }

    public function has(string $format): bool
    {
        return isset($this->readers[$format]);
    }

    /**
     * @throws InvalidArgumentException For a format no reader handles.
     */
    public function for(string $format): ReaderInterface
    {
        $make = $this->readers[$format] ?? null;
        if (null === $make) {
            throw new InvalidArgumentException(sprintf('No reader for the format "%s"', $format));
        }

        return $make();
    }
}
