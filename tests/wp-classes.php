<?php

declare(strict_types=1);

if (! class_exists('WP_Error')) {
    class WP_Error
    {
        public array $errors = [];
        public array $error_data = [];

        public function __construct(string $code = '', string $message = '', mixed $data = null)
        {
            if ('' !== $code) {
                $this->errors[$code][] = $message;
                if (null !== $data) {
                    $this->error_data[$code] = $data;
                }
            }
        }

        public function get_error_code(): string
        {
            return array_key_first($this->errors) ?? '';
        }

        public function get_error_message(): string
        {
            $code = $this->get_error_code();
            return $code ? ($this->errors[$code][0] ?? '') : '';
        }

        public function get_error_data(string $code = ''): mixed
        {
            if ('' === $code) {
                $code = $this->get_error_code();
            }
            return $this->error_data[$code] ?? null;
        }
    }
}

if (! class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public mixed $data;
        public int $status;
        public array $headers;

        public function __construct(mixed $data = null, int $status = 200, array $headers = [])
        {
            $this->data = $data;
            $this->status = $status;
            $this->headers = $headers;
        }

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }

        /** @return array<string, string> */
        public function get_headers(): array
        {
            return $this->headers;
        }

        public function header(string $key, string $value): void
        {
            $this->headers[$key] = $value;
        }
    }
}

if (! class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        private array $params = [];

        public function __construct(string $method = 'GET', string $route = '')
        {
        }

        public function set_param(string $key, mixed $value): void
        {
            $this->params[$key] = $value;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }

        public function get_params(): array
        {
            return $this->params;
        }

        /**
         * The stub keeps one parameter bag, so the JSON body is whatever set_param() stored.
         * WordPress answers null when the body is empty or is not JSON, and a request with
         * no parameters set is the stub's stand-in for that.
         *
         * @return array<string, mixed>|null
         */
        public function get_json_params(): ?array
        {
            return [] === $this->params ? null : $this->params;
        }

        /**
         * @return array<string, array{name:string,tmp_name:string,error:int,size:int,type:string}>
         */
        public function get_file_params(): array
        {
            return $GLOBALS['wp_test_files'] ?? [];
        }

        /** @var array<string, list<string>> Header values by canonical name, as core keeps them. */
        private array $headers = [];

        /** @var array<string, mixed> */
        private array $urlParams = [];

        /** @var array<string, mixed> */
        private array $queryParams = [];

        private ?string $body = null;

        /**
         * Core's `canonicalize_header_name()`: lower case, dashes as underscores.
         */
        private static function headerKey(string $name): string
        {
            return str_replace('-', '_', strtolower($name));
        }

        public function set_header(string $name, string $value): void
        {
            $this->headers[self::headerKey($name)] = [$value];
        }

        public function add_header(string $name, string $value): void
        {
            $this->headers[self::headerKey($name)][] = $value;
        }

        /**
         * As core: the values joined by a comma; null when the header is absent.
         */
        public function get_header(string $name): ?string
        {
            $values = $this->headers[self::headerKey($name)] ?? null;

            return null === $values ? null : implode(',', $values);
        }

        /** @param array<string, mixed> $params */
        public function set_url_params(array $params): void
        {
            $this->urlParams = $params;
        }

        /** @return array<string, mixed> */
        public function get_url_params(): array
        {
            return $this->urlParams;
        }

        /** @param array<string, mixed> $params */
        public function set_query_params(array $params): void
        {
            $this->queryParams = $params;
        }

        /** @return array<string, mixed> */
        public function get_query_params(): array
        {
            return $this->queryParams;
        }

        public function set_body(string $body): void
        {
            $this->body = $body;
        }

        public function get_body(): ?string
        {
            return $this->body;
        }
    }
}

