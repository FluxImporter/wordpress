<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use Closure;
use FluxImporter\Jobs\JobRepository;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\JobSource;
use FluxImporter\Jobs\Journal;
use FluxImporter\Jobs\RecordRow;
use FluxImporter\Media\AttachmentRefresher;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Plugin;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\RefreshesAttachments;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Sources\Url\WpHttpTransport;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Tests\Support\MediaServer;
use FluxImporter\Tests\WordPress\Jobs\JobFixtures;
use FluxImporter\Tests\WordPress\TestCase;
use RuntimeException;

/**
 * Expiring attachment links on a real WordPress (template-format.md §12.2, Wave 3; design §3.4): before downloading an
 * attachment, or an HTML image with an attachment id, that the media map doesn't have, the import asks the job's
 * source provider for a fresh link when the link is about to expire, or once after a refused download, and downloads
 * that. A known attachment id is reused without either.
 */
final class AttachmentRefreshTest extends TestCase
{
    use JobFixtures;

    private const SECRET = 'secret_notion_token';

    private ?MediaServer $server = null;

    private ?string $templateId = null;

    /** @var (SourceProviderInterface&RefreshesAttachments)|null */
    private ?SourceProviderInterface $provider = null;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
        $this->server = MediaServer::start([
            '/files/old.png' => ['body' => 'denied', 'status' => 403],
            '/files/fresh.png' => ['body' => MediaServer::png(10, 200, 10), 'headers' => ['Content-Type' => 'image/png']],
            '/files/other.png' => ['body' => MediaServer::png(10, 10, 200), 'headers' => ['Content-Type' => 'image/png']],
            '/files/denied.png' => ['body' => 'denied', 'status' => 403],
        ]);
        Plugin::getInstance()->container()->get(CredentialStore::class)->set('notion-test', self::SECRET, CredentialStore::SECRET);
    }

    protected function tearDown(): void
    {
        try {
            MediaImporterTest::deleteImported();
            $this->server?->stop();
            $this->server = null;
            Plugin::getInstance()->container()->get(CredentialStore::class)->delete('notion-test');
            $this->removeTempFiles();
        } finally {
            // Always, so a failure above never leaves the test's transaction open.
            parent::tearDown();
        }
    }

    public function test_an_expired_attachment_is_refreshed_once_then_downloaded(): void
    {
        $photo = $this->attachment('notion:f:1', '/files/old.png?sig=1', 'file:1', '2000-01-01T00:00:00.000Z');
        $job = $this->importAll([
            ['sku' => 'E1', 'name' => 'One', 'Photos' => [$photo]],
            ['sku' => 'E2', 'name' => 'Two', 'Photos' => [$photo]],
        ], ['file:1' => '/files/fresh.png?sig=new']);

        self::assertSame(['completed', 2], [$job['status'], $job['counters']['created']], (string) wp_json_encode($job));
        self::assertSame(0, $this->server?->hits('/files/old.png'), 'the expired link is never tried');
        self::assertSame(1, $this->server?->hits('/files/fresh.png'));
        self::assertSame([[self::SECRET, 'file:1']], $this->calls(), 'one refresh, with the source\'s secret');
        $thumbnail = (int) get_post_thumbnail_id(self::postFor('E1'));
        self::assertSame(['a' . hash('sha256', 'notion:f:1')], get_post_meta($thumbnail, MediaImporter::META_MEDIA_KEY));
        self::assertSame($thumbnail, (int) get_post_thumbnail_id(self::postFor('E2')));
        self::assertSame(1, (int) ($this->stored((int) $job['id'])['stats']['refreshes'] ?? 0), 'the job counts it');
    }

    public function test_a_link_with_time_left_is_downloaded_without_a_refresh(): void
    {
        $later = gmdate('Y-m-d\TH:i:s\Z', time() + AttachmentRefresher::LEAD_SECONDS + 120);
        $job = $this->importAll([
            ['sku' => 'L1', 'name' => 'One', 'Photos' => [$this->attachment('notion:f:2', '/files/fresh.png?sig=1', 'file:2', $later)]],
        ], ['file:2' => '/files/other.png']);

        self::assertSame(['completed', 1], [$job['status'], $job['counters']['created']], (string) wp_json_encode($job));
        self::assertSame([1, 0], [$this->server?->hits('/files/fresh.png'), $this->server?->hits('/files/other.png')]);
        self::assertSame([], $this->calls());
    }

    public function test_a_403_on_download_refreshes_once_and_retries(): void
    {
        $job = $this->importAll([
            ['sku' => 'F1', 'name' => 'One', 'Photos' => [$this->attachment('notion:f:3', '/files/old.png?sig=1', 'file:3')]],
            ['sku' => 'F2', 'name' => 'Two', 'Photos' => [$this->attachment('notion:f:4', '/files/old.png?sig=2', 'file:4')]],
        ], ['file:3' => '/files/fresh.png?sig=new', 'file:4' => '/files/denied.png?sig=new']);

        self::assertSame(['completed', 1, 1], [$job['status'], $job['counters']['created'], $job['counters']['failed']], (string) wp_json_encode($job));
        self::assertSame([2, 1, 1], [
            $this->server?->hits('/files/old.png'),
            $this->server?->hits('/files/fresh.png'),
            $this->server?->hits('/files/denied.png'),
        ], 'each old link once, then its fresh link once');
        self::assertSame([[self::SECRET, 'file:3'], [self::SECRET, 'file:4']], $this->calls(), 'one refresh each');
        self::assertGreaterThan(0, (int) get_post_thumbnail_id(self::postFor('F1')));
        $row = self::rows((int) $job['id'])[1];
        self::assertSame(RecordRow::FAILED, $row->status);
        self::assertSame(
            [
                'field' => 'post_thumbnail',
                'code' => 'media_http_error',
                'message' => 'The server answered HTTP 403. ' . MediaImporter::EXPIRED_HINT,
            ],
            $row->errors[0],
            'a second refusal falls back to the expired-link message',
        );
    }

    public function test_a_refresh_that_fails_keeps_the_expired_link_message(): void
    {
        $job = $this->importAll([
            ['sku' => 'N1', 'name' => 'Null', 'Photos' => [$this->attachment('notion:f:5', '/files/old.png?sig=1', 'file:null')]],
            ['sku' => 'N2', 'name' => 'Throws', 'Photos' => [$this->attachment('notion:f:6', '/files/old.png?sig=2', 'file:throw')]],
            ['sku' => 'N3', 'name' => 'Blocked', 'Photos' => [$this->attachment('notion:f:7', '/files/old.png?sig=3', 'file:ftp')]],
        ], ['file:null' => null, 'file:throw' => 'throw', 'file:ftp' => 'ftp://files.test/a.png']);

        self::assertSame(3, $job['counters']['failed'], (string) wp_json_encode($job));
        foreach (self::rows((int) $job['id']) as $row) {
            self::assertSame('The server answered HTTP 403. ' . MediaImporter::EXPIRED_HINT, $row->errors[0]['message'] ?? null);
        }
        self::assertSame(3, $this->server?->hits('/files/old.png'), 'no retry without a fresh link');
        self::assertCount(3, $this->calls());
    }

    public function test_without_a_refresher_the_expired_link_message_stays_as_wave_1_wrote_it(): void
    {
        $record = ['sku' => 'U1', 'name' => 'Upload', 'Photos' => [$this->attachment('notion:f:8', '/files/old.png?sig=1', 'file:8', '2000-01-01T00:00:00Z')]];
        $fileId = $this->upload((string) wp_json_encode($record) . "\n", 'records.jsonl');
        // The runner can refresh, and the source exists, but an upload names no source to ask.
        [$runner] = $this->prepare([$record], ['file:8' => '/files/fresh.png']);
        $id = $runner->create($this->templateId(), new JobSource(JobSource::UPLOAD, (string) $fileId), ['origin' => 'cli']);
        for ($steps = 0; $steps < 8 && $runner->step($id, 30.0)->more; ++$steps) {
            // Stepped on.
        }

        $job = (array) $runner->get($id);
        self::assertSame(1, $job['counters']['failed'], (string) wp_json_encode($job));
        self::assertSame(
            'The server answered HTTP 403. ' . MediaImporter::EXPIRED_HINT,
            self::rows($id)[0]->errors[0]['message'] ?? null,
        );
        self::assertSame([1, 0], [$this->server?->hits('/files/old.png'), $this->server?->hits('/files/fresh.png')]);
        self::assertSame([], $this->calls());
    }

    public function test_an_html_image_with_an_attachment_id_is_keyed_by_it_and_refreshed(): void
    {
        $html = '<p>Desk <img src="' . $this->server?->url('/files/old.png') . '?sig=1" alt="Desk"'
            . ' data-flux-attachment-id="notion:b:9" data-flux-attachment-ref="block:9"></p>';

        $job = $this->importAll([['sku' => 'H1', 'name' => 'Html', 'body' => $html]], ['block:9' => '/files/fresh.png?sig=new']);

        self::assertSame(['completed', 1], [$job['status'], $job['counters']['created']], (string) wp_json_encode($job));
        self::assertSame([1, 1], [$this->server?->hits('/files/old.png'), $this->server?->hits('/files/fresh.png')]);
        self::assertSame([[self::SECRET, 'block:9']], $this->calls());
        $ids = MediaImporterTest::importedIds();
        self::assertCount(1, $ids);
        self::assertSame(['a' . hash('sha256', 'notion:b:9')], get_post_meta($ids[0], MediaImporter::META_MEDIA_KEY));
        $content = self::postFor('H1')->post_content;
        self::assertStringContainsString('wp-image-' . $ids[0], $content);
        self::assertStringNotContainsString('data-flux', $content);
        self::assertSame([], self::rows((int) $job['id'])[0]->warnings);
    }

    public function test_a_known_attachment_id_is_reused_without_refresh_or_download(): void
    {
        $first = $this->importAll(
            [['sku' => 'K1', 'name' => 'Known', 'Photos' => [$this->attachment('notion:f:10', '/files/fresh.png?sig=1', 'file:10')]]],
            [],
        );
        self::assertSame(1, $first['counters']['created'], (string) wp_json_encode($first));
        $thumbnail = (int) get_post_thumbnail_id(self::postFor('K1'));
        self::assertSame(1, $this->server?->hits());

        $again = $this->importAll(
            [[
                'sku' => 'K1',
                'name' => 'Known',
                'Photos' => [$this->attachment('notion:f:10', '/files/old.png?sig=2', 'file:10', '2000-01-01T00:00:00Z')],
                'body' => '<p><img src="' . $this->server?->url('/files/old.png') . '?sig=3" data-flux-attachment-id="notion:f:10"'
                    . ' data-flux-attachment-ref="file:10" data-flux-attachment-expires="2000-01-01T00:00:00Z"></p>',
            ]],
            ['file:10' => '/files/other.png'],
        );

        self::assertSame(['completed', 1], [$again['status'], $again['counters']['updated']], (string) wp_json_encode($again));
        self::assertSame(1, $this->server?->hits(), 'nothing is downloaded');
        self::assertSame([], $this->calls(), 'nothing is refreshed');
        self::assertSame($thumbnail, (int) get_post_thumbnail_id(self::postFor('K1')));
        self::assertStringContainsString('wp-image-' . $thumbnail, self::postFor('K1')->post_content);
    }

    public function test_a_refresh_that_cannot_start_with_time_left_defers_the_record(): void
    {
        $records = [
            ['sku' => 'D1', 'name' => 'One', 'Photos' => [$this->attachment('notion:f:11', '/files/old.png?sig=1', 'file:11', '2000-01-01T00:00:00Z')]],
            ['sku' => 'D2', 'name' => 'Two', 'Photos' => [$this->attachment('notion:f:12', '/files/old.png?sig=2', 'file:12', '2000-01-01T00:00:00Z')]],
        ];
        // Each download takes a step's whole window (its budget and the media grace), as a slow host would.
        $server = $this->server;
        $clock = static fn (): float => microtime(true) + 30.0 * (int) $server?->hits();
        [$runner, $id] = $this->job($records, ['file:11' => '/files/fresh.png', 'file:12' => '/files/other.png'], $clock);

        $first = $runner->step($id, 1.0);

        self::assertTrue($first->more);
        self::assertSame([[self::SECRET, 'file:11']], $this->calls(), 'the second refresh waits for the next step');
        self::assertSame([], self::postsFor('D2'));
        self::assertSame(1, (int) ($this->stored($id)['stats']['refreshes'] ?? 0), 'the count is kept for the next step');
        self::assertArrayHasKey('mediaCarried', $this->stored($id)['stats'], 'the record was deferred');

        for ($steps = 0; $steps < 8 && $runner->step($id, 1.0)->more; ++$steps) {
            // Stepped on, as the admin would.
        }
        $job = $runner->get($id);
        self::assertSame(['completed', 2], [$job['status'] ?? null, $job['counters']['created'] ?? null], (string) wp_json_encode($job));
        self::assertSame([[self::SECRET, 'file:11'], [self::SECRET, 'file:12']], $this->calls());
        self::assertSame([0, 1, 1], [
            $this->server?->hits('/files/old.png'),
            $this->server?->hits('/files/fresh.png'),
            $this->server?->hits('/files/other.png'),
        ]);
        self::assertSame(2, (int) ($this->stored($id)['stats']['refreshes'] ?? 0));
    }

    public function test_the_refresh_cap_counts_across_the_job(): void
    {
        [$runner, $id] = $this->job(
            [['sku' => 'C1', 'name' => 'Capped', 'Photos' => [$this->attachment('notion:f:13', '/files/old.png?sig=1', 'file:13', '2000-01-01T00:00:00Z')]]],
            ['file:13' => '/files/fresh.png'],
        );
        $jobs = Plugin::getInstance()->container()->get(JobRepository::class);
        $stats = $this->stored($id)['stats'];
        $stats['refreshes'] = AttachmentRefresher::MAX;
        $jobs->update($id, ['stats' => $stats]);

        for ($steps = 0; $steps < 8 && $runner->step($id, 30.0)->more; ++$steps) {
            // Stepped on.
        }

        $job = $runner->get($id);
        self::assertSame(1, $job['counters']['failed'] ?? null, (string) wp_json_encode($job));
        self::assertSame([], $this->calls(), 'past the cap nothing is asked');
        self::assertSame(
            'The server answered HTTP 403. ' . MediaImporter::EXPIRED_HINT,
            self::rows($id)[0]->errors[0]['message'] ?? null,
        );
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
     * An attachment object as the Notion connector writes it, its URL on the test server.
     *
     * @return array<string, string>
     */
    private function attachment(string $id, string $path, string $refresh, ?string $expiresAt = null): array
    {
        $attachment = ['id' => $id, 'url' => (string) $this->server?->url($path), 'refresh' => $refresh];

        return null === $expiresAt ? $attachment : $attachment + ['expiresAt' => $expiresAt];
    }

    /**
     * Fetches the records through a source of the refreshing kind and runs a real job over them to its end.
     *
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, string|null> $links Each refresh reference's fresh path on the test server (null for none,
     *                                          `throw` to throw, a URL with a scheme as it is).
     * @return array<string, mixed>
     */
    private function importAll(array $records, array $links): array
    {
        [$runner, $id] = $this->job($records, $links);
        for ($steps = 0; $steps < 20 && $runner->step($id, 30.0)->more; ++$steps) {
            // Stepped on.
        }

        return (array) $runner->get($id);
    }

    /**
     * A real job over the records, fetched through a source of the refreshing kind, and its runner: the plugin's, with
     * a media importer that reaches the test server and the source's refresher.
     *
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, string|null> $links
     * @param  (Closure(): float)|null     $clock
     * @return array{JobRunner, int}
     */
    private function job(array $records, array $links, ?Closure $clock = null): array
    {
        [$runner, $sourceId] = $this->prepare($records, $links, $clock);
        $id = $runner->create($this->templateId(), new JobSource(JobSource::SOURCE, $sourceId), ['origin' => 'cli']);

        return [$runner, $id];
    }

    /**
     * A source of the refreshing kind, fetched, whose records are `$records`, and a runner that refreshes through it.
     *
     * @param  list<array<string, mixed>>  $records
     * @param  array<string, string|null> $links
     * @param  (Closure(): float)|null     $clock
     * @return array{JobRunner, string}
     */
    private function prepare(array $records, array $links, ?Closure $clock = null): array
    {
        $this->provider = $this->provider($links, implode('', array_map(
            static fn (array $r): string => (string) wp_json_encode($r) . "\n",
            $records,
        )));
        $c = Plugin::getInstance()->container();
        $fetches = new FetchRunner(
            $c->get(SourceRepository::class),
            new ProviderRegistry(new UrlProvider(UrlGuard::forSite(), new WpHttpTransport()), [$this->provider]),
            $c->get(CredentialStore::class),
            $c->get(StagedFiles::class),
        );
        $sources = $c->get(SourceRepository::class);
        $name = 'Refresh source ' . wp_generate_password(8, false);
        $source = $sources->create([
            'name' => $name,
            'kind' => 'test-refresh',
            'config' => ['credentials' => ['token' => 'notion-test']],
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
        $journal = $c->get(Journal::class);
        $runner = new JobRunner(
            ...[
                ...$args,
                null,
                new MediaImporter(new UrlGuard(true), new WpHttpTransport(), $journal, $clock),
                null,
                static fn (string $sourceId, int $made): AttachmentRefresher => $fetches->refresher($sourceId, $made),
            ],
        );

        return [$runner, (string) $source['id']];
    }

    /**
     * A source provider of kind `test-refresh` whose fetch writes `$jsonl` and whose refresh answers from `$links`.
     *
     * @param  array<string, string|null> $links
     * @return SourceProviderInterface&RefreshesAttachments
     */
    private function provider(array $links, string $jsonl = ''): SourceProviderInterface
    {
        $server = $this->server;

        return new class ($links, $jsonl, $server) implements SourceProviderInterface, RefreshesAttachments {
            /** @var list<array{string, string}> */
            public array $calls = [];

            /**
             * @param array<string, string|null> $links
             */
            public function __construct(
                private readonly array $links,
                private readonly string $jsonl,
                private readonly ?MediaServer $server
            ) {
            }

            public function kind(): string
            {
                return 'test-refresh';
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                file_put_contents($in->partPath, $this->jsonl);

                return FetchStepResult::changed(new LastFetch(
                    LastFetch::iso($in->now()),
                    200,
                    null,
                    null,
                    hash('sha256', $this->jsonl),
                    strlen($this->jsonl),
                    '',
                ));
            }

            public function refreshAttachment(array $config, array $secrets, string $refresh): ?array
            {
                $this->calls[] = [(string) ($secrets['token'] ?? ''), $refresh];
                $link = $this->links[$refresh] ?? null;
                if ('throw' === $link) {
                    throw new RuntimeException('The licence is not active');
                }
                if (null === $link) {
                    return null;
                }

                return ['url' => str_contains($link, '://') ? $link : (string) $this->server?->url($link)];
            }
        };
    }

    /**
     * The test's template, saved once.
     */
    private function templateId(): string
    {
        return $this->templateId ??= $this->saveTemplate('Refresh ' . wp_generate_password(8, false), self::template());
    }

    /**
     * @return list<array{string, string}>
     */
    private function calls(): array
    {
        return null === $this->provider ? [] : $this->provider->calls; // @phpstan-ignore property.notFound
    }

    /**
     * @return array<string, mixed>
     */
    private function stored(int $id): array
    {
        return (array) Plugin::getInstance()->container()->get(JobRepository::class)->find($id);
    }
}
