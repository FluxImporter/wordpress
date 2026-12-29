<?php

declare(strict_types=1);

// Test harness bucket for recording calls.
$GLOBALS['wp_test_calls'] = [];
$GLOBALS['wp_test_options'] = [];
$GLOBALS['wp_test_filters'] = [];
// Registered action callbacks, keyed by hook, in registration order. do_action() runs them;
// nothing in src/ fired an action before Slice R, so the stub only recorded the call.
$GLOBALS['wp_test_actions'] = [];
$GLOBALS['wp_test_http_calls'] ??= [];
$GLOBALS['wp_test_http_queue'] ??= [];
$GLOBALS['wp_test_posts']        ??= [];
$GLOBALS['wp_test_postmeta']     ??= [];
$GLOBALS['wp_test_terms']        ??= [];
$GLOBALS['wp_test_post_id_seq']  ??= 0;
$GLOBALS['wp_test_transients']   ??= [];
$GLOBALS['wp_test_cache_flushes'] ??= 0;
$GLOBALS['wp_test_users']          ??= [];
$GLOBALS['wp_test_usermeta']       ??= [];
$GLOBALS['wp_test_user_id_seq']    ??= 0;
$GLOBALS['wp_test_term_store']     ??= [];
$GLOBALS['wp_test_termmeta']       ??= [];
$GLOBALS['wp_test_term_id_seq']    ??= 0;
$GLOBALS['wp_test_post_types']     ??= [];
$GLOBALS['wp_test_taxonomies']     ??= [];
$GLOBALS['wp_test_insert_user_override'] ??= null;
$GLOBALS['wp_test_update_user_override'] ??= null;
$GLOBALS['wp_test_insert_term_override'] ??= null;
$GLOBALS['wp_test_update_term_override'] ??= null;
$GLOBALS['wp_test_current_screen'] = null;

/**
 * Normalises whatever is stored under a hook key into a list of listener entries.
 *
 * Two shapes are supported. add_filter()/add_action() store a list of
 * ['callback' => ..., 'priority' => int, 'accepted_args' => int] entries, which is how a
 * chain of several listeners is represented. Around twenty tests instead assign a bare
 * callable straight into $GLOBALS['wp_test_filters'][$hook]; that keeps working and keeps
 * its old contract of receiving every argument, which is what accepted_args === null means.
 *
 * @return list<array{callback: mixed, priority: int, accepted_args: int|null}>
 */
