<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Utils;

use RuntimeException;

class FilesystemReader
{
    public function read(string $path): string
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException(sprintf('Unable to read file: %s', $path));
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, Generic.PHP.ForbiddenFunctions.Found
        $contents = file_get_contents($path);
        if (false === $contents) {
            throw new RuntimeException(sprintf('file_get_contents returned false for: %s', $path));
        }
        return $contents;
    }
}
