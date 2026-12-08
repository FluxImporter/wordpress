<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Core;

use Closure;
use FluxImporter\Core\Exceptions\ContainerNotFoundException;

final class Container
{
    /** @var array<string, Closure> */
    private array $factories = [];

    /** @var array<string, mixed> */
    private array $resolved = [];

    public function set(string $id, Closure $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->resolved[$id]);
    }

    public function has(string $id): bool
    {
        return isset($this->factories[$id]);
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->resolved)) {
            return $this->resolved[$id];
        }

        if (! isset($this->factories[$id])) {
            throw new ContainerNotFoundException(
                sprintf('No factory registered for id "%s".', $id),
            );
        }

        $this->resolved[$id] = ($this->factories[$id])($this);

        return $this->resolved[$id];
    }
}
