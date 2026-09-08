<?php

declare(strict_types=1);

// Test harness bucket for recording calls.
$GLOBALS['wp_test_calls'] = [];
$GLOBALS['wp_test_options'] = [];
$GLOBALS['wp_test_filters'] = [];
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

if (! function_exists('add_action')) {
    function add_action(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool {
        $GLOBALS['wp_test_calls']['add_action'][] = compact('hook', 'callback', 'priority', 'accepted_args');
        return true;
    }
}

if (! function_exists('add_filter')) {
    function add_filter(string $hook, callable $callback, int $priority = 10, int $accepted_args = 1): bool {
        $GLOBALS['wp_test_calls']['add_filter'][] = compact('hook', 'callback', 'priority', 'accepted_args');
        $GLOBALS['wp_test_filters'][$hook] = $callback;
        return true;
    }
}

if (! function_exists('remove_filter')) {
    function remove_filter(string $hook, callable $callback, int $priority = 10): bool {
        if (($GLOBALS['wp_test_filters'][$hook] ?? null) === $callback) {
            unset($GLOBALS['wp_test_filters'][$hook]);
            return true;
        }
        return false;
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

if (! function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field(string $str): string {
        return trim(strip_tags($str));
    }
}

if (! function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $text, bool $remove_breaks = false): string {
        return $remove_breaks ? preg_replace('/\s+/', ' ', strip_tags($text)) : strip_tags($text);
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
        $id = ++$GLOBALS['wp_test_post_id_seq'];
        $GLOBALS['wp_test_posts'][$id] = array_merge(
            ['ID' => $id, 'post_status' => 'publish', 'post_type' => 'post'],
            $postarr,
            ['ID' => $id]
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
                $list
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
        $login = (string) ($userdata['user_login'] ?? '');
        if ('' === $login) {
            return new WP_Error('empty_user_login', 'Cannot create a user with an empty login name.');
        }
        $email = (string) ($userdata['user_email'] ?? '');
        $pass  = (string) ($userdata['user_pass'] ?? '');
        if ('' === $email && '' === $pass) {
            return new WP_Error('user_email_or_pass_required', 'A user requires either an email or password.');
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
        $id = ++$GLOBALS['wp_test_term_id_seq'];
        $GLOBALS['wp_test_term_store'][$id] = array_merge(
            [
                'term_id'     => $id,
                'name'        => $name,
                'taxonomy'    => $taxonomy,
                'slug'        => $args['slug'] ?? sanitize_title_for_query($name),
                'description' => (string) ($args['description'] ?? ''),
                'parent'      => (int) ($args['parent'] ?? 0),
            ],
            $args,
            ['term_id' => $id, 'name' => $name, 'taxonomy' => $taxonomy],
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
        string $src,
        array $deps = [],
        string|bool|null $ver = false,
        string $media = 'all'
    ): bool {
        $GLOBALS['wp_test_calls']['wp_register_style'][] = compact('handle', 'src', 'deps', 'ver', 'media');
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

if (! defined('ABSPATH')) {
    define('ABSPATH', '/tmp/wp/');
}

if (! defined('WPINC')) {
    define('WPINC', 'wp-includes');
}
