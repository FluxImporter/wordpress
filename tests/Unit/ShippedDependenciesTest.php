<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every runtime dependency ships scoped into `FluxImporter\Vendor\` (Strauss, `composer.json` "extra"), so another
 * plugin's copy of league/commonmark, nette/utils or the rest can't be served to us, or ours to it. Fails when
 * `composer install` ran without its scripts, or a new runtime dependency isn't in Strauss's list.
 *
 * `bin/check-zip.sh` runs it against the unpacked release zip too, by naming the zip's plugin folder in
 * `FLUX_IMPORTER_PACKAGE_ROOT`.
 */
final class ShippedDependenciesTest extends TestCase
{
    private const PREFIX = 'FluxImporter\\';

    private const FUNCTION_PREFIX = 'fluximporter_vendor_';

    private static function root(): string
    {
        $package = getenv('FLUX_IMPORTER_PACKAGE_ROOT');

        return is_string($package) && '' !== $package ? rtrim($package, '/') : dirname(__DIR__, 2);
    }

    public function test_every_runtime_package_autoloads_under_the_plugin_namespace(): void
    {
        $installed = json_decode((string) file_get_contents(self::root() . '/vendor/composer/installed.json'), true);
        self::assertIsArray($installed);
        $dev = $installed['dev-package-names'] ?? [];
        $runtime = 0;
        foreach ($installed['packages'] as $package) {
            if (in_array($package['name'], $dev, true)) {
                continue;
            }
            ++$runtime;
            foreach (['psr-4', 'psr-0'] as $kind) {
                foreach (array_keys($package['autoload'][$kind] ?? []) as $namespace) {
                    self::assertStringStartsWith(
                        self::PREFIX,
                        $namespace,
                        sprintf('%s autoloads %s unscoped; run composer install with its scripts', $package['name'], $namespace),
                    );
                }
            }
        }
        self::assertGreaterThan(1, $runtime);
    }

    public function test_the_scoped_copies_declare_only_prefixed_namespaces_and_functions(): void
    {
        $dir = self::root() . '/vendor-prefixed';
        self::assertDirectoryExists($dir, 'Strauss has not run: composer prefix-namespaces');
        $files = 0;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $path = (string) $file;
            if (! str_ends_with($path, '.php') || str_contains($path, '/vendor-prefixed/composer/')) {
                continue;
            }
            ++$files;
            $code = (string) file_get_contents($path);
            if (1 === preg_match('/^namespace\s+([^;{\s]+)/m', $code, $m)) {
                self::assertStringStartsWith(self::PREFIX, $m[1], $path);
                continue;
            }
            // A file in the global namespace may only declare prefixed functions and classes.
            preg_match_all('/^\s*(?:final\s+|abstract\s+)?(function|class|interface|trait)\s+&?([A-Za-z_][A-Za-z0-9_]*)/m', $code, $found, PREG_SET_ORDER);
            foreach ($found as [, $kind, $name]) {
                $prefix = 'function' === $kind ? self::FUNCTION_PREFIX : 'FluxImporter_Vendor_';
                self::assertStringStartsWith($prefix, $name, sprintf('%s declares the global %s %s', $path, $kind, $name));
            }
        }
        self::assertGreaterThan(100, $files);
    }

    public function test_the_scoped_autoloader_maps_only_prefixed_names(): void
    {
        $psr4 = require self::root() . '/vendor-prefixed/composer/autoload_psr4.php';
        foreach (array_keys($psr4) as $namespace) {
            self::assertStringStartsWith(self::PREFIX, $namespace);
        }
        $classmap = require self::root() . '/vendor-prefixed/composer/autoload_classmap.php';
        foreach (array_keys($classmap) as $class) {
            // Composer's own InstalledVersions is in every Composer autoloader, and the same class in each.
            if ('Composer\\InstalledVersions' !== $class) {
                self::assertStringStartsWith(self::PREFIX, $class);
            }
        }
    }

    public function test_the_plugin_uses_the_scoped_names(): void
    {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::root() . '/src', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $code = (string) file_get_contents((string) $file);
            self::assertDoesNotMatchRegularExpression(
                '/^use\s+\\\\?(League|Nette|Dflydev|Psr|Symfony)\\\\/m',
                $code,
                (string) $file,
            );
        }
    }
}