if (! defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

if (! class_exists('wpdb')) {
    /**
     * Minimal in-memory wpdb stub. Supports boring SQL only: INSERT, UPDATE, DELETE
     * via direct method calls, plus SELECT-single-column-equality via regex in
     * get_row/get_results/get_var. No JOINs, aggregates, ORDER BY, LIMIT, or charset.
     */
    class wpdb
    {
        public string $prefix = 'wp_';
        public string $base_prefix = 'wp_';
        public string $options = 'wp_options';
        public string $blogs = 'wp_blogs';

        /** @var (\Closure(string, array<string, mixed>): void)|null Runs before each update; a test may throw. */
        public ?\Closure $onUpdate = null;
        public int $insert_id = 0;
        public string $last_error = '';

        /** @var array<string, list<array<string, mixed>>> */
        private array $tables = [];

        /** @var array<string, int> */
        private array $autoIncrement = [];

        public function get_charset_collate(): string
        {
            return '';
        }

        /** Site 1's prefix is `wp_`, any other site's `wp_<id>_`, as in a multisite install. */
        public function get_blog_prefix(?int $blogId = null): string
        {
            $id = $blogId ?? (int) ($GLOBALS['wp_test_blog_id'] ?? 1);

            return 1 === $id ? 'wp_' : 'wp_' . $id . '_';
        }

        /**
         * Records the SQL and claims success: one row for a statement that writes rows, as wpdb counts them, and true
         * for any other. The stub parses nothing here, so a caller asserts on what was asked for rather than on any
         * effect it had.
         */
        public function query(string $query): bool|int
        {
            $GLOBALS['wp_test_calls']['wpdb_query'][] = $query;
            return 1 === preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $query) ? 1 : true;
        }

        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%\\');
        }

        public function prepare(string $query, mixed ...$args): string
        {
            if ([] !== $args && is_array($args[0])) {
                $args = $args[0];
            }
            $i = 0;
            return (string) preg_replace_callback(
                '/%[sdf]/',
                static function (array $m) use (&$i, $args): string {
                    $val = $args[$i++] ?? '';
                    return match ($m[0]) {
                        '%s'    => "'" . addslashes((string) $val) . "'",
                        '%d'    => (string) (int) $val,
                        '%f'    => (string) (float) $val,
                        default => (string) $val,
                    };
                },
                $query
            );
        }

        /**
         * @param array<string, mixed> $data
         * @param list<string>|null    $format
         */
        public function insert(string $table, array $data, ?array $format = null): int
        {
            if (! isset($this->tables[$table])) {
                $this->tables[$table] = [];
                $this->autoIncrement[$table] = 0;
            }
            if (! isset($data['id'])) {
                $data['id'] = ++$this->autoIncrement[$table];
            } elseif (is_int($data['id']) && $data['id'] > $this->autoIncrement[$table]) {
                $this->autoIncrement[$table] = $data['id'];
            }
            $this->tables[$table][] = $data;
            $this->insert_id = is_int($data['id']) ? $data['id'] : 0;
            return 1;
        }

        /**
         * @param array<string, mixed> $data
         * @param array<string, mixed> $where
         */
        public function update(string $table, array $data, array $where, mixed $format = null, mixed $whereFormat = null): int
        {
            if (null !== $this->onUpdate) {
                ($this->onUpdate)($table, $data);
            }
            $affected = 0;
            foreach ($this->tables[$table] ?? [] as $i => $row) {
                if ($this->matches($row, $where)) {
                    $this->tables[$table][$i] = array_merge($row, $data);
                    $affected++;
                }
            }
            return $affected;
        }

        /**
         * @param array<string, mixed> $where
         */
        public function delete(string $table, array $where, mixed $whereFormat = null): int
        {
            $before = count($this->tables[$table] ?? []);
            $this->tables[$table] = array_values(array_filter(
                $this->tables[$table] ?? [],
                fn (array $row): bool => ! $this->matches($row, $where)
            ));
            return $before - count($this->tables[$table]);
        }

        /**
         * @return array<string, mixed>|null
         */
        public function get_row(string $query, string $output = ARRAY_A): ?array
        {
            $rows = $this->runSelect($query);
            return $rows[0] ?? null;
        }

        /**
         * @return list<array<string, mixed>>
         */
        public function get_results(string $query, string $output = ARRAY_A): array
        {
            return $this->runSelect($query);
        }

        /**
         * The sites of `wp_test_sites` for `SELECT blog_id FROM wp_blogs WHERE blog_id > N ... LIMIT M`, as a network
         * walk asks; nothing for anything else (`SHOW TABLES` finds no table).
         *
         * @return list<string>
         */
        public function get_col(string $query): array
        {
            $GLOBALS['wp_test_calls']['wpdb_get_col'][] = $query;
            if (1 !== preg_match('/FROM wp_blogs WHERE blog_id > (\d+) .*LIMIT (\d+)/', $query, $m)) {
                return [];
            }
            $ids = array_map(static fn (array $s): int => (int) $s['id'], $GLOBALS['wp_test_sites'] ?? []);
            sort($ids);
            $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > (int) $m[1]));

            return array_map('strval', array_slice($ids, 0, (int) $m[2]));
        }

        public function get_var(string $query): mixed
        {
            $rows = $this->runSelect($query, firstColumnOnly: true);
            if ([] === $rows) {
                return null;
            }
            $row = $rows[0];
            return array_values($row)[0] ?? null;
        }

        /**
         * Parses `SELECT ... FROM {table} [WHERE {col} = '{val}' | WHERE {col} = {int}]`.
         *
         * @return list<array<string, mixed>>
         */
        private function runSelect(string $query, bool $firstColumnOnly = false): array
        {
            if (! preg_match('/FROM\s+([a-zA-Z0-9_]+)/i', $query, $m)) {
                return [];
            }
            $table = $m[1];
            $rows = $this->tables[$table] ?? [];

            if (preg_match("/WHERE\s+([a-zA-Z0-9_]+)\s*=\s*'([^']*)'/i", $query, $w)) {
                [$col, $val] = [$w[1], $w[2]];
                $rows = array_values(array_filter($rows, static fn (array $r): bool => (string) ($r[$col] ?? '') === $val));
            } elseif (preg_match('/WHERE\s+([a-zA-Z0-9_]+)\s*=\s*(\d+)/i', $query, $w)) {
                [$col, $val] = [$w[1], (int) $w[2]];
                $rows = array_values(array_filter($rows, static fn (array $r): bool => (int) ($r[$col] ?? 0) === $val));
            }

            return $rows;
        }

        /**
         * @param array<string, mixed> $row
         * @param array<string, mixed> $where
         */
        private function matches(array $row, array $where): bool
        {
            foreach ($where as $col => $val) {
                if (! array_key_exists($col, $row) || (string) $row[$col] !== (string) $val) {
                    return false;
                }
            }
            return true;
        }
    }
}

