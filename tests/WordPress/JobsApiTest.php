<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use FluxImporter\Api\Endpoints\TemplatesEndpoint;
use FluxImporter\Cli\ImportCommand;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\JobException;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Plugin;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\SiteInterface;
use FluxImporter\Template\TemplateFiles;
use FluxImporter\Template\TemplateValidator;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/templates` and `flux-importer/v1/jobs` (spec S16), and what the job runner refuses, counts and
 * resumes.
 */
final class JobsApiTest extends TestCase
{
    private const CSV = "sku,name,price\nA1,Lamp,12\nA2,Clock,abc\nA3,Board,3\n";

    private string $csv = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->csv = (string) tempnam(get_temp_dir(), 'jobs-');
        file_put_contents($this->csv, self::CSV);
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        if (is_file($this->csv)) {
            unlink($this->csv);
        }
        parent::tearDown();
    }

    public function test_templates_routes_list_get_and_create(): void
    {
        $bad = $this->call('POST', '/templates', ['name' => ' padded', 'template' => self::template()]);
        self::assertSame(400, $bad->get_status());
        self::assertSame('invalid_name', $bad->get_data()['code']);

        $invalid = $this->call('POST', '/templates', ['name' => 'Products', 'template' => ['version' => 1]]);
        self::assertSame(400, $invalid->get_status());
        self::assertSame('invalid_template', $invalid->get_data()['code']);
        self::assertNotSame([], $invalid->get_data()['data']['problems']);

        $created = $this->call('POST', '/templates', [
            'name'        => 'Products',
            'description' => 'From the shop',
            'template'    => self::template(),
        ]);
        self::assertSame(201, $created->get_status());
        $id = $created->get_data()['template']['id'];
        self::assertSame(1, $created->get_data()['template']['revision']);
        self::assertSame(['problems' => [], 'warnings' => []], $created->get_data()['check']);

        $taken = $this->call('POST', '/templates', ['name' => 'Products', 'template' => self::template()]);
        self::assertSame(409, $taken->get_status());
        self::assertSame('name_taken', $taken->get_data()['code']);

        $list = $this->call('GET', '/templates')->get_data();
        self::assertFalse($list['hasMore']);
        self::assertSame(count($list['items']), $list['total']);
        $mine = array_values(array_filter($list['items'], static fn (array $t): bool => $id === $t['id']));
        self::assertCount(1, $mine);
        self::assertSame('csv', $mine[0]['format']);
        self::assertSame(['entity' => 'post', 'postType' => 'post'], $mine[0]['target']);
        self::assertArrayNotHasKey('template', $mine[0]);

        $one = $this->call('GET', '/templates/' . $id);
        self::assertSame('From the shop', $one->get_data()['description']);
        self::assertSame('price', $one->get_data()['template']['fields']['meta:price']['from']);
        self::assertSame(404, $this->call('GET', '/templates/nope')->get_status());
    }

    public function test_a_template_over_262144_bytes_of_json_is_refused(): void
    {
        $big = self::big();
        $refused = $this->call('POST', '/templates', ['name' => 'Big', 'template' => $big]);
        self::assertSame(413, $refused->get_status());
        self::assertSame('template_too_large', $refused->get_data()['code']);
        self::assertMatchesRegularExpression(
            '/^The template is [0-9]+ bytes of JSON; at most 262144 are allowed$/',
            $refused->get_data()['message'],
        );

        // The CLI refuses a template file the same way, before saving anything.
        $file = (string) tempnam(get_temp_dir(), 'big-');
        file_put_contents($file, (string) wp_json_encode($big));
        try {
            Plugin::getInstance()->container()->get(ImportCommand::class)->run(['template' => $file, 'file' => $this->csv]);
            self::fail('The CLI saved a template over the limit');
        } catch (JobException $e) {
            self::assertSame('template_too_large', $e->errorCode);
        } finally {
            unlink($file);
        }
        self::assertNull(Plugin::getInstance()->container()->get(TemplateRepository::class)->findByName('Big'));
    }

    public function test_the_cli_never_overwrites_a_saved_template_of_the_same_name(): void
    {
        $repository = Plugin::getInstance()->container()->get(TemplateRepository::class);
        $theirs = $repository->create('posts', 'Saved by hand', self::template());
        self::assertIsArray($theirs);
        $dir = get_temp_dir() . 'flux-cli-' . wp_generate_password(8, false);
        wp_mkdir_p($dir);
        $file = $dir . '/posts.json';
        $mine = self::template();
        $mine['fields']['post_excerpt'] = ['type' => 'text', 'from' => 'name'];
        file_put_contents($file, (string) wp_json_encode($mine));
        $command = Plugin::getInstance()->container()->get(ImportCommand::class);
        $names = static fn (array $job): string => (string) $repository->find((string) $job['templateId'])['name'];

        try {
            $first = $command->run(['template' => $file, 'file' => $this->csv]);
            $again = $command->run(['template' => $file, 'file' => $this->csv]);
            $mine['fields']['post_excerpt']['from'] = 'sku';
            file_put_contents($file, (string) wp_json_encode($mine));
            $changed = $command->run(['template' => $file, 'file' => $this->csv]);
            // The same JSON under the name is the same template: a file equal to theirs runs theirs.
            file_put_contents($file, (string) wp_json_encode(self::template()));
            $same = $command->run(['template' => $file, 'file' => $this->csv]);
        } finally {
            unlink($file);
            rmdir($dir);
        }

        self::assertSame(['posts (2)', 'posts (2)', 'posts (3)', 'posts'], [
            $names($first),
            $names($again),
            $names($changed),
            $names($same),
        ]);
        $kept = $repository->find((string) $theirs['id']);
        self::assertSame(['Saved by hand', 1], [$kept['description'] ?? null, $kept['revision'] ?? null]);
    }

    public function test_cli_names_hold_to_the_rest_limit_of_100_characters(): void
    {
        $repository = Plugin::getInstance()->container()->get(TemplateRepository::class);
        $hundred = str_repeat('Abcdefghij', 10);
        self::assertIsArray($repository->create($hundred, '', self::template()));
        $file = get_temp_dir() . 'flux-names-' . wp_generate_password(8, false) . '.json';
        $mine = self::template();
        $mine['fields']['post_excerpt'] = ['type' => 'text', 'from' => 'name'];
        $command = Plugin::getInstance()->container()->get(ImportCommand::class);
        $name = static fn (array $job): string => (string) $repository->find((string) $job['templateId'])['name'];

        try {
            file_put_contents($file, (string) wp_json_encode(['format' => 'fluximporter.template', 'name' => $hundred, 'template' => $mine]));
            $numbered = $name($command->run(['template' => $file, 'file' => $this->csv]));
            file_put_contents($file, (string) wp_json_encode(['format' => 'fluximporter.template', 'name' => str_repeat('Long name ', 15), 'template' => $mine]));
            $long = $name($command->run(['template' => $file, 'file' => $this->csv]));
        } finally {
            unlink($file);
        }

        self::assertSame(mb_substr($hundred, 0, 96) . ' (2)', $numbered);
        self::assertSame(rtrim(mb_substr(str_repeat('Long name ', 15), 0, 100)), $long);
    }

    public function test_numeric_map_keys_are_object_keys_in_rest_the_cli_and_jobs(): void
    {
        $template = self::template();
        $template['fields']['meta:flag'] = ['type' => 'select', 'from' => 'flag', 'map' => (object) ['0' => 'off', '1' => 'on']];
        $template['fields']['meta:one'] = ['type' => 'select', 'from' => 'flag', 'map' => (object) ['1' => 'one']];

        $created = $this->call('POST', '/templates', ['name' => 'Flags', 'template' => $template]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        $id = (string) $created->get_data()['template']['id'];
        $read = (string) wp_json_encode($this->call('GET', '/templates/' . $id)->get_data()['template']);
        self::assertStringContainsString('"map":{"0":"off","1":"on"}', $read);
        self::assertStringContainsString('"map":{"1":"one"}', $read);

        $csv = (string) tempnam(get_temp_dir(), 'flags-');
        file_put_contents($csv, "sku,name,flag\nF1,One,1\nF0,Zero,0\n");
        $fileId = Plugin::getInstance()->container()->get(FileRepository::class)->create([
            'name'     => 'flags.csv',
            'filename' => basename($csv),
            'path'     => $csv,
            'type'     => 'text/csv',
            'size'     => (int) filesize($csv),
        ]);
        $file = get_temp_dir() . 'flags-' . wp_generate_password(8, false) . '.json';
        $template['fields']['meta:one']['map'] = (object) ['1' => 'uno'];
        file_put_contents($file, (string) wp_json_encode($template));
        try {
            $ran = $this->import($id, $fileId);
            self::assertSame(['completed', 2, 0], [$ran['status'], $ran['counters']['created'], $ran['counters']['failed']], (string) wp_json_encode($ran['counters']));
            self::assertSame(['on', 'one'], [
                get_post_meta(self::postFor('F1')->ID, 'flag', true),
                get_post_meta(self::postFor('F1')->ID, 'one', true),
            ]);
            // "0" is in the first map and not in the second, which has no options: it is written as it is.
            self::assertSame(['off', '0'], [
                get_post_meta(self::postFor('F0')->ID, 'flag', true),
                get_post_meta(self::postFor('F0')->ID, 'one', true),
            ]);

            $cli = Plugin::getInstance()->container()->get(ImportCommand::class)->run(['template' => $file, 'file' => $csv]);
            self::assertSame('completed', $cli['status']);
            self::assertSame('uno', get_post_meta(self::postFor('F1')->ID, 'one', true));
            $saved = Plugin::getInstance()->container()->get(TemplateRepository::class)->find((string) $cli['templateId']);
            self::assertStringContainsString('"map":{"1":"uno"}', JsonValue::encode($saved['template'] ?? null));
        } finally {
            unlink($csv);
            unlink($file);
        }
    }

    public function test_numeric_taxonomy_names_over_rest_jobs_and_the_cli(): void
    {
        $template = self::template();
        $template['taxonomies'] = (object) ['0' => ['from' => 'name']];

        // An unregistered "0": saved with the site's problem, and refused (422) by jobs and the CLI.
        $created = $this->call('POST', '/templates', ['name' => 'Taxonomy zero', 'template' => $template]);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));
        self::assertSame(['taxonomies.0: Taxonomy "0" does not exist'], $created->get_data()['check']['problems']);
        $fileId = $this->file($this->csv);
        $job = $this->call('POST', '/jobs', ['templateId' => $created->get_data()['template']['id'], 'fileId' => $fileId, 'dryRun' => true]);
        self::assertSame([422, 'template_not_runnable'], [$job->get_status(), $job->get_data()['code']]);
        $file = get_temp_dir() . 'flux-tax-' . wp_generate_password(8, false) . '.json';
        file_put_contents($file, (string) wp_json_encode($template));
        try {
            $command = Plugin::getInstance()->container()->get(ImportCommand::class);
            $refused = self::refusal(fn () => $command->run(['template' => $file, 'file' => $this->csv]));
        } finally {
            unlink($file);
        }
        self::assertSame('template_not_runnable', $refused);

        // A registered "2024": the job finds it attached to posts, maps it and assigns the terms. WordPress core
        // itself mishandles a taxonomy named with digits only: its term counting (6.5) and term cache warn on it,
        // whoever writes the post, so warnings from wp-includes/taxonomy.php are let through here; any other fails.
        register_taxonomy('2024', 'post', ['hierarchical' => true]);
        $previous = null;
        $previous = set_error_handler(static function (int $no, string $message, string $file = '', int $line = 0) use (&$previous): bool {
            if (str_ends_with($file, '/wp-includes/taxonomy.php')) {
                return true;
            }

            return is_callable($previous) && (bool) $previous($no, $message, $file, $line);
        }, E_WARNING);
        try {
            $template['taxonomies'] = (object) ['2024' => ['from' => 'name', 'create' => true]];
            $id = $this->save('Taxonomy 2024', $template);
            $ran = $this->import($id, $fileId);
            self::assertSame('completed', $ran['status'] ?? null, (string) wp_json_encode($ran));
            self::assertSame([2, 1], [$ran['counters']['created'], $ran['counters']['failed']], (string) wp_json_encode($ran['counters']));
            self::assertSame(['Lamp'], wp_get_object_terms(self::postFor('A1')->ID, '2024', ['fields' => 'names']));
        } finally {
            restore_error_handler();
            unregister_taxonomy('2024');
        }
    }

    public function test_a_template_is_not_saved_when_its_site_check_throws(): void
    {
        $site = new class () implements SiteInterface {
            public function postTypeExists(string $postType): bool
            {
                return true;
            }

            public function taxonomyExists(string $taxonomy): bool
            {
                return true;
            }

            public function taxonomiesOf(string $postType): array
            {
                throw new \RuntimeException('The site check broke');
            }

            public function isHierarchical(string $taxonomy): bool
            {
                return false;
            }

            public function acfActive(): bool
            {
                return false;
            }

            public function supportsThumbnails(string $postType): bool
            {
                return true;
            }

            public function layout(string $pattern): ?array
            {
                return null;
            }

            public function timezone(): string
            {
                return 'UTC';
            }

            public function isCapabilityMeta(string $key): bool
            {
                return \FluxImporter\Template\FieldTarget::isCapabilityKey($key, 'wp_');
            }
        };
        $repository = Plugin::getInstance()->container()->get(TemplateRepository::class);
        $validator = new TemplateValidator($site);
        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);
        $container = Plugin::getInstance()->container();
        $endpoint = new TemplatesEndpoint(
            $repository,
            $validator,
            new TemplateFiles($repository, $schedules, $validator),
            new \FluxImporter\Sources\Readers\ReaderFactory(),
            $container->get(FileRepository::class),
            $container->get(\FluxImporter\Storage\Repositories\SourceRepository::class),
            $container->get(\FluxImporter\Sources\StagedFiles::class),
        );
        $request = new WP_REST_Request('POST', '/flux-importer/v1/templates');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode(['name' => 'Site check throws', 'template' => self::template()]));

        try {
            $endpoint->create($request);
            self::fail('The site check should have thrown');
        } catch (\RuntimeException $e) {
            self::assertSame('The site check broke', $e->getMessage());
        }
        self::assertNull($repository->findByName('Site check throws'));
    }

    public function test_jobs_routes_create_run_and_read(): void
    {
        $templateId = $this->save('Jobs route');
        $fileId = $this->file($this->csv);

        self::assertSame(400, $this->call('POST', '/jobs', ['fileId' => $fileId, 'dryRun' => true])->get_status());
        $noFile = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => 999999, 'dryRun' => true]);
        self::assertSame([404, 'file_not_found'], [$noFile->get_status(), $noFile->get_data()['code']]);

        $ran = $this->import($templateId, $fileId, ['publish' => 'false']);
        self::assertSame('completed', $ran['status']);
        self::assertFalse($ran['publish']);
        self::assertSame([2, 1], [$ran['counters']['created'], $ran['counters']['failed']]);
        $failed = $this->call('GET', '/jobs/' . $ran['id'] . '/records?status=failed')->get_data()['items'];
        self::assertSame([1], array_column($failed, 'seq'));
        self::assertSame('meta:price', $failed[0]['errors'][0]['field'] ?? null, (string) wp_json_encode($failed));
        self::assertSame('draft', self::postFor('A1')->post_status, 'publish: false writes new posts as drafts');

        self::assertSame('completed', $this->call('GET', '/jobs/' . $ran['id'])->get_data()['status']);
        self::assertSame(404, $this->call('GET', '/jobs/999999')->get_status());
        $ended = $this->call('POST', '/jobs/' . $ran['id'] . '/run');
        self::assertSame([200, false, 'completed'], [$ended->get_status(), $ended->get_data()['more'], $ended->get_data()['status']]);

        $list = $this->call('GET', '/jobs')->get_data();
        self::assertSame(count($list['items']), min($list['total'], 20));
        self::assertContains($ran['id'], array_column($list['items'], 'id'));
    }

    public function test_a_second_real_run_of_a_template_waits_for_the_first(): void
    {
        $templateId = $this->save('One at a time');
        $fileId = $this->file($this->csv);
        $first = $this->dry($templateId, $fileId);
        $second = $this->dry($templateId, $fileId);
        self::assertSame(201, $this->call('POST', '/jobs/' . $first['id'] . '/start')->get_status());

        $busy = $this->call('POST', '/jobs/' . $second['id'] . '/start');
        self::assertSame([409, 'job_in_progress'], [$busy->get_status(), $busy->get_data()['code']]);
        $file = new JobSource(JobSource::FILE, $this->csv);
        self::assertSame('job_in_progress', self::refusal(fn () => self::runner()->create($templateId, $file)));
        self::assertIsInt(self::runner()->create($templateId, $file, ['dryRun' => true]), 'dry runs are never busy');
    }

    public function test_the_runner_refuses_what_it_cannot_run(): void
    {
        $runner = self::runner();
        $file = new JobSource(JobSource::FILE, $this->csv);

        self::assertSame('template_not_found', self::refusal(fn () => $runner->create('nope', $file)));

        $migrated = Plugin::getInstance()->container()->get(TemplateRepository::class)->create(
            'Needs a rewrite',
            '',
            self::template(),
            null,
            ['notes' => [], 'filterRewriteNeeded' => true],
        );
        self::assertIsArray($migrated);
        self::assertSame(
            'filter_rewrite_needed',
            self::refusal(fn () => $runner->create((string) $migrated['id'], $file)),
        );

        $scheduled = self::template();
        $scheduled['publishAt'] = ['from' => 'date'];
        $id = $this->save('Scheduled', $scheduled);
        self::assertSame(
            'invalid_options',
            self::refusal(fn () => $runner->create($id, $file, ['publish' => false])),
        );

        $id = $this->save('Delimiters');
        foreach (['', ';;', '\\t', "\n", '"'] as $bad) {
            try {
                $runner->create($id, $file, ['delimiter' => $bad]);
                self::fail('Delimiter ' . json_encode($bad) . ' was taken');
            } catch (JobException $e) {
                self::assertSame('invalid_options', $e->errorCode);
                self::assertStringStartsWith('delimiter: ', (string) $e->data['problems'][0]);
            }
        }
        $tab = $runner->create($id, $file, ['delimiter' => "\t", 'dryRun' => true]);
        self::assertSame('created', $runner->get($tab)['status'] ?? null);
        $runner->runToEnd($tab);

        $id = $this->save('Missing file');
        self::assertSame(
            'file_not_found',
            self::refusal(fn () => $runner->create($id, new JobSource(JobSource::FILE, $this->csv . '.gone'))),
        );
    }

    public function test_the_filter_counts_what_it_leaves_out(): void
    {
        $template = self::template();
        $template['source']['filter'] = "sku != 'A3'";
        $runner = self::runner();
        $job = $runner->runToEnd($runner->create($this->save('Filtered', $template), new JobSource(JobSource::FILE, $this->csv)));

        self::assertSame('completed', $job['status']);
        self::assertSame(3, $job['read']);
        self::assertSame(1, $job['counters']['created']);
        self::assertSame(1, $job['counters']['filtered']);
        self::assertSame(1, $job['counters']['failed']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function template(): array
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
     * A valid template just over the limit: 70 fields, each a 4,000-character string expression.
     *
     * @return array<string, mixed>
     */
    private static function big(): array
    {
        $template = self::template();
        for ($i = 0; $i < 70; ++$i) {
            $template['fields']['meta:f' . $i] = ['type' => 'text', 'expr' => "'" . str_repeat('a', 4000) . "'"];
        }

        return $template;
    }

    /**
     * @param array<string, mixed>|null $template
     */
    private function save(string $name, ?array $template = null): string
    {
        $row = Plugin::getInstance()->container()->get(TemplateRepository::class)
            ->create($name, '', $template ?? self::template());
        self::assertIsArray($row);

        return (string) $row['id'];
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

    private function file(string $path): int
    {
        return (int) Plugin::getInstance()->container()->get(FileRepository::class)->create([
            'name'     => basename($path),
            'filename' => basename($path),
            'path'     => $path,
            'type'     => 'text/csv',
            'size'     => (int) filesize($path),
        ]);
    }

    /**
     * A dry run over REST, run to its end.
     *
     * @param  array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function dry(string $templateId, int $fileId, array $extra = []): array
    {
        $created = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => $fileId, 'dryRun' => true] + $extra);
        self::assertSame(201, $created->get_status(), (string) wp_json_encode($created->get_data()));

        return $this->drive((int) $created->get_data()['id']);
    }

    /**
     * The import as the admin makes it: a dry run, then its real run.
     *
     * @param  array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function import(string $templateId, int $fileId, array $extra = []): array
    {
        $dry = $this->dry($templateId, $fileId, $extra);
        $started = $this->call('POST', '/jobs/' . $dry['id'] . '/start');
        self::assertSame(201, $started->get_status(), (string) wp_json_encode($started->get_data()));

        return $this->drive((int) $started->get_data()['id']);
    }

    /**
     * @return array<string, mixed>
     */
    private function drive(int $id): array
    {
        for ($i = 0; $i < 100; ++$i) {
            $ran = $this->call('POST', '/jobs/' . $id . '/run')->get_data();
            if (! $ran['more']) {
                return $ran;
            }
        }
        self::fail('The job never ended');
    }

    private static function runner(): JobRunner
    {
        return Plugin::getInstance()->container()->get(JobRunner::class);
    }

    private static function refusal(callable $create): string
    {
        try {
            $create();
        } catch (JobException $e) {
            return $e->errorCode;
        }

        return 'no refusal';
    }

    private static function postFor(string $key): \WP_Post
    {
        $posts = get_posts([
            'post_type'   => 'post',
            'post_status' => 'any',
            'meta_key'    => '_flux_importer_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'  => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
        ]);
        self::assertCount(1, $posts);

        return $posts[0];
    }
}
