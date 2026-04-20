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

if (! function_exists('wp_upload_dir')) {
    function wp_upload_dir(): array
    {
        $base = $GLOBALS['wp_test_uploads_base'] ?? sys_get_temp_dir();
        return [
            'path'    => $base,
            'url'     => 'https://example.test/uploads',
            'subdir'  => '',
            'basedir' => $base,
            'baseurl' => 'https://example.test/uploads',
            'error'   => false,
        ];
    }
}

if (! function_exists('wp_max_upload_size')) {
    function wp_max_upload_size(): int
    {
        return (int) ($GLOBALS['wp_test_max_upload_size'] ?? 2 * 1024 * 1024);
    }
}

if (! function_exists('wp_check_filetype')) {
    function wp_check_filetype(string $filename, mixed $mimes = null): array
    {
        $map = [
            'json' => 'application/json',
            'xml'  => 'application/xml',
            'csv'  => 'text/csv',
        ];
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        if (isset($map[$ext])) {
            return ['ext' => $ext, 'type' => $map[$ext]];
        }
        return ['ext' => false, 'type' => false];
    }
}

if (! function_exists('wp_handle_upload')) {
    /**
     * Test stub. Respects $GLOBALS['wp_test_upload_override'] to force an error.
     * Moves $file['tmp_name'] to basedir/$file['name'] via copy().
     *
     * @param array{name: string, tmp_name: string, error: int, size: int, type: string} $file
     * @param array<string, mixed>                                                       $overrides
     * @return array{file: string, url: string, type: string}|array{error: string}
     */
    function wp_handle_upload(array $file, array $overrides = []): array
    {
        if (! empty($GLOBALS['wp_test_upload_override'])) {
            return $GLOBALS['wp_test_upload_override'];
        }
        $base = $GLOBALS['wp_test_uploads_base'] ?? sys_get_temp_dir();
        $dest = $base . '/' . basename($file['name']);
        if (! @copy($file['tmp_name'], $dest)) {
            return ['error' => 'copy failed'];
        }
        return [
            'file' => $dest,
            'url'  => 'https://example.test/uploads/' . basename($file['name']),
            'type' => (string) ($file['type'] ?? 'application/octet-stream'),
        ];
    }
}

if (! function_exists('wp_delete_file')) {
    function wp_delete_file(string $path): void
    {
        if (file_exists($path)) {
            @unlink($path);
        }
    }
}

if (! function_exists('sanitize_file_name')) {
    function sanitize_file_name(string $filename): string
    {
        $filename = basename($filename);
        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', $filename) ?? $filename;
        return trim($filename, '-');
    }
}

if (! function_exists('wp_generate_password')) {
    function wp_generate_password(int $length = 12, bool $specialChars = true, bool $extraSpecialChars = false): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $out;
    }
}

if (! defined('ABSPATH')) {
    define('ABSPATH', '/tmp/wp/');
}

if (! defined('WPINC')) {
    define('WPINC', 'wp-includes');
}