if (! class_exists('WP_Query')) {
    /**
     * Minimal WP_Query stub. Supports:
     *   - post_type (string)
     *   - post_status (string|'any'|list<string>|'NOT IN' compare)
     *   - posts_per_page (int; -1 means all)
     *   - meta_query: list of {key, value, compare?='='} with implicit AND
     * Returns matching post IDs in $this->posts (as int IDs) and exposes
     * found_posts. Does NOT honor pagination, ordering, or other args.
     */
    class WP_Query
    {
        /** @var list<int> */
        public array $posts = [];
        public int $found_posts = 0;

        /**
         * @param array<string, mixed> $args
         */
        public function __construct(array $args = [])
        {
            $postType = $args['post_type'] ?? 'post';
            $status   = $args['post_status'] ?? 'publish';
            $metaQuery = $args['meta_query'] ?? [];
            $perPage = (int) ($args['posts_per_page'] ?? 10);

            $matches = [];
            foreach ($GLOBALS['wp_test_posts'] ?? [] as $id => $post) {
                if (is_string($postType) && 'any' !== $postType && ($post['post_type'] ?? '') !== $postType) {
                    continue;
                }
                if (! $this->statusMatches($post['post_status'] ?? '', $status)) {
                    continue;
                }
                if (is_array($metaQuery) && ! $this->metaMatches((int) $id, $metaQuery)) {
                    continue;
                }
                $matches[] = (int) $id;
            }
            $this->found_posts = count($matches);
            $this->posts = $perPage < 0 ? $matches : array_slice($matches, 0, $perPage);
        }

        private function statusMatches(string $current, mixed $expected): bool
        {
            if ('any' === $expected) {
                return ! in_array($current, ['trash', 'auto-draft'], true);
            }
            if (is_array($expected)) {
                if (isset($expected['compare']) && 'NOT IN' === $expected['compare']) {
                    /** @var list<string> $list */
                    $list = $expected['value'] ?? [];
                    return ! in_array($current, $list, true);
                }
                return in_array($current, array_values($expected), true);
            }
            return (string) $expected === $current;
        }

        /**
         * @param array<int|string, mixed> $metaQuery
         */
        private function metaMatches(int $postId, array $metaQuery): bool
        {
            $bag = $GLOBALS['wp_test_postmeta'][$postId] ?? [];
            foreach ($metaQuery as $key => $clause) {
                if ('relation' === $key) {
                    continue;
                }
                if (! is_array($clause) || ! isset($clause['key'])) {
                    continue;
                }
                $compare = (string) ($clause['compare'] ?? '=');
                $expected = $clause['value'] ?? null;
                $actual = $bag[$clause['key']] ?? null;
                if ('=' === $compare) {
                    if ((string) $actual !== (string) $expected) {
                        return false;
                    }
                    continue;
                }
                if ('EXISTS' === $compare) {
                    if (! array_key_exists($clause['key'], $bag)) {
                        return false;
                    }
                    continue;
                }
                return false;
            }
            return true;
        }
    }
}