function flux_test_hook_entries(mixed $stored): array
{
    if (null === $stored) {
        return [];
    }
    // Checked before the array branch: [$object, 'method'] is both an array and a callable.
    if (is_callable($stored)) {
        return [['callback' => $stored, 'priority' => 10, 'accepted_args' => null]];
    }
    if (! is_array($stored)) {
        return [];
    }

    $entries = [];
    foreach ($stored as $entry) {
        if (! is_array($entry) || ! array_key_exists('callback', $entry)) {
            continue;
        }
        $accepted = $entry['accepted_args'] ?? null;
        $entries[] = [
            'callback'      => $entry['callback'],
            'priority'      => (int) ($entry['priority'] ?? 10),
            'accepted_args' => null === $accepted ? null : (int) $accepted,
        ];
    }

    // usort is stable in PHP 8, so registration order survives within one priority.
    usort($entries, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']);

    return $entries;
}

/**
 * Slices the argument list the way WordPress does, to the listener's accepted_args.
 *
 * @param  list<mixed> $args
 * @return list<mixed>
 */
function flux_test_hook_args(array $args, ?int $accepted): array
{
    return null === $accepted ? $args : array_slice($args, 0, max(0, $accepted));
}

/**
 * Mirrors WordPress's _wp_filter_build_unique_id(): the identity a callback is registered,
 * deduplicated, removed and looked up by. A string callback (a function name, or the
 * 'Class::method' form) is its own id. Otherwise the id is built from the target object's own
 * identity (spl_object_hash), never its source code -- which is why two closures with
 * identical bodies are still two distinct listeners in real WordPress, and here.
 */
function flux_test_callback_id(callable $callback): ?string
{
    if (is_string($callback)) {
        return $callback;
    }
    if (is_object($callback)) {
        // Closures (and any other invokable object) are identified by their own identity.
        $callback = [$callback, ''];
    } else {
        $callback = (array) $callback;
    }
    if (is_object($callback[0])) {
        return spl_object_hash($callback[0]) . $callback[1];
    }
    if (is_string($callback[0])) {
        return $callback[0] . '::' . $callback[1];
    }
    return null;
}

/**
 * Shared by add_filter()/add_action(): WordPress stores callbacks keyed by [priority][id], so
 * registering the same callback at the same priority twice overwrites that one slot rather
 * than adding a second listener -- and, because overwriting a PHP array key in place does not
 * move it, the callback keeps its original position in the chain rather than moving to the
 * end. A different priority, or a different callback (by the id above), is a new entry -- two
 * extensions filtering one hook is the case handle_custom_field's $handled parameter exists
 * for, so a chain of distinct listeners is still the point of this function, not just dedup.
 *
 * @param  list<array{callback: mixed, priority: int, accepted_args: int|null}> $chain
 * @return list<array{callback: mixed, priority: int, accepted_args: int|null}>
 */
function flux_test_add_hook_entry(array $chain, callable $callback, int $priority, int $accepted_args): array
{
    $id = flux_test_callback_id($callback);
    foreach ($chain as $index => $entry) {
        if ($entry['priority'] !== $priority || ! is_callable($entry['callback'])) {
            continue;
        }
        if (flux_test_callback_id($entry['callback']) === $id) {
            $chain[$index] = compact('callback', 'priority', 'accepted_args');
            return $chain;
        }
    }
    $chain[] = compact('callback', 'priority', 'accepted_args');
    return $chain;
}

if (! function_exists('add_action')) {
    function add_action(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool
    {
        $GLOBALS['wp_test_calls']['add_action'][] = compact('hook', 'callback', 'priority', 'accepted_args');
        $chain = flux_test_hook_entries($GLOBALS['wp_test_actions'][$hook] ?? null);
        $GLOBALS['wp_test_actions'][$hook] = flux_test_add_hook_entry($chain, $callback, $priority, $accepted_args);
        return true;
    }
}

if (! function_exists('add_filter')) {
    function add_filter(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool
    {
        $GLOBALS['wp_test_calls']['add_filter'][] = compact('hook', 'callback', 'priority', 'accepted_args');
        $chain = flux_test_hook_entries($GLOBALS['wp_test_filters'][$hook] ?? null);
        $GLOBALS['wp_test_filters'][$hook] = flux_test_add_hook_entry($chain, $callback, $priority, $accepted_args);
        return true;
    }
}

if (! function_exists('remove_filter')) {
    function remove_filter(string $hook, callable $callback, int $priority = 10): bool
    {
        $stored = $GLOBALS['wp_test_filters'][$hook] ?? null;
        if (null === $stored) {
            return false;
        }
        if (is_callable($stored)) {
            if ($stored === $callback) {
                unset($GLOBALS['wp_test_filters'][$hook]);
                return true;
            }
            return false;
        }

        $kept = [];
        $removed = false;
        foreach (flux_test_hook_entries($stored) as $entry) {
            if (! $removed && $entry['callback'] === $callback && $entry['priority'] === $priority) {
                $removed = true;
                continue;
            }
            $kept[] = $entry;
        }
        if ([] === $kept) {
            unset($GLOBALS['wp_test_filters'][$hook]);
        } else {
            $GLOBALS['wp_test_filters'][$hook] = $kept;
        }
        return $removed;
    }
}

if (! function_exists('remove_action')) {
    // The action twin of remove_filter() above -- same comparison, same priority
    // sensitivity, targeting $wp_test_actions instead of $wp_test_filters.
    function remove_action(string $hook, callable $callback, int $priority = 10): bool
    {
        $stored = $GLOBALS['wp_test_actions'][$hook] ?? null;
        if (null === $stored) {
            return false;
        }
        if (is_callable($stored)) {
            if ($stored === $callback) {
                unset($GLOBALS['wp_test_actions'][$hook]);
                return true;
            }
            return false;
        }

        $kept = [];
        $removed = false;
        foreach (flux_test_hook_entries($stored) as $entry) {
            if (! $removed && $entry['callback'] === $callback && $entry['priority'] === $priority) {
                $removed = true;
                continue;
            }
            $kept[] = $entry;
        }
        if ([] === $kept) {
            unset($GLOBALS['wp_test_actions'][$hook]);
        } else {
            $GLOBALS['wp_test_actions'][$hook] = $kept;
        }
        return $removed;
    }
}

/**
 * Shared by has_filter()/has_action(). Mirrors WP_Hook::has_filter(): with no $callback,
 * whether anything at all is registered; with one, the priority it is registered at, or false;
 * with a $priority too, whether it is registered at exactly that one.
 *
 * @param list<array{callback: mixed, priority: int, accepted_args: int|null}> $entries
 */
function flux_test_has_hook(array $entries, callable|false $callback, int|false $priority): bool|int
{
    if (false === $callback) {
        return [] !== $entries;
    }
    $id = flux_test_callback_id($callback);
    if (null === $id) {
        return false;
    }
    foreach ($entries as $entry) {
        if (! is_callable($entry['callback']) || flux_test_callback_id($entry['callback']) !== $id) {
            continue;
        }
        if (false === $priority) {
            return $entry['priority'];
        }
        if ($entry['priority'] === $priority) {
            return true;
        }
    }
    return false;
}

/**
 * wp_unique_term_slug(): a slug already taken in a taxonomy gains a numeric suffix rather
 * than being refused. Core's version also walks parents for a hierarchical taxonomy before
 * falling back to a counter; this models the counter alone, which is the part that decides
 * whether an insert succeeds.
 */
function flux_test_unique_term_slug(string $slug, string $taxonomy): string
{
    $taken = [];
    foreach ($GLOBALS['wp_test_term_store'] ?? [] as $row) {
        if ((string) ($row['taxonomy'] ?? '') === $taxonomy) {
            $taken[(string) ($row['slug'] ?? '')] = true;
        }
    }
    if (! isset($taken[$slug])) {
        return $slug;
    }
    $suffix = 2;
    while (isset($taken[$slug . '-' . (string) $suffix])) {
        $suffix++;
    }
    return $slug . '-' . (string) $suffix;
}

if (! function_exists('has_filter')) {
    function has_filter(string $hook_name, callable|false $callback = false, int|false $priority = false): bool|int
    {
        return flux_test_has_hook(
            flux_test_hook_entries($GLOBALS['wp_test_filters'][$hook_name] ?? null),
            $callback,
            $priority,
        );
    }
}

if (! function_exists('has_action')) {
    function has_action(string $hook_name, callable|false $callback = false, int|false $priority = false): bool|int
    {
        return flux_test_has_hook(
            flux_test_hook_entries($GLOBALS['wp_test_actions'][$hook_name] ?? null),
            $callback,
            $priority,
        );
    }
}

if (! function_exists('apply_filters')) {
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
    {
        foreach (flux_test_hook_entries($GLOBALS['wp_test_filters'][$hook] ?? null) as $entry) {
            if (! is_callable($entry['callback'])) {
                continue;
            }
            // The filtered value is argument one, so it is threaded through the chain.
            $passed = flux_test_hook_args(array_merge([$value], $args), $entry['accepted_args']);
            $value = ($entry['callback'])(...$passed);
        }
        return $value;
    }
}

if (! function_exists('do_action')) {
    function do_action(string $hook, mixed ...$args): void
    {
        $GLOBALS['wp_test_calls']['do_action'][] = ['hook' => $hook, 'args' => $args];
        foreach (flux_test_hook_entries($GLOBALS['wp_test_actions'][$hook] ?? null) as $entry) {
            if (! is_callable($entry['callback'])) {
                continue;
            }
            ($entry['callback'])(...flux_test_hook_args($args, $entry['accepted_args']));
        }
    }
}

if (! function_exists('register_activation_hook')) {
    function register_activation_hook(string $file, callable $callback): void
    {
        $GLOBALS['wp_test_calls']['register_activation_hook'][] = compact('file', 'callback');
    }
}

if (! function_exists('register_deactivation_hook')) {
    function register_deactivation_hook(string $file, callable $callback): void
    {
        $GLOBALS['wp_test_calls']['register_deactivation_hook'][] = compact('file', 'callback');
    }
}

if (! function_exists('register_rest_route')) {
    function register_rest_route(string $namespace, string $route, array $args = [], bool $override = false): bool
    {
        $GLOBALS['wp_test_calls']['register_rest_route'][] = compact('namespace', 'route', 'args', 'override');
        return true;
    }
}

if (! function_exists('register_post_status')) {
    function register_post_status(string $status, array $args = []): object
    {
        $GLOBALS['wp_test_calls']['register_post_status'][] = compact('status', 'args');
        return (object) $args;
    }
}

if (! function_exists('get_option')) {
    function get_option(string $name, mixed $default = false): mixed
    {
        return $GLOBALS['wp_test_options'][$name] ?? $default;
    }
}

if (! function_exists('update_option')) {
    function update_option(string $name, mixed $value, bool $autoload = true): bool
    {
        $GLOBALS['wp_test_options'][$name] = $value;
        return true;
    }
}

if (! function_exists('delete_option')) {
    function delete_option(string $name): bool
    {
        unset($GLOBALS['wp_test_options'][$name]);
        return true;
    }
}

if (! function_exists('current_user_can')) {
    function current_user_can(string $cap): bool
    {
        return $GLOBALS['wp_test_current_user_can'] ?? true;
    }
}

if (! function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

if (! function_exists('_n')) {
    function _n(string $single, string $plural, int $number, string $domain = 'default'): string
    {
        return 1 === $number ? $single : $plural;
    }
}

if (! function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

if (! function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string
    {
        return trim(strip_tags($str));
    }
}

if (! function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field(string $str): string
    {
        return trim(strip_tags($str));
    }
}

if (! function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $text, bool $remove_breaks = false): string
    {
        return $remove_breaks ? preg_replace('/\s+/', ' ', strip_tags($text)) : strip_tags($text);
    }
}

if (! function_exists('flush_rewrite_rules')) {
    function flush_rewrite_rules(bool $hard = true): void
    {
        $GLOBALS['wp_test_calls']['flush_rewrite_rules'][] = ['hard' => $hard];
    }
}

if (! function_exists('plugin_basename')) {
    function plugin_basename(string $file): string
    {
        return basename(dirname($file)) . '/' . basename($file);
    }
}

if (! function_exists('plugin_dir_path')) {
    function plugin_dir_path(string $file): string
    {
        return trailingslashit(dirname($file));
    }
}

if (! function_exists('plugin_dir_url')) {
    function plugin_dir_url(string $file): string
    {
        return 'https://example.test/wp-content/plugins/' . basename(dirname($file)) . '/';
    }
}

if (! function_exists('trailingslashit')) {
    function trailingslashit(string $str): string
    {
        return rtrim($str, '/\\') . '/';
    }
}

if (! function_exists('dbDelta')) {
    function dbDelta(string|array $queries, bool $execute = true): array
    {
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
    /**
     * Mirrors core: only the extensions in get_allowed_mime_types() resolve. Core allows
     * csv but NOT json or xml, so a caller that wants those has to add them through the
     * upload_mimes filter — exactly as it must on a real site.
     */
    function wp_check_filetype(string $filename, mixed $mimes = null): array
    {
        $map = is_array($mimes) ? $mimes : apply_filters('upload_mimes', ['csv' => 'text/csv', 'txt' => 'text/plain']);
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        if (isset($map[$ext])) {
            return ['ext' => $ext, 'type' => (string) $map[$ext]];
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
        // As core: the folder is `upload_dir`'s filtered `path`, the name the `unique_filename_callback` gives.
        $uploads = apply_filters('upload_dir', wp_upload_dir());
        $name = basename($file['name']);
        $callback = $overrides['unique_filename_callback'] ?? null;
        if (is_callable($callback)) {
            $ext = pathinfo($name, PATHINFO_EXTENSION);
            $ext = '' === $ext ? '' : '.' . strtolower($ext);
            $name = $callback($uploads['path'], $name, $ext);
        }
        if (! is_dir($uploads['path'])) {
            mkdir($uploads['path'], 0755, true);
        }
        $dest = $uploads['path'] . '/' . $name;
        if (! @copy($file['tmp_name'], $dest)) {
            return ['error' => 'copy failed'];
        }
        return [
            'file' => $dest,
            'url'  => $uploads['url'] . '/' . $name,
            'type' => (string) ($file['type'] ?? 'application/octet-stream'),
        ];
    }
}

if (! function_exists('get_temp_dir')) {
    function get_temp_dir(): string
    {
        return rtrim(sys_get_temp_dir(), '/') . '/';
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

if (! function_exists('absint')) {
    function absint(mixed $value): int
    {
        return abs((int) $value);
    }
}

if (! function_exists('set_transient')) {
    function set_transient(string $key, mixed $value, int $expiration = 0): bool
    {
        $GLOBALS['wp_test_transients'][$key] = [
            'value'      => $value,
            'expiration' => $expiration,
        ];
        return true;
    }
}

if (! function_exists('get_transient')) {
    function get_transient(string $key): mixed
    {
        return $GLOBALS['wp_test_transients'][$key]['value'] ?? false;
    }
}

if (! function_exists('delete_transient')) {
    function delete_transient(string $key): bool
    {
        $existed = array_key_exists($key, $GLOBALS['wp_test_transients']);
        unset($GLOBALS['wp_test_transients'][$key]);
        return $existed;
    }
}

if (! function_exists('wp_cache_flush_runtime')) {
    function wp_cache_flush_runtime(): bool
    {
        $GLOBALS['wp_test_cache_flushes']++;
        return true;
    }
}

if (! function_exists('wp_insert_post')) {
    /**
     * @param array<string, mixed> $postarr
     */
    function wp_insert_post(array $postarr, bool $wpError = false): int|WP_Error
    {
        if (! empty($GLOBALS['wp_test_insert_override'])) {
            return $GLOBALS['wp_test_insert_override'];
        }
        // Real wp_insert_post() (wp-includes/post.php, the `if ( ! empty( $postarr['ID'] ) )`
        // branch) treats a non-empty ID as an UPDATE of that post, and refuses an ID no post
        // owns. This stub used to force `['ID' => $id]` last and so discarded a supplied one
        // entirely, which made the most destructive thing a mapped_data listener can do --
        // routing a create onto an unrelated entity -- invisible to every test.
        //
        // Both halves are modelled on purpose. Without the update branch, a create carrying
        // someone else's ID looks harmless here while it overwrites that post on a real site.
        // Without the refusal, a create that correctly strips the ID is indistinguishable
        // from one that merely ignored it.
        if (! empty($postarr['ID'])) {
            $existingId = (int) $postarr['ID'];
            if (! isset($GLOBALS['wp_test_posts'][$existingId])) {
                return $wpError ? new WP_Error('invalid_post', 'Invalid post ID.') : 0;
            }
            $GLOBALS['wp_test_posts'][$existingId] = array_merge(
                $GLOBALS['wp_test_posts'][$existingId],
                $postarr,
                ['ID' => $existingId],
            );
            return $existingId;
        }
        $id = ++$GLOBALS['wp_test_post_id_seq'];
        $GLOBALS['wp_test_posts'][$id] = array_merge(
            ['ID' => $id, 'post_status' => 'publish', 'post_type' => 'post'],
            $postarr,
            ['ID' => $id],
        );
        return $id;
    }
}

if (! function_exists('wp_update_post')) {
    /**
     * @param array<string, mixed> $postarr
     */
    function wp_update_post(array $postarr, bool $wpError = false): int|WP_Error
    {
        if (! empty($GLOBALS['wp_test_update_override'])) {
            return $GLOBALS['wp_test_update_override'];
        }
        $id = (int) ($postarr['ID'] ?? 0);
        if ($id <= 0 || ! isset($GLOBALS['wp_test_posts'][$id])) {
            return $wpError ? new WP_Error('invalid_post', 'Post not found') : 0;
        }
        $GLOBALS['wp_test_posts'][$id] = array_merge($GLOBALS['wp_test_posts'][$id], $postarr);
        return $id;
    }
}

if (! function_exists('get_post_status')) {
    function get_post_status(int $postId): string|false
    {
        return $GLOBALS['wp_test_posts'][$postId]['post_status'] ?? false;
    }
}

if (! function_exists('update_post_meta')) {
    function update_post_meta(int $postId, string $key, mixed $value, mixed $prev = ''): bool
    {
        $GLOBALS['wp_test_postmeta'][$postId][$key] = $value;
        return true;
    }
}

if (! function_exists('get_post_meta')) {
    function get_post_meta(int $postId, string $key = '', bool $single = false): mixed
    {
        $bag = $GLOBALS['wp_test_postmeta'][$postId] ?? [];
        if ('' === $key) {
            return $bag;
        }
        if (! array_key_exists($key, $bag)) {
            return $single ? '' : [];
        }
        $value = $bag[$key];
        return $single ? $value : [$value];
    }
}

if (! function_exists('wp_set_object_terms')) {
    /**
     * @param int|list<int|string> $terms
     * @return list<int>|WP_Error
     */
    function wp_set_object_terms(int $objectId, int|array $terms, string $taxonomy, bool $append = false): array|WP_Error
    {
        if (! empty($GLOBALS['wp_test_set_terms_override'])) {
            return $GLOBALS['wp_test_set_terms_override'];
        }
        $list = is_array($terms) ? $terms : [$terms];
        $GLOBALS['wp_test_terms'][$objectId][$taxonomy] = $append
            ? array_values(array_unique(array_merge(
                $GLOBALS['wp_test_terms'][$objectId][$taxonomy] ?? [],
                $list,
            )))
            : array_values($list);
        return array_map('intval', range(1, count($list)));
    }
}

if (! function_exists('wp_insert_user')) {
    /**
     * @param array<string, mixed> $userdata
     */
    function wp_insert_user(array $userdata): int|WP_Error
    {
        if (! empty($GLOBALS['wp_test_insert_user_override'])) {
            return $GLOBALS['wp_test_insert_user_override'];
        }
        // Real wp_insert_user() (wp-includes/user.php) treats a non-empty ID as an update of
        // that user and refuses an ID no user owns -- see wp_insert_post() above for why the
        // stub has to model both halves rather than discarding a supplied ID.
        $update = false;
        $existingId = 0;
        if (! empty($userdata['ID'])) {
            $existingId = (int) $userdata['ID'];
            if (! isset($GLOBALS['wp_test_users'][$existingId])) {
                return new WP_Error('invalid_user_id', 'Invalid user ID.');
            }
            $update = true;
        }
        $stored = $update ? $GLOBALS['wp_test_users'][$existingId] : [];
        $login = (string) ($userdata['user_login'] ?? $stored['user_login'] ?? '');
        if ('' === $login) {
            return new WP_Error('empty_user_login', 'Cannot create a user with an empty login name.');
        }
        $email = (string) ($userdata['user_email'] ?? $stored['user_email'] ?? '');
        $pass  = (string) ($userdata['user_pass'] ?? '');
        if (! $update && '' === $email && '' === $pass) {
            return new WP_Error('user_email_or_pass_required', 'A user requires either an email or password.');
        }
        // The two uniqueness checks have DIFFERENT guards, which an earlier version of this
        // stub got wrong by treating them alike.
        //
        // user.php:2270 -- login, create path only: `if ( ! $update && username_exists(
        // $user_login ) )`. A user keeping its own login through an update is not a duplicate
        // of itself. Compared exactly here; WordPress's username_exists() goes through SQL,
        // whose case sensitivity is a collation property and not something the PHP source
        // states, so this stub does not claim to model it.
        if (! $update) {
            foreach ($GLOBALS['wp_test_users'] as $existing) {
                if ((string) ($existing['user_login'] ?? '') === $login) {
                    return new WP_Error('existing_user_login', 'Sorry, that username already exists!');
                }
            }
        }
        // user.php:2344-2349 -- email, on a create AND on an update that CHANGES the address:
        // `( ! $update || ( ! empty( $old_user_data ) && 0 !== strcasecmp( $user_email,
        // $old_user_data->user_email ) ) ) && ! defined( 'WP_IMPORTING' ) && email_exists(
        // $user_email )`. An update that leaves the address alone skips the check entirely,
        // which is why no self-exclusion is needed here either.
        //
        // The WP_IMPORTING arm is deliberately NOT modelled: this plugin never defines that
        // constant (nothing in src/ or fluximporter.php does), so on a real site the check
        // always applies to our writes. Modelling the escape hatch would make the stub
        // looser than the code path we actually take.
        $emailChanged = ! $update || 0 !== strcasecmp($email, (string) ($stored['user_email'] ?? ''));
        if ('' !== $email && $emailChanged) {
            foreach ($GLOBALS['wp_test_users'] as $existing) {
                if (0 === strcasecmp((string) ($existing['user_email'] ?? ''), $email)) {
                    return new WP_Error('existing_user_email', 'Sorry, that email address is already used!');
                }
            }
        }
        if ($update) {
            $GLOBALS['wp_test_users'][$existingId] = array_merge(
                $GLOBALS['wp_test_users'][$existingId],
                $userdata,
                ['ID' => $existingId],
            );
            if (isset($userdata['description'])) {
                $GLOBALS['wp_test_usermeta'][$existingId]['description'] = (string) $userdata['description'];
            }
            return $existingId;
        }
        $id = ++$GLOBALS['wp_test_user_id_seq'];
        $GLOBALS['wp_test_users'][$id] = array_merge(
            ['ID' => $id, 'user_login' => $login, 'user_email' => $email],
            $userdata,
            ['ID' => $id],
        );
        if (isset($userdata['description'])) {
            $GLOBALS['wp_test_usermeta'][$id]['description'] = (string) $userdata['description'];
        }
        return $id;
    }
}

if (! function_exists('wp_update_user')) {
    /**
     * @param array<string, mixed> $userdata
     */
    function wp_update_user(array $userdata): int|WP_Error
    {
        if (! empty($GLOBALS['wp_test_update_user_override'])) {
            return $GLOBALS['wp_test_update_user_override'];
        }
        $id = (int) ($userdata['ID'] ?? 0);
        if ($id <= 0 || ! isset($GLOBALS['wp_test_users'][$id])) {
            return new WP_Error('invalid_user_id', 'Invalid user ID.');
        }
        $GLOBALS['wp_test_users'][$id] = array_merge($GLOBALS['wp_test_users'][$id], $userdata);
        if (isset($userdata['description'])) {
            $GLOBALS['wp_test_usermeta'][$id]['description'] = (string) $userdata['description'];
        }
        return $id;
    }
}

if (! function_exists('get_user_by')) {
    function get_user_by(string $field, mixed $value): object|false
    {
        foreach ($GLOBALS['wp_test_users'] as $user) {
            if (($user[$field] ?? null) === $value) {
                return (object) $user;
            }
        }
        return false;
    }
}

if (! function_exists('get_user_meta')) {
    function get_user_meta(int $userId, string $key = '', bool $single = false): mixed
    {
        $bag = $GLOBALS['wp_test_usermeta'][$userId] ?? [];
        if ('' === $key) {
            return $bag;
        }
        if (! array_key_exists($key, $bag)) {
            return $single ? '' : [];
        }
        $value = $bag[$key];
        return $single ? $value : [$value];
    }
}

if (! function_exists('update_user_meta')) {
    function update_user_meta(int $userId, string $key, mixed $value, mixed $prev = ''): bool
    {
        $GLOBALS['wp_test_usermeta'][$userId][$key] = $value;
        return true;
    }
}

if (! function_exists('wp_insert_term')) {
    /**
     * @param array<string, mixed> $args
     * @return array{term_id:int, term_taxonomy_id:int}|WP_Error
     */
    function wp_insert_term(string $name, string $taxonomy, array $args = []): array|WP_Error
    {
        if (! empty($GLOBALS['wp_test_insert_term_override'])) {
            return $GLOBALS['wp_test_insert_term_override'];
        }
        if ('' === trim($name)) {
            return new WP_Error('empty_term_name', 'A name is required to create a term.');
        }
        // wp-includes/taxonomy.php: `$slug_provided = ! empty( $args['slug'] )`, and an
        // absent or empty slug is derived from the name. `??` alone would keep an explicit
        // '' and diverge.
        $slugProvided = ! empty($args['slug']);
        $slug = $slugProvided ? (string) $args['slug'] : sanitize_title_for_query($name);
        $parent = (int) ($args['parent'] ?? 0);

        // Real wp_insert_term() refuses a duplicate on a NAME match and nothing else: both
        // term_exists returns are nested inside `if ( $name_match )`. The match is scoped to
        // the taxonomy and the parent, and compared case-insensitively
        // (`strtolower( $name ) === strtolower( $_match->name )`). A supplied slug narrows
        // that further -- `! $slug_provided || $name_match->slug === $slug || $slug_match` --
        // but never refuses on its own: a slug colliding with a DIFFERENTLY named term falls
        // through to wp_unique_term_slug() and inserts. This stub used to refuse that, which
        // was stricter than WordPress under a comment claiming to describe it.
        //
        // The existing term id travels as the error's DATA, which is what callers use to
        // recover the term they collided with.
        $nameMatch = null;
        $slugMatch = null;
        foreach ($GLOBALS['wp_test_term_store'] as $existing) {
            if ((string) ($existing['taxonomy'] ?? '') !== $taxonomy) {
                continue;
            }
            if (null === $slugMatch && (string) ($existing['slug'] ?? '') === $slug) {
                $slugMatch = $existing;
            }
            if (
                null === $nameMatch
                && (int) ($existing['parent'] ?? 0) === $parent
                && strtolower((string) ($existing['name'] ?? '')) === strtolower($name)
            ) {
                $nameMatch = $existing;
            }
        }
        if (null !== $nameMatch) {
            $slugAgrees = ! $slugProvided || (string) ($nameMatch['slug'] ?? '') === $slug;
            if (! is_taxonomy_hierarchical($taxonomy)) {
                if ($slugAgrees || null !== $slugMatch) {
                    return new WP_Error(
                        'term_exists',
                        'A term with the name provided already exists in this taxonomy.',
                        (int) ($nameMatch['term_id'] ?? 0),
                    );
                }
            } else {
                // taxonomy.php:2567. The message differs by hierarchy, and it is not
                // cosmetic: TermDestination::upsert() passes get_error_message() into
                // ImportResult::failed(), so this text reaches the user's run log.
                $collision = $slugAgrees ? $nameMatch : $slugMatch;
                if (null !== $collision) {
                    return new WP_Error(
                        'term_exists',
                        'A term with the name provided already exists with this parent.',
                        (int) ($collision['term_id'] ?? 0),
                    );
                }
            }
        }

        // wp_unique_term_slug(): a slug already taken in this taxonomy is suffixed rather
        // than refused. Modelled because it is what replaces the slug refusal removed above;
        // leaving it out would trade one divergence for another.
        $slug = flux_test_unique_term_slug($slug, $taxonomy);
        $id = ++$GLOBALS['wp_test_term_id_seq'];
        $GLOBALS['wp_test_term_store'][$id] = array_merge(
            [
                'term_id'     => $id,
                'name'        => $name,
                'taxonomy'    => $taxonomy,
                'slug'        => $slug,
                'description' => (string) ($args['description'] ?? ''),
                'parent'      => (int) ($args['parent'] ?? 0),
            ],
            $args,
            // slug and parent are forced last, after $args: the slug stored is the one
            // wp_unique_term_slug() settled on, which is not necessarily the one supplied,
            // and parent is stored as the int WordPress keeps it as.
            ['term_id' => $id, 'name' => $name, 'taxonomy' => $taxonomy, 'slug' => $slug, 'parent' => $parent],
        );
        return ['term_id' => $id, 'term_taxonomy_id' => $id];
    }
}

if (! function_exists('wp_update_term')) {
    /**
     * @param array<string, mixed> $args
     * @return array{term_id:int, term_taxonomy_id:int}|WP_Error
     */
    function wp_update_term(int $termId, string $taxonomy, array $args = []): array|WP_Error
    {
        if (! empty($GLOBALS['wp_test_update_term_override'])) {
            return $GLOBALS['wp_test_update_term_override'];
        }
        if (! isset($GLOBALS['wp_test_term_store'][$termId])) {
            return new WP_Error('invalid_term', 'Term does not exist.');
        }
        $GLOBALS['wp_test_term_store'][$termId] = array_merge(
            $GLOBALS['wp_test_term_store'][$termId],
            $args,
            ['term_id' => $termId, 'taxonomy' => $taxonomy],
        );
        return ['term_id' => $termId, 'term_taxonomy_id' => $termId];
    }
}

if (! function_exists('get_term')) {
    function get_term(int $termId, string $taxonomy = ''): object|null
    {
        $term = $GLOBALS['wp_test_term_store'][$termId] ?? null;
        if (null === $term) {
            return null;
        }
        if ('' !== $taxonomy && ($term['taxonomy'] ?? '') !== $taxonomy) {
            return null;
        }
        return (object) $term;
    }
}

if (! function_exists('get_term_meta')) {
    function get_term_meta(int $termId, string $key = '', bool $single = false): mixed
    {
        $bag = $GLOBALS['wp_test_termmeta'][$termId] ?? [];
        if ('' === $key) {
            return $bag;
        }
        if (! array_key_exists($key, $bag)) {
            return $single ? '' : [];
        }
        $value = $bag[$key];
        return $single ? $value : [$value];
    }
}

if (! function_exists('update_term_meta')) {
    function update_term_meta(int $termId, string $key, mixed $value, mixed $prev = ''): bool
    {
        $GLOBALS['wp_test_termmeta'][$termId][$key] = $value;
        return true;
    }
}

if (! function_exists('term_exists')) {
    function term_exists(string|int $term, string $taxonomy = ''): array|int|null
    {
        foreach ($GLOBALS['wp_test_term_store'] as $row) {
            if ('' !== $taxonomy && ($row['taxonomy'] ?? '') !== $taxonomy) {
                continue;
            }
            if (is_int($term) ? ($row['term_id'] ?? 0) === $term : ($row['name'] ?? '') === $term) {
                return ['term_id' => $row['term_id'], 'term_taxonomy_id' => $row['term_id']];
            }
        }
        return null;
    }
}

if (! function_exists('sanitize_title_for_query')) {
    function sanitize_title_for_query(string $value): string
    {
        $value = strtolower(trim($value));
        return (string) preg_replace('/[^a-z0-9]+/', '-', $value);
    }
}

if (! function_exists('get_post_types')) {
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    function get_post_types(array $args = [], string $output = 'names'): array
    {
        $seeded = $GLOBALS['wp_test_post_types'];
        if (isset($args['public'])) {
            $seeded = array_filter($seeded, static fn (array $row): bool => (bool) ($row['public'] ?? false) === (bool) $args['public']);
        }
        if ('names' === $output) {
            return array_combine(array_column($seeded, 'name'), array_column($seeded, 'name'));
        }
        $out = [];
        foreach ($seeded as $row) {
            $out[(string) $row['name']] = (object) $row;
        }
        return $out;
    }
}

if (! function_exists('get_taxonomies')) {
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    function get_taxonomies(array $args = [], string $output = 'names'): array
    {
        $seeded = $GLOBALS['wp_test_taxonomies'];
        if (isset($args['public'])) {
            $seeded = array_filter($seeded, static fn (array $row): bool => (bool) ($row['public'] ?? false) === (bool) $args['public']);
        }
        if ('names' === $output) {
            return array_combine(array_column($seeded, 'name'), array_column($seeded, 'name'));
        }
        $out = [];
        foreach ($seeded as $row) {
            $out[(string) $row['name']] = (object) $row;
        }
        return $out;
    }
}

if (! function_exists('is_taxonomy_hierarchical')) {
    /**
     * Test stub: reads the seeded taxonomy registry first, then falls back to WordPress's own
     * built-ins. create_initial_taxonomies() registers `category` hierarchical and every
     * other built-in -- post_tag, nav_menu, link_category, post_format, wp_theme -- flat, so
     * a test that seeds no registry still gets the right answer for the taxonomy it is most
     * likely to name. Anything unregistered and unknown is flat, as register_taxonomy()'s own
     * default is.
     */
    function is_taxonomy_hierarchical(string $taxonomy): bool
    {
        foreach ($GLOBALS['wp_test_taxonomies'] ?? [] as $row) {
            $props = (array) $row;
            if ((string) ($props['name'] ?? '') === $taxonomy) {
                return (bool) ($props['hierarchical'] ?? false);
            }
        }
        return 'category' === $taxonomy;
    }
}

if (! function_exists('get_object_taxonomies')) {
    /**
     * Test stub: taxonomies from $GLOBALS['wp_test_taxonomies'] whose object_type
     * includes the given post type. 'names' returns a list; 'objects' a name-keyed map.
     */
    function get_object_taxonomies(string|object|array $object, string $output = 'names'): array
    {
        $type = is_string($object) ? $object : '';
        $out = [];
        foreach ($GLOBALS['wp_test_taxonomies'] ?? [] as $row) {
            if (! in_array($type, (array) ($row['object_type'] ?? []), true)) {
                continue;
            }
            $out[(string) $row['name']] = 'names' === $output ? (string) $row['name'] : (object) $row;
        }
        return 'names' === $output ? array_values($out) : $out;
    }
}

if (! function_exists('add_menu_page')) {
    function add_menu_page(
        string $page_title,
        string $menu_title,
        string $capability,
        string $menu_slug,
        callable|string $callback = '',
        string $icon_url = '',
        int|null|float $position = null
    ): string {
        $GLOBALS['wp_test_calls']['add_menu_page'][] = compact(
            'page_title',
            'menu_title',
            'capability',
            'menu_slug',
            'callback',
            'icon_url',
            'position',
        );
        return 'toplevel_page_' . $menu_slug;
    }
}

if (! function_exists('add_submenu_page')) {
    function add_submenu_page(
        ?string $parent_slug,
        string $page_title,
        string $menu_title,
        string $capability,
        string $menu_slug,
        callable|string $callback = '',
        int|null|float $position = null
    ): string|false {
        $GLOBALS['wp_test_calls']['add_submenu_page'][] = compact(
            'parent_slug',
            'page_title',
            'menu_title',
            'capability',
            'menu_slug',
            'callback',
            'position',
        );
        return null === $parent_slug ? 'admin_page_' . $menu_slug : $parent_slug . '_page_' . $menu_slug;
    }
}

if (! function_exists('remove_submenu_page')) {
    function remove_submenu_page(string $menu_slug, string $submenu_slug): bool
    {
        $GLOBALS['wp_test_calls']['remove_submenu_page'][] = compact('menu_slug', 'submenu_slug');
        return true;
    }
}

if (! function_exists('wp_enqueue_script')) {
    /**
     * @param array<int, string> $deps
     */
    function wp_enqueue_script(
        string $handle,
        string $src = '',
        array $deps = [],
        string|bool|null $ver = false,
        bool|array $in_footer = false
    ): bool {
        $GLOBALS['wp_test_calls']['wp_enqueue_script'][] = compact('handle', 'src', 'deps', 'ver', 'in_footer');
        return true;
    }
}

if (! function_exists('wp_register_script')) {
    /**
     * @param array<int, string> $deps
     */
    function wp_register_script(
        string $handle,
        string $src,
        array $deps = [],
        string|bool|null $ver = false,
        bool|array $in_footer = false
    ): bool {
        $GLOBALS['wp_test_calls']['wp_register_script'][] = compact('handle', 'src', 'deps', 'ver', 'in_footer');
        return true;
    }
}

if (! function_exists('wp_enqueue_style')) {
    /**
     * @param array<int, string> $deps
     */
    function wp_enqueue_style(
        string $handle,
        string $src = '',
        array $deps = [],
        string|bool|null $ver = false,
        string $media = 'all'
    ): bool {
        $GLOBALS['wp_test_calls']['wp_enqueue_style'][] = compact('handle', 'src', 'deps', 'ver', 'media');
        return true;
    }
}

if (! function_exists('wp_register_style')) {
    /**
     * @param array<int, string> $deps
     */
    function wp_register_style(
        string $handle,
        string|false $src,
        array $deps = [],
        string|bool|null $ver = false,
        string $media = 'all'
    ): bool {
        $GLOBALS['wp_test_calls']['wp_register_style'][] = compact('handle', 'src', 'deps', 'ver', 'media');
        return true;
    }
}

if (! function_exists('wp_add_inline_style')) {
    function wp_add_inline_style(string $handle, string $data): bool
    {
        $GLOBALS['wp_test_calls']['wp_add_inline_style'][] = compact('handle', 'data');
        return true;
    }
}

if (! function_exists('wp_localize_script')) {
    function wp_localize_script(string $handle, string $object_name, mixed $data): bool
    {
        $GLOBALS['wp_test_calls']['wp_localize_script'][] = compact('handle', 'object_name', 'data');
        return true;
    }
}

if (! function_exists('wp_set_script_translations')) {
    function wp_set_script_translations(string $handle, string $domain = 'default', string $path = ''): bool
    {
        $GLOBALS['wp_test_calls']['wp_set_script_translations'][] = compact('handle', 'domain', 'path');
        return true;
    }
}

if (! function_exists('rest_url')) {
    function rest_url(string $path = '', string $scheme = 'rest'): string
    {
        return 'https://example.test/wp-json/' . ltrim($path, '/');
    }
}

if (! function_exists('wp_create_nonce')) {
    function wp_create_nonce(string $action = '-1'): string
    {
        return 'test-nonce-' . $action;
    }
}

if (! function_exists('get_current_screen')) {
    function get_current_screen(): ?object
    {
        return $GLOBALS['wp_test_current_screen'] ?? null;
    }
}

if (! function_exists('wp_check_post_lock')) {
    /**
     * The user holding the post's edit lock, from `$GLOBALS['wp_test_post_locks']` (post ID => user ID); false when
     * none does.
     */
    function wp_check_post_lock(int|WP_Post $post): int|false
    {
        $id = $post instanceof WP_Post ? $post->ID : $post;

        return $GLOBALS['wp_test_post_locks'][$id] ?? false;
    }
}

if (! defined('ABSPATH')) {
    define('ABSPATH', '/tmp/wp/');
}

if (! defined('WPINC')) {
    define('WPINC', 'wp-includes');
}

if (! function_exists('wp_get_environment_type')) {
    function wp_get_environment_type(): string
    {
        return (string) ($GLOBALS['wp_test_environment_type'] ?? 'production');
    }
}

if (! function_exists('_doing_it_wrong')) {
    function _doing_it_wrong(string $function_name, string $message, string $version): void
    {
        $GLOBALS['wp_test_calls']['_doing_it_wrong'][] = compact('function_name', 'message', 'version');
    }
}

if (! function_exists('wp_mkdir_p')) {
    function wp_mkdir_p(string $target): bool
    {
        return is_dir($target) || mkdir($target, 0755, true);
    }
}

if (! function_exists('wp_parse_url')) {
    function wp_parse_url(string $url, int $component = -1): mixed
    {
        return parse_url($url, $component);
    }
}

if (! function_exists('esc_html')) {
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (! function_exists('esc_attr')) {
    function esc_attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

// Users and WP-Cron for the schedules (parity slice 4). Users come from $GLOBALS['wp_test_users'], capabilities from
// $GLOBALS['wp_test_user_caps'][id][cap]; events are recorded in $GLOBALS['wp_test_cron'].

if (! function_exists('get_userdata')) {
    function get_userdata(int $id): object|false
    {
        $user = $GLOBALS['wp_test_users'][$id] ?? null;
        return is_array($user) ? (object) $user : false;
    }
}

if (! function_exists('user_can')) {
    function user_can(mixed $user, string $cap): bool
    {
        $id = is_object($user) ? (int) ($user->ID ?? 0) : (int) $user;
        return true === ($GLOBALS['wp_test_user_caps'][$id][$cap] ?? false);
    }
}

if (! function_exists('wp_set_current_user')) {
    function wp_set_current_user(int $id): object
    {
        $GLOBALS['wp_test_current_user_id'] = $id;
        return (object) ['ID' => $id];
    }
}

if (! function_exists('get_current_user_id')) {
    function get_current_user_id(): int
    {
        return (int) ($GLOBALS['wp_test_current_user_id'] ?? 0);
    }
}

if (! function_exists('wp_schedule_single_event')) {
    /** @param array<int, mixed> $args */
    function wp_schedule_single_event(int $timestamp, string $hook, array $args = []): bool
    {
        $GLOBALS['wp_test_cron'][] = ['timestamp' => $timestamp, 'hook' => $hook, 'args' => $args];
        return true;
    }
}

if (! function_exists('spawn_cron')) {
    /** Records the call; core sends a non-blocking request to wp-cron.php. */
    function spawn_cron(int $gmt_time = 0): bool
    {
        $GLOBALS['wp_test_spawned_cron'] = ($GLOBALS['wp_test_spawned_cron'] ?? 0) + 1;
        return true;
    }
}

if (! function_exists('wp_schedule_event')) {
    /** @param array<int, mixed> $args */
    function wp_schedule_event(int $timestamp, string $recurrence, string $hook, array $args = []): bool
    {
        $GLOBALS['wp_test_cron'][] = ['timestamp' => $timestamp, 'hook' => $hook, 'args' => $args, 'recurrence' => $recurrence];
        return true;
    }
}

if (! function_exists('wp_next_scheduled')) {
    /** @param array<int, mixed> $args */
    function wp_next_scheduled(string $hook, array $args = []): int|false
    {
        foreach ($GLOBALS['wp_test_cron'] ?? [] as $event) {
            if ($hook === $event['hook'] && $args === $event['args']) {
                return (int) $event['timestamp'];
            }
        }
        return false;
    }
}

if (! function_exists('wp_unschedule_hook')) {
    function wp_unschedule_hook(string $hook): int
    {
        $before = count($GLOBALS['wp_test_cron'] ?? []);
        $GLOBALS['wp_test_cron'] = array_values(array_filter(
            $GLOBALS['wp_test_cron'] ?? [],
            static fn (array $event): bool => $hook !== $event['hook'],
        ));
        return $before - count($GLOBALS['wp_test_cron']);
    }
}

// Multisite (WordPress Task 32). `wp_test_multisite` turns it on; `wp_test_sites` lists the sites as
// ['id' => int, 'network_id' => int]; switching sets `wp_test_blog_id` and the stub wpdb's prefixes.
if (! function_exists('is_multisite')) {
    function is_multisite(): bool
    {
        return (bool) ($GLOBALS['wp_test_multisite'] ?? false);
    }
}

if (! function_exists('get_current_blog_id')) {
    function get_current_blog_id(): int
    {
        return (int) ($GLOBALS['wp_test_blog_id'] ?? 1);
    }
}

if (! function_exists('get_current_network_id')) {
    function get_current_network_id(): int
    {
        return (int) ($GLOBALS['wp_test_network_id'] ?? 1);
    }
}

if (! function_exists('flux_test_use_blog')) {
    function flux_test_use_blog(int $id): void
    {
        $GLOBALS['wp_test_blog_id'] = $id;
        if (isset($GLOBALS['wpdb']) && $GLOBALS['wpdb'] instanceof \wpdb) {
            $GLOBALS['wpdb']->prefix = $GLOBALS['wpdb']->get_blog_prefix($id);
            $GLOBALS['wpdb']->options = $GLOBALS['wpdb']->prefix . 'options';
        }
    }
}

if (! function_exists('switch_to_blog')) {
    function switch_to_blog(int $id): bool
    {
        $GLOBALS['wp_test_calls']['switch_to_blog'][] = $id;
        $GLOBALS['wp_test_blog_stack'][] = get_current_blog_id();
        flux_test_use_blog($id);
        return true;
    }
}

if (! function_exists('restore_current_blog')) {
    function restore_current_blog(): bool
    {
        $GLOBALS['wp_test_calls']['restore_current_blog'][] = get_current_blog_id();
        $stack = $GLOBALS['wp_test_blog_stack'] ?? [];
        if ([] === $stack) {
            return false;
        }
        flux_test_use_blog((int) array_pop($stack));
        $GLOBALS['wp_test_blog_stack'] = $stack;
        return true;
    }
}

if (! function_exists('get_sites')) {
    /**
     * @param  array<string, mixed> $args Supports `fields` => 'ids', `number`, `offset` and `network_id`.
     * @return list<int>
     */
    function get_sites(array $args = []): array
    {
        $GLOBALS['wp_test_calls']['get_sites'][] = $args;
        $sites = $GLOBALS['wp_test_sites'] ?? [];
        if (isset($args['network_id'])) {
            $sites = array_filter($sites, static fn (array $s): bool => (int) $s['network_id'] === (int) $args['network_id']);
        }
        $ids = array_map(static fn (array $s): int => (int) $s['id'], array_values($sites));
        sort($ids);
        return array_slice($ids, (int) ($args['offset'] ?? 0), (int) ($args['number'] ?? 100) ?: null);
    }
}

if (! function_exists('get_site')) {
    /** A site of `wp_test_sites`, as an object with `blog_id` and `network_id`, or null. */
    function get_site(int $id): ?object
    {
        foreach ($GLOBALS['wp_test_sites'] ?? [] as $site) {
            if ((int) $site['id'] === $id) {
                return (object) ['blog_id' => (string) $id, 'network_id' => (string) $site['network_id']];
            }
        }
        return null;
    }
}

if (! function_exists('get_site_option')) {
    function get_site_option(string $option, mixed $default = false): mixed
    {
        return $GLOBALS['wp_test_network_options'][get_current_network_id()][$option] ?? $default;
    }
}

if (! function_exists('update_site_option')) {
    function update_site_option(string $option, mixed $value): bool
    {
        $GLOBALS['wp_test_calls']['update_site_option'][] = [$option, $value];
        $GLOBALS['wp_test_network_options'][get_current_network_id()][$option] = $value;
        return true;
    }
}

if (! function_exists('delete_site_option')) {
    function delete_site_option(string $option): bool
    {
        $GLOBALS['wp_test_calls']['delete_site_option'][] = $option;
        unset($GLOBALS['wp_test_network_options'][get_current_network_id()][$option]);
        return true;
    }
}

if (! function_exists('wp_raise_memory_limit')) {
    function wp_raise_memory_limit(string $context = 'admin'): string|false
    {
        $GLOBALS['wp_test_calls']['wp_raise_memory_limit'][] = $context;
        return false;
    }
}

if (! function_exists('wp_cache_supports')) {
    function wp_cache_supports(string $feature): bool
    {
        return 'flush_runtime' === $feature;
    }
}

if (! function_exists('wp_die')) {
    /**
     * Records the call and throws, as the request would end there.
     *
     * @param array<string, mixed> $args
     */
    function wp_die(string $message = '', string $title = '', array $args = []): never
    {
        $GLOBALS['wp_test_calls']['wp_die'][] = compact('message', 'title', 'args');
        throw new \RuntimeException('wp_die: ' . $message);
    }
}

if (! function_exists('get_network_option')) {
    function get_network_option(?int $networkId, string $option, mixed $default = false): mixed
    {
        return $GLOBALS['wp_test_network_options'][(int) $networkId][$option] ?? $default;
    }
}

if (! function_exists('delete_metadata')) {
    function delete_metadata(string $type, int $objectId, string $key, mixed $value = '', bool $all = false): bool
    {
        $GLOBALS['wp_test_calls']['delete_metadata'][] = compact('type', 'objectId', 'key', 'value', 'all');
        return true;
    }
}

if (! function_exists('wp_cache_delete')) {
    function wp_cache_delete(int|string $key, string $group = ''): bool
    {
        $GLOBALS['wp_test_calls']['wp_cache_delete'][] = [$key, $group];
        return true;
    }
}

if (! function_exists('rest_validate_value_from_schema')) {
    /**
     * Accepts everything, or what `$GLOBALS['wp_test_rest_validate']` answers: the unit suite has no schema
     * validator, and the real-WordPress suite checks the agent tools' schemas (parity slice 14).
     *
     * @param array<string, mixed> $args
     */
    function rest_validate_value_from_schema(mixed $value, array $args, string $param = ''): mixed
    {
        $GLOBALS['wp_test_calls']['rest_validate_value_from_schema'][] = compact('value', 'args', 'param');
        $answer = $GLOBALS['wp_test_rest_validate'] ?? true;

        return is_callable($answer) ? $answer($value, $args, $param) : $answer;
    }
}

if (! function_exists('wp_check_invalid_utf8')) {
    function wp_check_invalid_utf8(string $text, bool $strip = false): string
    {
        if (1 === preg_match('//u', $text)) {
            return $text;
        }

        return $strip ? (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8') : '';
    }
}

// WordPress 7.0's AI Client (`CoreAi`): AI is supported unless a test filters `wp_supports_ai`, and a prompt is the
// test's `FakePromptBuilder` (`$GLOBALS['wp_test_ai_prompt']`), one that no provider supports when a test sets none.
if (! function_exists('wp_supports_ai')) {
    function wp_supports_ai(): bool
    {
        return (bool) apply_filters('wp_supports_ai', true);
    }
}

if (! function_exists('wp_ai_client_prompt')) {
    function wp_ai_client_prompt(mixed $prompt = null): object
    {
        $builder = $GLOBALS['wp_test_ai_prompt'] ?? new \FluxImporter\Tests\Support\FakePromptBuilder(false);
        $builder->prompts[] = $prompt;
        // WordPress reads the default timeout as it makes the builder.
        $builder->timeout = (float) apply_filters('wp_ai_client_default_request_timeout', 30.0);

        return $builder;
    }
}

if (! function_exists('admin_url')) {
    function admin_url(string $path = '', string $scheme = 'admin'): string
    {
        return 'https://example.test/wp-admin/' . ltrim($path, '/');
    }
}

if (! function_exists('maybe_unserialize')) {
    /** An options row's value as the options API reads it: unserialised when it was serialised. */
    function maybe_unserialize(mixed $data): mixed
    {
        if (! is_string($data)) {
            return $data;
        }
        $trimmed = trim($data);
        if ('N;' === $trimmed || 1 === preg_match('/^[aObisd]:/', $trimmed)) {
            $value = @unserialize($trimmed, ['allowed_classes' => false]); // phpcs:ignore
            return false === $value && 'b:0;' !== $trimmed ? $data : $value;
        }

        return $data;
    }
}
