<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Core;

use FluxImporter\Core\Exceptions\SourceFactoryException;
use FluxImporter\Sources\Api\ApiSource;
use FluxImporter\Sources\Csv\CsvSource;
use FluxImporter\Sources\File\FileSource;
use FluxImporter\Sources\SourceInterface;
use FluxImporter\Sources\Xml\XmlSource;

final class SourceFactory
{
    /** @var array<string, class-string<SourceInterface>> */
    private const DEFAULTS = [
        'api'  => ApiSource::class,
        'file' => FileSource::class,
        'xml'  => XmlSource::class,
        'csv'  => CsvSource::class,
    ];

    // phpcs:disable SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation -- $type listed first to satisfy Squiz param-order rule
    /**
     * @param  string               $type
     * @param  array<string, mixed> $config
     * @throws SourceFactoryException When the type is unknown or the resolved class does not implement SourceInterface.
     */
    // phpcs:enable SlevomatCodingStandard.TypeHints.ParameterTypeHint.UselessAnnotation
    public function create(string $type, array $config): SourceInterface
    {
        $default = self::DEFAULTS[$type] ?? '';
        /** @var string $class */
        $class = apply_filters('flux_importer/source_class', $default, $type, $config);

        if ('' === $class || ! class_exists($class)) {
            throw new SourceFactoryException(sprintf('No class registered for source type "%s".', $type));
        }

        /** @var class-string<SourceInterface> $class */
        $instance = new $class($config);
        if (! $instance instanceof SourceInterface) {
            throw new SourceFactoryException(
                sprintf('Class "%s" does not implement SourceInterface.', $class),
            );
        }

        return $instance;
    }
}
