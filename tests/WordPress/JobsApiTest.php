<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use FluxImporter\Api\Endpoints\TemplatesEndpoint;
use FluxImporter\Cli\ImportCommand;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Importer\ChunkedProcessor;
use FluxImporter\Importer\ImportBudget;
use FluxImporter\Importer\JobException;
use FluxImporter\Importer\JobRunner;
use FluxImporter\Importer\RecordWriter;
use FluxImporter\Importer\TermResolver;
use FluxImporter\Plugin;
use FluxImporter\Queue\ChunkQueueInterface;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Settings\SettingsStore;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\LogRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\SiteInterface;
use FluxImporter\Template\TemplateEngine;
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
            $job = $this->call('POST', '/jobs', ['templateId' => $id, 'fileId' => $fileId])->get_data();
            $ran = $this->call('POST', '/jobs/' . $job['id'] . '/run')->get_data();
            self::assertSame(['completed', 2, 0], [$ran['status'], $ran['stats']['created'], $ran['stats']['failed']], (string) wp_json_encode($ran['stats']));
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
        $job = $this->call('POST', '/jobs', ['templateId' => $created->get_data()['template']['id'], 'fileId' => $fileId]);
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
            $job = $this->call('POST', '/jobs', ['templateId' => $id, 'fileId' => $fileId]);
            self::assertSame(201, $job->get_status(), (string) wp_json_encode($job->get_data()));
            $ran = $this->call('POST', '/jobs/' . $job->get_data()['id'] . '/run')->get_data();
            self::assertSame('completed', $ran['status'] ?? null, (string) wp_json_encode($ran));
            self::assertSame([2, 1], [$ran['stats']['created'], $ran['stats']['failed']], (string) wp_json_encode($ran['stats']));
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

            public function timezone(): string
            {
                return 'UTC';
            }
        };
        $repository = Plugin::getInstance()->container()->get(TemplateRepository::class);
        $validator = new TemplateValidator($site);
        $schedules = Plugin::getInstance()->container()->get(ScheduleRepository::class);
        $endpoint = new TemplatesEndpoint($repository, $validator, new TemplateFiles($repository, $schedules, $validator));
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
        $fileId = Plugin::getInstance()->container()->get(FileRepository::class)->create([
            'name'     => 'products.csv',
            'filename' => basename($this->csv),
            'path'     => $this->csv,
            'type'     => 'text/csv',
            'size'     => strlen(self::CSV),
        ]);

        self::assertSame(400, $this->call('POST', '/jobs', ['fileId' => $fileId])->get_status());
        $noFile = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => 999999]);
        self::assertSame(404, $noFile->get_status());

        $created = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => $fileId, 'publish' => 'false']);
        self::assertSame(201, $created->get_status());
        $job = $created->get_data();
        self::assertSame('pending', $job['status']);
        self::assertSame(3, $job['total']);
        self::assertFalse($job['stats']['options']['publish']);

        $again = $this->call('POST', '/jobs', ['templateId' => $templateId, 'fileId' => $fileId]);
        self::assertSame(409, $again->get_status());
        self::assertSame('job_in_progress', $again->get_data()['code']);

        $ran = $this->call('POST', '/jobs/' . $job['id'] . '/run')->get_data();
        self::assertSame('completed', $ran['status']);
        self::assertSame(2, $ran['stats']['created']);
        self::assertSame(1, $ran['stats']['failed']);
        self::assertStringStartsWith('Record 2, meta:price: ', $ran['stats']['errors'][0]);
        self::assertSame('draft', self::postFor('A1')->post_status, 'publish: false writes new posts as drafts');

        self::assertSame('completed', $this->call('GET', '/jobs/' . $job['id'])->get_data()['status']);
        self::assertSame(404, $this->call('GET', '/jobs/999999')->get_status());
        $ended = $this->call('POST', '/jobs/' . $job['id'] . '/run');
        self::assertSame(409, $ended->get_status());
        self::assertSame('not_runnable', $ended->get_data()['code']);

        $list = $this->call('GET', '/jobs')->get_data();
        self::assertSame(count($list['items']), $list['total']);
        self::assertContains($job['id'], array_column($list['items'], 'id'));
    }

    public function test_the_runner_refuses_what_it_cannot_run(): void
    {
        $runner = Plugin::getInstance()->container()->get(JobRunner::class);

        self::assertSame('template_not_found', self::refusal(fn () => $runner->create('nope', $this->csv)));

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
            self::refusal(fn () => $runner->create((string) $migrated['id'], $this->csv)),
        );

        $scheduled = self::template();
        $scheduled['publishAt'] = ['from' => 'date'];
        $id = $this->save('Scheduled', $scheduled);
        self::assertSame(
            'invalid_options',
            self::refusal(fn () => $runner->create($id, $this->csv, ['publish' => false])),
        );

        $id = $this->save('Delimiters');
        foreach (['', ';;', '\\t', "\n", '"'] as $bad) {
            try {
                $runner->create($id, $this->csv, ['delimiter' => $bad]);
                self::fail('Delimiter ' . json_encode($bad) . ' was taken');
            } catch (JobException $e) {
                self::assertSame('invalid_options', $e->errorCode);
                self::assertStringStartsWith('delimiter: ', (string) $e->data['problems'][0]);
            }
        }
        $tab = $runner->create($id, $this->csv, ['delimiter' => "\t"]);
        self::assertSame('pending', $tab['status']);
        $runner->runToEnd((int) $tab['id']);

        $id = $this->save('Missing file');
        self::assertSame('file_not_found', self::refusal(fn () => $runner->create($id, $this->csv . '.gone')));
    }

    public function test_the_filter_counts_what_it_leaves_out(): void
    {
        $template = self::template();
        $template['source']['filter'] = "sku != 'A3'";
        $runner = Plugin::getInstance()->container()->get(JobRunner::class);
        $job = $runner->runToEnd((int) $runner->create($this->save('Filtered', $template), $this->csv)['id']);

        self::assertSame('completed', $job['status']);
        self::assertSame(3, $job['stats']['processed']);
        self::assertSame(1, $job['stats']['created']);
        self::assertSame(1, $job['stats']['filtered']);
        self::assertSame(1, $job['stats']['failed']);
    }

    public function test_a_spent_budget_pauses_after_each_record_and_resumes_where_it_stopped(): void
    {
        $c = Plugin::getInstance()->container();
        $runner = new JobRunner(
            $c->get(TemplateRepository::class),
            $c->get(LogRepository::class),
            $c->get(ChunkQueueInterface::class),
            new ChunkedProcessor(
                $c->get(ChunkQueueInterface::class),
                new TemplateEngine(),
                new RecordWriter(new TermResolver()),
                new ImportBudget(seconds: 0.0),
            ),
            new ReaderFactory(),
            $c->get(TemplateValidator::class),
            $c->get(SettingsStore::class),
        );
        $template = self::template();
        $template['fields']['meta:price'] = ['type' => 'text', 'from' => 'price'];
        $job = $runner->create($this->save('Paused', $template), $this->csv);

        $statuses = [];
        do {
            $job = $runner->run((int) $job['id']);
            $statuses[] = $job['status'];
        } while ('completed' !== $job['status'] && count($statuses) < 10);

        self::assertSame(['paused', 'paused', 'completed'], $statuses);
        self::assertSame(3, $job['stats']['processed']);
        self::assertSame(3, $job['stats']['created']);
        self::assertSame('abc', get_post_meta(self::postFor('A2')->ID, 'price', true));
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
        $request = new WP_REST_Request($method, '/flux-importer/v1' . $route);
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
