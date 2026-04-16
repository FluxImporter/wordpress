<?php

declare(strict_types=1);

// Test harness bucket for recording calls.
$GLOBALS['wp_test_calls'] = [];
$GLOBALS['wp_test_options'] = [];
$GLOBALS['wp_test_filters'] = [];
$GLOBALS['wp_test_http_calls'] ??= [];
$GLOBALS['wp_test_http_queue'] ??= [];

if (! function_exists('add_action')) {
    function add_action(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool {
        $GLOBALS['wp_test_calls']['add_action'][] = compact('hook', 'callback', 'priority', 'accepted_args');
        return true;
    }
}

if (! function_exists('add_filter')) {
    function add_filter(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool {
        $GLOBALS['wp_test_calls']['add_filter'][] = compact('hook', 'callback', 'priority', 'accepted_args');
        return true;
    }
}

if (! function_exists('apply_filters')) {
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
        if (isset($GLOBALS['wp_test_filters'][$hook]) && is_callable($GLOBALS['wp_test_filters'][$hook])) {
            return ($GLOBALS['wp_test_filters'][$hook])($value, ...$args);
        }
        return $value;
    }
}

if (! function_exists('do_action')) {
    function do_action(string $hook, mixed ...$args): void {
        $GLOBALS['wp_test_calls']['do_action'][] = ['hook' => $hook, 'args' => $args];
    }
}

if (! function_exists('register_activation_hook')) {
    function register_activation_hook(string $file, callable $callback): void {
        $GLOBALS['wp_test_calls']['register_activation_hook'][] = compact('file', 'callback');
    }
}

if (! function_exists('register_deactivation_hook')) {
    function register_deactivation_hook(string $file, callable $callback): void {
        $GLOBALS['wp_test_calls']['register_deactivation_hook'][] = compact('file', 'callback');
    }
}

if (! function_exists('register_rest_route')) {
    function register_rest_route(string $namespace, string $route, array $args = [], bool $override = false): bool {
        $GLOBALS['wp_test_calls']['register_rest_route'][] = compact('namespace', 'route', 'args', 'override');
        return true;
    }
}

if (! function_exists('register_post_status')) {
    function register_post_status(string $status, array $args = []): object {
        $GLOBALS['wp_test_calls']['register_post_status'][] = compact('status', 'args');
        return (object) $args;
    }
}

if (! function_exists('get_option')) {
    function get_option(string $name, mixed $default = false): mixed {
        return $GLOBALS['wp_test_options'][$name] ?? $default;
    }
}

if (! function_exists('update_option')) {
    function update_option(string $name, mixed $value, bool $autoload = true): bool {
        $GLOBALS['wp_test_options'][$name] = $value;
        return true;
    }
}

if (! function_exists('delete_option')) {
    function delete_option(string $name): bool {
        unset($GLOBALS['wp_test_options'][$name]);
        return true;
    }
}

if (! function_exists('current_user_can')) {
    function current_user_can(string $cap): bool {
        return $GLOBALS['wp_test_current_user_can'] ?? true;
    }
}

if (! function_exists('__')) {
    function __(string $text, string $domain = 'default'): string {
        return $text;
    }
}

if (! function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string {
        return $text;
    }
}

if (! function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string {
        return trim(strip_tags($str));
    }
}

if (! function_exists('flush_rewrite_rules')) {
    function flush_rewrite_rules(bool $hard = true): void {
        $GLOBALS['wp_test_calls']['flush_rewrite_rules'][] = ['hard' => $hard];
    }
}

if (! function_exists('plugin_basename')) {
    function plugin_basename(string $file): string {
        return basename(dirname($file)) . '/' . basename($file);
    }
}

if (! function_exists('plugin_dir_path')) {
    function plugin_dir_path(string $file): string {
        return trailingslashit(dirname($file));
    }
}

if (! function_exists('plugin_dir_url')) {
    function plugin_dir_url(string $file): string {
        return 'https://example.test/wp-content/plugins/' . basename(dirname($file)) . '/';
    }
}

if (! function_exists('trailingslashit')) {
    function trailingslashit(string $str): string {
        return rtrim($str, '/\\') . '/';
    }
}

if (! function_exists('dbDelta')) {
    function dbDelta(string|array $queries, bool $execute = true): array {
        $GLOBALS['wp_test_calls']['dbDelta'][] = ['queries' => $queries, 'execute' => $execute];
        return [];
    }
}

if (! function_exists('wp_remote_request')) {
    /**
     * Test stub. Pops the next entry from $GLOBALS['wp_test_http_queue'].
     * Queue entry shape: ['body' => string, 'status' => int, 'headers' => array<string,string>]
     * or a WP_Error instance. Exhausted queue returns a 200 empty response.
     */
    function wp_remote_request(string $url, array $args = []): array|WP_Error
    {
        $GLOBALS['wp_test_http_calls'][] = ['url' => $url, 'args' => $args];
        $queue = $GLOBALS['wp_test_http_queue'] ?? [];
        if ([] === $queue) {
            return ['body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'headers' => []];
        }
        $next = array_shift($queue);
        $GLOBALS['wp_test_http_queue'] = $queue;
        if ($next instanceof WP_Error) {
            return $next;
        }
        return [
            'body'     => (string) ($next['body'] ?? ''),
            'response' => ['code' => (int) ($next['status'] ?? 200), 'message' => 'OK'],
            'headers'  => (array) ($next['headers'] ?? []),
        ];
    }
}

if (! function_exists('wp_remote_get')) {
    function wp_remote_get(string $url, array $args = []): array|WP_Error
    {
        $args['method'] = 'GET';
        return wp_remote_request($url, $args);
    }
}

if (! function_exists('wp_remote_post')) {
    function wp_remote_post(string $url, array $args = []): array|WP_Error
    {
        $args['method'] = 'POST';
        return wp_remote_request($url, $args);
    }
}

if (! function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body(array|WP_Error $response): string
    {
        if ($response instanceof WP_Error) {
            return '';
        }
        return (string) ($response['body'] ?? '');
    }
}

if (! function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code(array|WP_Error $response): int
    {
        if ($response instanceof WP_Error) {
            return 0;
        }
        return (int) ($response['response']['code'] ?? 0);
    }
}

if (! function_exists('is_wp_error')) {
    function is_wp_error(mixed $thing): bool
    {
        return $thing instanceof WP_Error;
    }
}

if (! function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $data, int $flags = 0): string|false
    {
        return json_encode($data, $flags);
    }
}

if (! function_exists('add_query_arg')) {
    /**
     * Simplified reimplementation matching core's two common call signatures:
     * add_query_arg(array $args, string $url) or add_query_arg(string $key, string $value, string $url).
     */
    function add_query_arg(mixed ...$args): string
    {
        if (is_array($args[0])) {
            [$params, $url] = [$args[0], (string) $args[1]];
        } else {
            $params = [(string) $args[0] => (string) $args[1]];
            $url = (string) $args[2];
        }

        $parsed = parse_url($url);
        parse_str($parsed['query'] ?? '', $existing);
        $merged = array_merge($existing, $params);
        $query = http_build_query($merged);

        $scheme   = isset($parsed['scheme']) ? $parsed['scheme'] . '://' : '';
        $userinfo = '';
        if (isset($parsed['user'])) {
            $userinfo = $parsed['user'] . (isset($parsed['pass']) ? ':' . $parsed['pass'] : '') . '@';
        }
        $host     = $parsed['host'] ?? '';
        $port     = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        $path     = $parsed['path'] ?? '';
        $queryStr = '' !== $query ? '?' . $query : '';
        $fragment = isset($parsed['fragment']) ? '#' . $parsed['fragment'] : '';

        return $scheme . $userinfo . $host . $port . $path . $queryStr . $fragment;
    }
}

if (! defined('ABSPATH')) {
    define('ABSPATH', '/tmp/wp/');
}

if (! defined('WPINC')) {
    define('WPINC', 'wp-includes');
}
