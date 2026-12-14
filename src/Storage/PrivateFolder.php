<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Storage;

use FluxImporter\Utils\FilesystemReader;
use RuntimeException;

/**
 * The plugin's own folder in the site's uploads directory, `<uploads>/flux-importer/`, resolved at run time with
 * `wp_upload_dir()`: uploaded source files (`uploads/`), fetched ones (`staged/`) and fetches in progress (`parts/`).
 * None of it is public. Every folder gets an `index.php`, a deny-all `.htaccess` (Apache) and a deny-all `web.config`
 * (IIS) before its first file, and the files in it have 128-bit random names, so a server that ignores both rules
 * still can't be asked for one.
 */
final class PrivateFolder
{
    public const NAME = 'flux-importer';

    /** A file name the folder gives: 32 hex characters, then the extension (a dot and 1-10 letters or digits). */
    public const FILE_NAME = '/^[0-9a-f]{32}(\.[a-z0-9]{1,10})?$/D';

    public const HTACCESS = "# Flux Importer: import files are never served.\n"
        . "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n";

    public const WEB_CONFIG = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
        . "<!-- Flux Importer: import files are never served. -->\n"
        . "<configuration>\n\t<system.webServer>\n\t\t<security>\n\t\t\t<requestFiltering>\n"
        . "\t\t\t\t<fileExtensions allowUnlisted=\"false\" />\n"
        . "\t\t\t</requestFiltering>\n\t\t</security>\n\t</system.webServer>\n</configuration>\n";

    public const INDEX = "<?php\n// Silence is golden.\n";

    public function __construct(private readonly string $baseDir)
    {
    }

    public static function forSite(): self
    {
        return new self(rtrim((string) wp_upload_dir(null, false)['basedir'], '/') . '/' . self::NAME);
    }

    public function baseDir(): string
    {
        return $this->baseDir;
    }

    /**
     * The path of the folder `$name` (`uploads`, `staged`, `parts`), made and protected, as the folder above it.
     *
     * @throws RuntimeException When a folder can't be made.
     */
    public function dir(string $name): string
    {
        $this->protect($this->baseDir);

        return $this->protect($this->baseDir . '/' . $name);
    }

    /**
     * A new random file name, with the extension `$ext` (with or without its dot) lower-cased; none when it isn't
     * 1-10 letters or digits.
     */
    public static function randomName(string $ext = ''): string
    {
        $ext = strtolower(ltrim($ext, '.'));

        return bin2hex(random_bytes(16)) . (1 === preg_match('/^[a-z0-9]{1,10}$/D', $ext) ? '.' . $ext : '');
    }

    /**
     * @throws RuntimeException When the folder can't be made.
     */
    private function protect(string $dir): string
    {
        if (! is_dir($dir) && ! wp_mkdir_p($dir)) {
            throw new RuntimeException('Could not create ' . $dir);
        }
        $guards = ['index.php' => self::INDEX, '.htaccess' => self::HTACCESS, 'web.config' => self::WEB_CONFIG];
        foreach ($guards as $file => $content) {
            $path = $dir . '/' . $file;
            $now = is_file($path) ? (new FilesystemReader())->read($path) : null;
            // One the plugin wrote in an earlier form (its comment) is brought up to date; anyone else's is kept.
            if (null === $now || ($now !== $content && str_contains($now, 'Flux Importer: import files'))) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_file_put_contents -- in uploads, no WP_Filesystem
                file_put_contents($path, $content);
            }
        }

        return $dir;
    }
}
