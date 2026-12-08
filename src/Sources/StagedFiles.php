<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources;

use RuntimeException;

/**
 * Where fetched files live (spec U17-U18): `wp-content/uploads/flux-importer/staged/` holds complete files under
 * random 32-hex names; `…/parts/` holds the files fetches are writing. A part file moves into `staged/` only once
 * its fetch is complete and checked. Both directories get an `index.php` and a deny-all `.htaccess` before their
 * first file; the names are 128 random bits, so a server that ignores `.htaccess` still can't be asked for one.
 */
final class StagedFiles
{
    public const ID = '/^[0-9a-f]{32}$/D';

    private const PART = '/^[0-9a-f]{32}\.part$/D';

    private const HTACCESS = "# Flux Importer: fetched source files are never served.\n"
        . "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";

    public function __construct(private readonly string $baseDir)
    {
    }

    public static function forSite(): self
    {
        return new self(rtrim((string) wp_upload_dir()['basedir'], '/') . '/flux-importer');
    }

    public function newPartName(): string
    {
        return bin2hex(random_bytes(16)) . '.part';
    }

    /**
     * The path of the part file `$name` (from `newPartName()`), its directory made and protected.
     *
     * @throws RuntimeException When the name isn't a part file's, or the directory can't be made.
     */
    public function partPath(string $name): string
    {
        if (1 !== preg_match(self::PART, $name)) {
            throw new RuntimeException('Not a part file name');
        }

        return $this->dir('parts') . '/' . $name;
    }

    /**
     * Moves a complete part file into the store and returns its id.
     *
     * @throws RuntimeException When it can't be moved.
     */
    public function stage(string $partPath): string
    {
        $id = bin2hex(random_bytes(16));
        $target = $this->dir('staged') . '/' . $id;
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- a move within uploads, no WP_Filesystem.
        if (! rename($partPath, $target)) {
            throw new RuntimeException('The fetched file could not be staged');
        }

        return $id;
    }

    /**
     * The staged file's path, or null when there is none.
     */
    public function path(string $id): ?string
    {
        if (1 !== preg_match(self::ID, $id)) {
            return null;
        }
        $path = $this->baseDir . '/staged/' . $id;

        return is_file($path) ? $path : null;
    }

    public function exists(string $id): bool
    {
        return null !== $this->path($id);
    }

    public function delete(string $id): void
    {
        $path = $this->path($id);
        if (null !== $path) {
            wp_delete_file($path);
        }
    }

    public function deletePart(string $name): void
    {
        if (1 !== preg_match(self::PART, $name)) {
            return;
        }
        $path = $this->baseDir . '/parts/' . $name;
        if (is_file($path)) {
            wp_delete_file($path);
        }
    }

    /**
     * Deletes the part files abandoned fetches left (slice 4, spec C16): those last written more than `$maxAge`
     * seconds before `$now`, unless `$keep` names them. Returns how many it deleted.
     *
     * @param int          $maxAge Seconds since a part file was last written.
     * @param list<string> $keep   The part files fetches still name, however old.
     * @param float|null   $now    The time, in seconds; now by default.
     */
    public function sweepParts(int $maxAge, array $keep, ?float $now = null): int
    {
        $dir = $this->baseDir . '/parts';
        $names = is_dir($dir) ? scandir($dir) : false;
        if (false === $names) {
            return 0;
        }
        $before = ($now ?? microtime(true)) - $maxAge;
        $deleted = 0;
        foreach ($names as $name) {
            $path = $dir . '/' . $name;
            if (1 !== preg_match(self::PART, $name) || in_array($name, $keep, true) || ! is_file($path)) {
                continue;
            }
            $modified = filemtime($path);
            if (false !== $modified && $modified < $before) {
                wp_delete_file($path);
                ++$deleted;
            }
        }

        return $deleted;
    }

    /**
     * @throws RuntimeException When the directory can't be made.
     */
    private function dir(string $name): string
    {
        $dir = $this->baseDir . '/' . $name;
        if (! is_dir($dir) && ! wp_mkdir_p($dir)) {
            throw new RuntimeException('Could not create ' . $dir);
        }
        $guards = ['index.php' => "<?php\n// Silence is golden.\n", '.htaccess' => self::HTACCESS];
        foreach ($guards as $file => $content) {
            if (! is_file($dir . '/' . $file)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents
                file_put_contents($dir . '/' . $file, $content);
            }
        }

        return $dir;
    }
}
