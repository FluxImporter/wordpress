<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Media\AttachmentRefresher;
use FluxImporter\Media\DownloadAuthoriser;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Plugin;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Provider\SuppliesDownloadHeaders;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Sources\Url\WpHttpTransport;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Tests\Support\MediaServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Downloads that need the source's credentials in a real job on a real WordPress (template-format.md §12.3, Wave 7):
 * the job's runner builds each step's authoriser from the saved source (`FetchRunner::authoriser()`), the files come
 * from a local server that answers 401 without the header, and no header value reaches the media map, the post meta,
 * the job row, its records or its warnings.
 */
final class DownloadAuthJobTest extends TestCase
{
    use JobFixtures;

    private const HEADER = 'Bearer test-download-token-job';

    private ?MediaServer $server = null;

    private ?string $templateId = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        $this->server = MediaServer::start([
            '/private/1.png' => ['body' => MediaServer::png(200, 10, 10), 'headers' => ['Content-Type' => 'image/png'], 'authorization' => self::HEADER],
            '/private/2.png' => ['body' => MediaServer::png(10, 200, 10), 'headers' => ['Content-Type' => 'image/png'], 'authorization' => self::HEADER],
            '/private/3.png' => ['body' => MediaServer::png(10, 10, 200), 'headers' => ['Content-Type' => 'image/png'], 'authorization' => self::HEADER],
        ]);
        Plugin::getInstance()->container()->get(CredentialStore::class)->set('dl-test', 'test-download-token-secret', CredentialStore::SECRET);
    }

    protected function tearDown(): void
    {
        try {
            MediaImporterTest::deleteImported();
            $this->server?->stop();
            $this->server = null;
            Plugin::getInstance()->container()->get(CredentialStore::class)->delete('dl-test');
            $this->removeTempFiles();
        } finally {
            parent::tearDown();
        }
    }

    public function test_a_source_supplies_the_header_once_per_step_and_it_is_never_kept(): void
    {
        $provider = $this->provider([self::HEADER]);
        $job = $this->importAll($provider, [
            ['sku' => 'D1', 'name' => 'One', 'Photos' => [$this->attachment('pim:1', '/private/1.png')]],
            ['sku' => 'D2', 'name' => 'Two', 'Photos' => [$this->attachment('pim:2', '/private/2.png')]],
            ['sku' => 'D3', 'name' => 'Three', 'body' => '<p><img src="' . $this->server?->url('/private/3.png')
                . '" data-flux-attachment-id="pim:3" data-flux-attachment-auth="source"></p>'],
        ]);

        self::assertSame(['completed', 3], [$job['status'], $job['counters']['created']], (string) wp_json_encode($job));
        self::assertSame(3, $this->server?->hits(), 'each file once, with the header');
        $origin = 'http://127.0.0.1:' . $this->server?->port;
        self::assertSame([[$origin, false, ['token' => 'test-download-token-secret']]], $provider->calls, 'one call for the step'); // @phpstan-ignore property.notFound
        self::assertGreaterThan(0, (int) get_post_thumbnail_id(self::postFor('D1')));
        self::assertStringNotContainsString('data-flux-', self::postFor('D3')->post_content);
        self::assertStringContainsString('wp-image-', self::postFor('D3')->post_content);
        $this->assertNoHeaderKept((int) $job['id']);
    }

    public function test_a_header_refused_twice_refuses_the_origin_with_the_credentials_sentence(): void
    {
        $provider = $this->provider(['Bearer test-download-token-wrong', 'Bearer test-download-token-still-wrong']);
        $job = $this->importAll($provider, [
            ['sku' => 'R1', 'name' => 'One', 'Photos' => [$this->attachment('pim:1', '/private/1.png')]],
            ['sku' => 'R2', 'name' => 'Two', 'Photos' => [$this->attachment('pim:2', '/private/2.png')]],
        ]);

        self::assertSame(['completed', 2], [$job['status'], $job['counters']['failed']], (string) wp_json_encode($job));
        self::assertSame([2, 0], [$this->server?->hits('/private/1.png'), $this->server?->hits('/private/2.png')], 'the refused origin gets no request');
        self::assertSame([false, true], array_column($provider->calls, 1)); // @phpstan-ignore property.notFound
        foreach (self::rows((int) $job['id']) as $row) {
            self::assertSame(RecordRow::FAILED, $row->status);
            self::assertStringEndsWith('. ' . MediaImporter::CREDENTIALS_HINT, (string) ($row->errors[0]['message'] ?? ''));
        }
        $this->assertNoHeaderKept((int) $job['id']);
    }

    public function test_a_provider_without_the_hook_downloads_without_a_header_and_says_why_it_failed(): void
    {
        $job = $this->importAll($this->provider(null), [
            ['sku' => 'N1', 'name' => 'One', 'Photos' => [$this->attachment('pim:1', '/private/1.png')]],
        ]);

        self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
        self::assertSame(
            'The server answered HTTP 401. ' . MediaImporter::CREDENTIALS_HINT,
            self::rows((int) $job['id'])[0]->errors[0]['message'] ?? null,
        );
    }

    public function test_an_upload_job_asks_no_one(): void
    {
        $provider = $this->provider([self::HEADER]);
        $record = ['sku' => 'U1', 'name' => 'Upload', 'Photos' => [$this->attachment('pim:1', '/private/1.png')]];
        [$runner] = $this->prepare($provider, [$record]);
        $fileId = $this->upload((string) wp_json_encode($record) . "\n", 'records.jsonl');
        $id = $runner->create($this->templateId(), new JobSource(JobSource::UPLOAD, (string) $fileId), ['origin' => 'cli']);
        for ($steps = 0; $steps < 8 && $runner->step($id, 30.0)->more; ++$steps) {
            // Stepped on.
        }

        self::assertSame(1, ((array) $runner->get($id))['counters']['failed']);
        self::assertSame([], $provider->calls); // @phpstan-ignore property.notFound
    }

    private function assertNoHeaderKept(int $jobId): void
    {
        global $wpdb;
        $like = '%' . $wpdb->esc_like('test-download-token') . '%';
        self::assertSame('0', (string) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_value LIKE %s",
            $like,
        )), 'the media map and the post meta');
        self::assertSame('0', (string) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_content LIKE %s OR guid LIKE %s",
            $like,
            $like,
        )), 'the posts and attachments');
        $job = Plugin::getInstance()->container()->get(JobRepository::class)->find($jobId);
        self::assertStringNotContainsString('test-download-token', (string) wp_json_encode($job), 'the job row and its warnings');
        self::assertStringNotContainsString('test-download-token', (string) wp_json_encode(self::rows($jobId)), 'its records');
        $journal = Plugin::getInstance()->container()->get(Journal::class);
        self::assertStringNotContainsString('test-download-token', (string) wp_json_encode([
            $journal->next($jobId, false, PHP_INT_MAX, 1000),
            $journal->next($jobId, true, PHP_INT_MAX, 1000),
        ]), 'its journal');
    }

    /**
     * @return array<string, mixed>
     */
    private static function template(): array
    {
        return [
            'version' => 1,
            'source' => ['format' => 'jsonl'],
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'sku'],
            'fields' => [
                'post_title' => ['type' => 'text', 'from' => 'name'],
                'post_thumbnail' => ['type' => 'image', 'from' => 'Photos'],
                'post_content' => ['type' => 'portableText', 'format' => 'html', 'from' => 'body'],
            ],
        ];
    }

    /**
     * An attachment object that needs the source's credentials, its URL on the test server.
     *
     * @return array<string, string>
     */
    private function attachment(string $id, string $path): array
    {
        return ['id' => $id, 'url' => (string) $this->server?->url($path), 'auth' => 'source'];
    }

    /**
     * @param  list<array<string, mixed>> $records
     * @return array<string, mixed>
     */
    private function importAll(SourceProviderInterface $provider, array $records): array
    {
        [$runner, $sourceId] = $this->prepare($provider, $records);
        $id = $runner->create($this->templateId(), new JobSource(JobSource::SOURCE, $sourceId), ['origin' => 'cli']);
        for ($steps = 0; $steps < 20 && $runner->step($id, 30.0)->more; ++$steps) {
            // Stepped on.
        }

        return (array) $runner->get($id);
    }

    /**
     * A source of the provider's kind, fetched, whose records are `$records`, and a runner whose steps ask it.
     *
     * @param  list<array<string, mixed>> $records
     * @return array{JobRunner, string}
     */
    private function prepare(SourceProviderInterface $provider, array $records): array
    {
        $provider->jsonl = implode('', array_map(static fn (array $r): string => (string) wp_json_encode($r) . "\n", $records)); // @phpstan-ignore property.notFound
        $c = Plugin::getInstance()->container();
        $fetches = new FetchRunner(
            $c->get(SourceRepository::class),
            new ProviderRegistry(new UrlProvider(UrlGuard::forSite(), new WpHttpTransport()), [$provider]),
            $c->get(CredentialStore::class),
            $c->get(StagedFiles::class),
        );
        $sources = $c->get(SourceRepository::class);
        $source = $sources->create([
            'name' => 'Download auth source ' . wp_generate_password(8, false),
            'kind' => $provider->kind(),
            'config' => ['credentials' => ['token' => 'dl-test']],
        ]);
        self::assertIsArray($source);
        $fetches->run((string) $source['id']);

        $base = self::runner();
        $class = new \ReflectionClass(JobRunner::class);
        $args = [];
        foreach (
            [
                'templates', 'jobs', 'records', 'planner', 'writer', 'engine', 'readers', 'validator', 'files',
                'sources', 'staged', 'lock', 'journal', 'revert',
            ] as $prop
        ) {
            $args[] = $class->getProperty($prop)->getValue($base);
        }
        $runner = new JobRunner(
            ...[
                ...$args,
                null,
                new MediaImporter(new UrlGuard(true), new WpHttpTransport(), $c->get(Journal::class)),
                null,
                static fn (string $sourceId, int $made): AttachmentRefresher => $fetches->refresher($sourceId, $made),
                static fn (string $sourceId, \Closure $clock, float $mediaDeadline, float $stopAt): DownloadAuthoriser => $fetches->authoriser($sourceId, $clock, $mediaDeadline, $stopAt),
            ],
        );

        return [$runner, (string) $source['id']];
    }

    /**
     * A provider whose fetch writes its `jsonl` and whose `downloadHeaders` answers `$headers` in order, for its
     * server's origin only (null: a provider without the hook).
     *
     * @param list<string>|null $headers
     */
    private function provider(?array $headers): SourceProviderInterface
    {
        $origin = 'http://127.0.0.1:' . $this->server?->port;
        if (null === $headers) {
            return new class () implements SourceProviderInterface {
                public string $jsonl = '';

                /** @var list<mixed> */
                public array $calls = [];

                public function kind(): string
                {
                    return 'test-no-headers';
                }

                public function parseConfig(array $config): array
                {
                    return $config;
                }

                public function fetchStep(FetchStepInput $in): FetchStepResult
                {
                    file_put_contents($in->partPath, $this->jsonl);

                    return FetchStepResult::changed(new LastFetch(LastFetch::iso($in->now()), 200, null, null, hash('sha256', $this->jsonl), strlen($this->jsonl), ''));
                }
            };
        }

        return new class ($headers, $origin) implements SourceProviderInterface, SuppliesDownloadHeaders {
            public string $jsonl = '';

            /** @var list<array{string, bool, array<string, string>}> */
            public array $calls = [];

            /**
             * @param list<string> $headers
             */
            public function __construct(private array $headers, private readonly string $origin)
            {
            }

            public function kind(): string
            {
                return 'test-download-headers';
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                file_put_contents($in->partPath, $this->jsonl);

                return FetchStepResult::changed(new LastFetch(LastFetch::iso($in->now()), 200, null, null, hash('sha256', $this->jsonl), strlen($this->jsonl), ''));
            }

            public function downloadHeaders(array $config, array $secrets, array $tokens, string $origin, bool $fresh = false): ?array
            {
                $this->calls[] = [$origin, $fresh, $secrets];
                if ($origin !== $this->origin) {
                    return null;
                }
                $header = array_shift($this->headers);

                return null === $header ? null : ['authorization' => $header];
            }
        };
    }

    private function templateId(): string
    {
        return $this->templateId ??= $this->saveTemplate('Download auth ' . wp_generate_password(8, false), self::template());
    }
}
