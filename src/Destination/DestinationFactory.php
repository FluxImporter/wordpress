<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Destination;

use FluxImporter\Core\Exceptions\DestinationFactoryException;

final class DestinationFactory
{
    public function __construct(private readonly DestinationRegistry $registry)
    {
    }

    public function create(string $entityType): DestinationInterface
    {
        $default = $this->registry->getDestinations()[$entityType] ?? '';
        /** @var string $class */
        $class = apply_filters('flux_importer/destination_class', $default, $entityType);

        if ('' === $class || ! class_exists($class)) {
            throw new DestinationFactoryException(
                sprintf('No class registered for entity type "%s".', $entityType),
            );
        }
        /** @var class-string<DestinationInterface> $class */
        $instance = new $class();
        if (! $instance instanceof DestinationInterface) {
            throw new DestinationFactoryException(
                sprintf('Class "%s" does not implement DestinationInterface.', $class),
            );
        }
        return $instance;
    }
}
