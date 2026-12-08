<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Admin;

use RuntimeException;

/**
 * What the admin screens' tests share: the admin's own functions loaded, and `wp_redirect()` and `wp_die()` turned
 * into exceptions, so an `admin-post.php` handler can be called and what it answered read back.
 */
trait AdminFixtures
{
    /** @var list<array{0: string, 1: callable}> */
    private array $adminFilters = [];

    private function loadAdmin(): void
    {
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        $redirect = static function (string $location): never {
            throw new RuntimeException('redirect:' . $location);
        };
        $die = static fn (): \Closure => static function (mixed $message, mixed $title = '', mixed $args = []): never {
            $code = is_array($args) ? (int) ($args['response'] ?? 500) : 500;
            throw new RuntimeException('die:' . $code . ':' . (is_string($message) ? $message : ''));
        };
        add_filter('wp_redirect', $redirect);
        add_filter('wp_die_handler', $die);
        $this->adminFilters = [['wp_redirect', $redirect], ['wp_die_handler', $die]];
    }

    private function unloadAdmin(): void
    {
        foreach ($this->adminFilters as [$hook, $callback]) {
            remove_filter($hook, $callback);
        }
        $this->adminFilters = [];
        $_GET = [];
        $_REQUEST = [];
    }

    /**
     * What `$handler` answered: `redirect:<url>` or `die:<status>:<message>`.
     */
    private static function answerOf(callable $handler): string
    {
        try {
            $handler();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        self::fail('The handler neither redirected nor died');
    }

    /**
     * What `$render` printed.
     */
    private static function printed(callable $render): string
    {
        ob_start();
        try {
            $render();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
