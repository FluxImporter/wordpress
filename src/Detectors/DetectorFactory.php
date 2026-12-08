<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Detectors;

use FluxImporter\Core\Exceptions\DetectorFactoryException;

final class DetectorFactory
{
    /**
     * @phpstan-param array<class-string, callable(): RecordPathDetectorInterface> $builders
     *        Map from default detector class → factory closure. Lets the DI container
     *        inject collaborators (FilesystemReader, JsonRecordDetector, etc.).
     */
    public function __construct(
        private readonly DetectorRegistry $registry,
        private readonly array $builders
    ) {
    }

    /**
     * @phpstan-param array<string, mixed> $config
     * @throws DetectorFactoryException When the detector cannot be resolved.
     */
    public function create(string $type, array $config): RecordPathDetectorInterface
    {
        $map = $this->registry->getDetectors();
        if (! isset($map[$type])) {
            throw new DetectorFactoryException(sprintf('Unknown detector type: %s', $type));
        }

        /** @var mixed $resolved */
        $resolved = apply_filters('flux_importer/detector_class', $map[$type], $type, $config);

        if ($resolved instanceof RecordPathDetectorInterface) {
            return $resolved;
        }

        if (! is_string($resolved) || ! class_exists($resolved)) {
            throw new DetectorFactoryException(sprintf('Invalid detector for type: %s', $type));
        }

        $instance = isset($this->builders[$resolved])
            ? ($this->builders[$resolved])()
            : new $resolved();

        if (! $instance instanceof RecordPathDetectorInterface) {
            throw new DetectorFactoryException(sprintf('Class %s is not a RecordPathDetectorInterface', $resolved));
        }

        return $instance;
    }
}