if (! class_exists('WP_User_Query')) {
    final class WP_User_Query
    {
        /** @var list<int> */
        public array $results = [];

        /** @var array<string, mixed> */
        private array $args;

        /**
         * @param array<string, mixed> $args
         */
        public function __construct(array $args = [])
        {
            $this->args = $args;
            $this->results = $this->run();
        }

        /** @return list<int> */
        public function get_results(): array
        {
            return $this->results;
        }

        /** @return list<int> */
        private function run(): array
        {
            $metaQuery = is_array($this->args['meta_query'] ?? null) ? $this->args['meta_query'] : [];
            $relation  = strtoupper((string) ($metaQuery['relation'] ?? 'AND'));
            unset($metaQuery['relation']);

            $matchingIds = [];
            foreach ($GLOBALS['wp_test_users'] as $user) {
                $id = (int) ($user['ID'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                if ([] === $metaQuery) {
                    $matchingIds[] = $id;
                    continue;
                }
                $perClauseResults = [];
                foreach ($metaQuery as $clause) {
                    $key = (string) ($clause['key'] ?? '');
                    $value = $clause['value'] ?? null;
                    $compare = (string) ($clause['compare'] ?? '=');
                    $stored = $GLOBALS['wp_test_usermeta'][$id][$key] ?? null;
                    $perClauseResults[] = '=' === $compare ? ($stored === $value) : ($stored !== $value);
                }
                $passes = 'OR' === $relation
                    ? in_array(true, $perClauseResults, true)
                    : ! in_array(false, $perClauseResults, true);
                if ($passes) {
                    $matchingIds[] = $id;
                }
            }
            $limit = (int) ($this->args['number'] ?? 0);
            return $limit > 0 ? array_slice($matchingIds, 0, $limit) : $matchingIds;
        }
    }
}

if (! class_exists('WP_Term_Query')) {
    final class WP_Term_Query
    {
        /** @var list<int> */
        public array $terms = [];

        /** @var array<string, mixed> */
        private array $args;

        /**
         * @param array<string, mixed> $args
         */
        public function __construct(array $args = [])
        {
            $this->args = $args;
            $this->terms = $this->run();
        }

        /** @return list<int> */
        public function get_terms(): array
        {
            return $this->terms;
        }

        /** @return list<int> */
        private function run(): array
        {
            $taxonomy = (string) ($this->args['taxonomy'] ?? '');
            $metaQuery = is_array($this->args['meta_query'] ?? null) ? $this->args['meta_query'] : [];
            $relation  = strtoupper((string) ($metaQuery['relation'] ?? 'AND'));
            unset($metaQuery['relation']);

            $matchingIds = [];
            foreach ($GLOBALS['wp_test_term_store'] as $term) {
                $id = (int) ($term['term_id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                if ('' !== $taxonomy && ($term['taxonomy'] ?? '') !== $taxonomy) {
                    continue;
                }
                if ([] === $metaQuery) {
                    $matchingIds[] = $id;
                    continue;
                }
                $perClauseResults = [];
                foreach ($metaQuery as $clause) {
                    $key = (string) ($clause['key'] ?? '');
                    $value = $clause['value'] ?? null;
                    $compare = (string) ($clause['compare'] ?? '=');
                    $stored = $GLOBALS['wp_test_termmeta'][$id][$key] ?? null;
                    $perClauseResults[] = '=' === $compare ? ($stored === $value) : ($stored !== $value);
                }
                $passes = 'OR' === $relation
                    ? in_array(true, $perClauseResults, true)
                    : ! in_array(false, $perClauseResults, true);
                if ($passes) {
                    $matchingIds[] = $id;
                }
            }
            $limit = (int) ($this->args['number'] ?? 0);
            return $limit > 0 ? array_slice($matchingIds, 0, $limit) : $matchingIds;
        }
    }
}

if (! class_exists('WP_Site')) {
    /**
     * Minimal WP_Site stub: the ids a multisite hook hands over.
     */
    final class WP_Site
    {
        public string $blog_id;

        public string $site_id;

        public int $network_id;

        public function __construct(int $id, int $network = 1)
        {
            $this->blog_id = (string) $id;
            $this->site_id = (string) $network;
            $this->network_id = $network;
        }
    }
}
