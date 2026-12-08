<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\RecordRepository;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Plugin;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

/**
 * What the jobs tests share: templates, uploaded files, the routes, a dry run driven to its end and its real run.
 */
trait JobFixtures
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function removeTempFiles(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function postsTemplate(): array
    {
        return [
            'version' => 1,
            'source'  => ['format' => 'csv'],
            'target'  => ['entity' => 'post', 'postType' => 'post'],
            'key'     => ['from' => 'sku'],
            'fields'  => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'meta:price' => ['type' => 'number', 'from' => 'price'],
            ],
        ];
    }

    /**
     * @param array<string, mixed>|null $template
     */
    private function saveTemplate(string $name, ?array $template = null): string
    {
        $row = Plugin::getInstance()->container()->get(TemplateRepository::class)
            ->create($name, '', $template ?? self::postsTemplate());
        self::assertIsArray($row);

        return (string) $row['id'];
    }

    private function tempFile(string $bytes, string $prefix = 'flux-job-'): string
    {
        $path = (string) tempnam(get_temp_dir(), $prefix);
        file_put_contents($path, $bytes);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function upload(string $bytes, string $name = 'records.csv'): int
    {
        $path = $this->tempFile($bytes);

        return (int) Plugin::getInstance()->container()->get(FileRepository::class)->create([
            'name'     => $name,
            'filename' => basename($path),
            'path'     => $path,
            'type'     => 'text/csv',
            'size'     => strlen($bytes),
        ]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $method, string $route, array $body = []): WP_REST_Response
    {
        $query = [];
        if (str_contains($route, '?')) {
            [$route, $search] = explode('?', $route, 2);
            parse_str($search, $query);
        }
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $route);
        $request->set_query_params($query);
        if ([] !== $body) {
            $request->set_header('Content-Type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_ensure_response(rest_do_request($request));
    }

    /**
     * Runs a job's steps over REST until it has no more, and returns it.
     *
     * @return array<string, mixed>
     */
    private function drive(int $id): array
    {
        for ($i = 0; $i < 100; ++$i) {
            $ran = $this->call('POST', '/jobs/' . $id . '/run');
            self::assertSame(200, $ran->get_status(), (string) wp_json_encode($ran->get_data()));
            if (! $ran->get_data()['more']) {
                return $ran->get_data();
            }
        }
        self::fail('The job never ended');
    }

    /**
     * Pins the job's record rows a second after the last run pinned in this test class, today: for a test whose runs
     * follow each other and that reads which wrote an entity last (`updated_at` has whole seconds, so two runs in one
     * second, or a clock that steps back, would make it flaky).
     */
    private static function pinRun(int $jobId): void
    {
        static $runs = 0;
        global $wpdb;
        $today = (int) strtotime(gmdate('Y-m-d') . ' 00:00:00 UTC');
        $at = gmdate('Y-m-d H:i:s', max($today, time() - 3600) + ++$runs);
        $wpdb->update($wpdb->prefix . 'fluximporter_records', ['updated_at' => $at], ['job_id' => $jobId]);
    }

    /**
     * A dry run over REST, run to its end.
     *
     * @param  array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function dryRun(string $templateId, int $fileId, array $extra = []): array
    {
        $created = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => $fileId, 'dryRun' => true] + $extra);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));

        return $this->drive((int) $created->get_data()['id']);
    }

    /**
     * The import as the admin makes it: a dry run, then its real run, each run to its end.
     *
     * @param  array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function import(string $templateId, int $fileId, array $extra = []): array
    {
        $dry = $this->dryRun($templateId, $fileId, $extra);
        self::assertSame('completed', $dry['status'], (string) wp_json_encode($dry));
        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        self::assertSame(201, $started->get_status(), (string) wp_json_encode($started->get_data()));

        return $this->drive((int) $started->get_data()['id']);
    }

    /**
     * @return list<RecordRow>
     */
    private static function rows(int $jobId): array
    {
        return Plugin::getInstance()->container()->get(RecordRepository::class)->page($jobId, -1, 1000);
    }

    private static function runner(): JobRunner
    {
        return Plugin::getInstance()->container()->get(JobRunner::class);
    }

    private static function jobRows(): JobRepository
    {
        return Plugin::getInstance()->container()->get(JobRepository::class);
    }

    private static function postFor(string $key): WP_Post
    {
        $posts = self::postsFor($key);
        self::assertCount(1, $posts, 'one post has the key ' . $key);

        return $posts[0];
    }

    /**
     * @return list<WP_Post>
     */
    private static function postsFor(string $key): array
    {
        $posts = get_posts([
            'post_type'        => 'any',
            'post_status'      => 'any',
            'meta_key'         => '_flux_importer_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'       => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
            'suppress_filters' => true,
        ]);

        return array_values(array_filter($posts, static fn (mixed $p): bool => $p instanceof WP_Post));
    }

    /**
     * Ends the test's transaction so other processes see what it writes, and registers the undoing of all it commits:
     * the posts whose keys start with `$prefix`, the templates named `$prefix`, their jobs and rows, and the uploads of
     * the test's temporary files.
     *
     * @return callable(): void
     */
    private function commitForChildren(string $prefix): callable
    {
        global $wpdb;
        $wpdb->query('COMMIT');
        $wpdb->query('SET autocommit = 1');

        return function () use ($prefix): void {
            global $wpdb;
            foreach ($this->tempFiles as $file) {
                $wpdb->delete($wpdb->prefix . 'fluximporter_files', ['path' => $file]);
            }
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s",
                '_flux_importer_key',
                $wpdb->esc_like($prefix) . '%',
            ));
            foreach ($ids as $post) {
                wp_delete_post((int) $post, true);
            }
            require_once ABSPATH . 'wp-admin/includes/user.php';
            $users = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE %s",
                $wpdb->esc_like($prefix) . '%',
            ));
            foreach ($users as $user) {
                wp_delete_user((int) $user);
            }
            $terms = $wpdb->get_results($wpdb->prepare(
                "SELECT t.term_id, tt.taxonomy FROM {$wpdb->terms} t"
                . " JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id WHERE t.name LIKE %s",
                $wpdb->esc_like($prefix) . '%',
            ));
            foreach ($terms as $term) {
                wp_delete_term((int) $term->term_id, (string) $term->taxonomy);
            }
            $templates = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}fluximporter_templates WHERE name = %s",
                $prefix,
            ));
            foreach ($templates as $template) {
                $jobs = $wpdb->get_col($wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}fluximporter_jobs WHERE template_id = %s",
                    $template,
                ));
                foreach ($jobs as $job) {
                    $row = self::jobRows()->find((int) $job);
                    if (is_string($row['stagedId'] ?? null) && true === $row['converted']) {
                        \FluxImporter\Sources\StagedFiles::forSite()->delete($row['stagedId']);
                    }
                    $wpdb->delete($wpdb->prefix . 'fluximporter_records', ['job_id' => (int) $job]);
                    $wpdb->delete($wpdb->prefix . 'fluximporter_journal', ['job_id' => (int) $job]);
                    $wpdb->delete($wpdb->prefix . 'fluximporter_jobs', ['id' => (int) $job]);
                }
                $wpdb->delete($wpdb->prefix . 'fluximporter_templates', ['id' => $template]);
            }
            $wpdb->query('START TRANSACTION');
        };
    }

    /**
     * A real job of a new committed template (`postsTemplate()` by default) over `$count` CSV records keyed and named
     * `<prefix>-1`...; returns its id.
     *
     * @param array<string, mixed>|null $template
     */
    private function committedJob(string $prefix, int $count, ?array $template = null): int
    {
        $csv = "sku,name,price\n";
        for ($i = 1; $i <= $count; ++$i) {
            $csv .= sprintf("%s-%d,%s %d,%d\n", $prefix, $i, $prefix, $i, $i);
        }

        return self::runner()->create(
            $this->saveTemplate($prefix, $template),
            new \FluxImporter\Jobs\JobSource(\FluxImporter\Jobs\JobSource::FILE, $this->tempFile($csv)),
            ['origin' => 'cli'],
        );
    }

    private static function wpLoad(): string
    {
        return getenv('FLUX_IMPORTER_WP_LOAD') ?: '/var/www/html/wp-load.php';
    }

    /**
     * Runs PHP code in a fresh process with WordPress loaded (after `$before`, run before WordPress loads), and
     * returns what it printed.
     */
    private static function child(string $code, string $before = ''): string
    {
        // The suite's host: on a multisite install, the network's, without which WordPress can't pick the site.
        $script = sprintf(
            '%s $_SERVER["HTTP_HOST"] = %s; require %s; %s',
            $before,
            var_export($_SERVER['HTTP_HOST'] ?? 'localhost', true),
            var_export(self::wpLoad(), true),
            $code,
        );
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $out . $err;
    }
}
