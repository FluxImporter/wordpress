<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Media;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Jobs\JobRunner;
use FluxImporter\Jobs\Journal;
use FluxImporter\Media\AttachmentRefresher;
use FluxImporter\Media\DownloadAuthoriser;
use FluxImporter\Media\MediaDeferred;
use FluxImporter\Media\MediaImporter;
use FluxImporter\Media\RecordMedia;
use FluxImporter\Plugin;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\OAuthProtocols;
use FluxImporter\Security\OAuthTokenStore;
use FluxImporter\Security\SecretBox;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\RefreshesAttachments;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Provider\SuppliesDownloadHeaders;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Tests\Support\DownloadServer;
use FluxImporter\Tests\Support\FakeClock;
use FluxImporter\Tests\Support\FakeTimeLimitedOAuthProtocol;
use FluxImporter\Tests\WordPress\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Every case of `tests/Fixtures/shared/download-auth/cases.json` (template-format.md §12.3, connectors.md §3.6;
 * the folder's README gives the format) through `Media\MediaImporter`, as a job's step runs it: each attachment is one
 * record mapped by the template engine (an `image` mapping, or an `<img>` in a `portableText` HTML mapping), looked up
 * and downloaded through `RecordMedia`, with the step's refresher and authoriser built by `FetchRunner` over a saved
 * source of the case's provider. The download server is `DownloadServer`, whose `elapsedMs` moves the step's wall and
 * steady clocks; a `"token-source"` answer comes from a real `OAuthTokenSource` the authoriser built.
 *
 * A WordPress job reads one source (`sourceRef`), the source its data comes from, so a `feedSource` case's job reads
 * the feed source, whose provider answers the hook; the other provider is never built.
 */
final class DownloadAuthCasesTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../Fixtures/shared/download-auth/cases.json';

    private const KEY = 'test key material, at least 32 characters long';

    private const JOB_ID = 4242;

    /** @var list<string> */
    private array $problems = [];

    private int $hookCalls = 0;

    private int $refreshCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        try {
            MediaImporterTest::deleteImported();
            OAuthProtocols::clear();
        } finally {
            parent::tearDown();
        }
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function cases(): array
    {
        $cases = JsonValue::decode((string) file_get_contents(self::FIXTURE));
        self::assertIsArray($cases);
        $rows = [];
        foreach ($cases as $case) {
            $rows[(string) $case['name']] = [$case];
        }

        return $rows;
    }

    public function test_the_fixture_has_every_case_the_readme_names(): void
    {
        $readme = (string) file_get_contents(dirname(self::FIXTURE) . '/README.md');
        $listed = substr($readme, (int) strpos($readme, '## The cases'), (int) strpos($readme, '## The check') - (int) strpos($readme, '## The cases'));
        preg_match_all('/`([a-z0-9-]+)`/', $listed, $m);
        $names = array_keys(self::cases());
        sort($names);
        $named = array_values(array_unique($m[1]));
        sort($named);

        self::assertSame($named, $names);
        self::assertCount(51, $names);
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function test_download_auth_case(array $case): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'flux-test-log-');
        $previousLog = ini_set('error_log', $log);
        $lock = null;
        try {
            $this->run1($case, $lock);
        } finally {
            ini_set('error_log', false === $previousLog ? '' : $previousLog);
            $logged = (string) file_get_contents($log);
            unlink($log);
        }
        self::assertStringNotContainsString('test-download-token', $logged, 'a logged line');
    }

    /**
     * @param array<string, mixed>                       $case
     * @param array{token: string, deadline: float}|null $lock
     */
    private function run1(array $case, ?array &$lock): void
    {
        global $wpdb;
        $expected = $case['expected'];
        $job = is_array($case['job'] ?? null) ? $case['job'] : [];
        $kind = (string) ($job['kind'] ?? 'source');
        $dryRun = true === ($job['dryRun'] ?? false);
        $clock = $case['clock'] ?? [];

        // The step's clocks: the wall clock from the case's `now`, a steady one beside it; both move only by a
        // response's `elapsedMs`.
        $wall = new FakeClock((float) strtotime((string) $case['now']));
        $steady = new FakeClock(1000.0);
        $elapse = static function (float $seconds) use ($wall, $steady): void {
            $wall->advance($seconds);
            $steady->advance($seconds);
        };
        $stopAt = isset($clock['leaseLeftMs'])
            ? $wall->now + $clock['leaseLeftMs'] / 1000 - JobRunner::LEASE_MARGIN_SECONDS
            : $wall->now + 3600.0;
        $steadyDeadline = $steady->now + (isset($clock['mediaLeftMs']) ? $clock['mediaLeftMs'] / 1000 : 3600.0);

        // The token source's credential, its stored token, and the protocol a newer Flux Importer Pro registers.
        $protocol = new FakeTimeLimitedOAuthProtocol();
        OAuthProtocols::register($protocol);
        $box = static fn (): SecretBox => SecretBox::fromMaterial(self::KEY);
        $store = new OAuthTokenStore($wpdb, $box, $wall->reader());
        $credentials = new CredentialStore($box, $store);
        $config = [];
        $credentialName = 'dl-oauth-' . strtolower(wp_generate_password(8, false));
        if (is_array($case['tokenSource'] ?? null)) {
            $ts = $case['tokenSource'];
            $credentials->setOAuth($credentialName, CredentialStore::OAUTH_CODE, [
                'authorizeUrl' => 'https://auth.example.com/oauth/authorize',
                'tokenUrl' => 'https://auth.example.com/oauth/token',
                'clientId' => 'test-download-client-not-real',
            ], 'test-download-client-secret-not-real');
            $identity = (string) $store->identity($credentialName);
            $store->withLock($credentialName, static fn (float $deadline): string => $store->write($credentialName, [
                'accessToken' => (string) $ts['accessToken'],
                'refreshToken' => 'test-download-token-refresh',
                'expiresAt' => (int) strtotime((string) $ts['expiresAt']),
            ], $identity, $deadline));
            $protocol->onRefresh = static fn (): array => [
                'accessToken' => (string) $ts['refreshTo'],
                'expiresAt' => (int) $wall->now + 3600,
            ];
            if (true === ($ts['lockHeld'] ?? false)) {
                // Another request holds the credential's refresh lock for the whole step.
                $lock = $store->tryLock($credentialName);
                self::assertNotNull($lock);
            }
            $config = ['credentials' => ['credential' => $credentialName]];
        }

        // The provider: with the hook when the case lists one, always able to refresh.
        $hooks = array_key_exists('hook', $case) ? (array) $case['hook'] : null;
        $refreshes = is_array($case['refresh'] ?? null) ? $case['refresh'] : [];
        $provider = $this->provider($hooks, $refreshes, (string) $case['name']);
        $c = Plugin::getInstance()->container();
        $sources = $c->get(SourceRepository::class);
        $fetches = new FetchRunner(
            $sources,
            new ProviderRegistry(new UrlProvider(UrlGuard::forSite(), new \FluxImporter\Sources\Url\WpHttpTransport()), [$provider]),
            $credentials,
            $c->get(StagedFiles::class),
            $wall->reader(),
            null,
            null,
            $store,
        );
        $source = $sources->create([
            'name' => 'Download auth ' . wp_generate_password(8, false),
            'kind' => $provider->kind(),
            'config' => $config,
        ]);
        self::assertIsArray($source);

        $server = new DownloadServer(array_values((array) $case['responses']), $elapse);
        $resolver = static fn (string $host): array => ['93.184.216.34'];
        $importer = new MediaImporter(new UrlGuard(false, $resolver), $server, new Journal($wpdb), $wall->reader(), $steady->reader());
        $media = $importer->session(self::JOB_ID, false, 1, (int) wp_max_upload_size(), $stopAt, $dryRun, $steadyDeadline);
        // As `JobRunner` builds them: only a real run of a job that reads a source.
        if ('upload' !== $kind && ! $dryRun) {
            if ('url' === $kind) {
                // The free URL source: no hook, no refresh.
                $url = new UrlProvider(UrlGuard::forSite(), new \FluxImporter\Sources\Url\WpHttpTransport());
                $media->refreshWith(AttachmentRefresher::forJob($url, [], []));
                $media->authoriseWith(DownloadAuthoriser::forJob($url, [], [], static fn (float $d): array => [], $wall->reader(), $stopAt, $stopAt));
            } else {
                $media->refreshWith($fetches->refresher((string) $source['id']));
                $mediaLeft = $steadyDeadline - $steady->now;
                $media->authoriseWith($fetches->authoriser(
                    (string) $source['id'],
                    $wall->reader(),
                    min($stopAt, $wall->now + $mediaLeft),
                    $stopAt,
                ));
            }
        }

        $fields = [];
        $messages = [];
        foreach ((array) $case['attachments'] as $seq => $attachment) {
            [$template, $value] = self::record($attachment);
            if (true === ($attachment['mapHit'] ?? false) || true === ($attachment['refreshHit'] ?? false)) {
                self::mapped($attachment);
            }
            $mapped = (new TemplateEngine())->map($template, JsonValue::decode(JsonValue::encode(['k' => (string) $seq, 'v' => $value])), new MapContext());
            self::assertSame([], $mapped->errors, (string) wp_json_encode($mapped->errors));
            $files = RecordMedia::of($template, $mapped);
            self::assertNotNull($files);
            $media->at((int) $seq);
            $files->lookup($media, $dryRun);
            if ($dryRun) {
                continue;
            }
            try {
                if ($files->waiting()) {
                    $files->obtain($media, 0);
                }
            } catch (MediaDeferred $e) {
                $messages[] = $e->getMessage() . ' ' . (string) wp_json_encode($e->failed);
                $fields[] = ['id' => $attachment['id'], 'deferred' => true];
                // The step ends before the record: nothing after it is downloaded.
                break;
            }
            foreach ([...$mapped->errors, ...$mapped->warnings] as $issue) {
                $messages[] = (string) wp_json_encode($issue);
            }
            $field = array_key_exists('f', $mapped->media) ? $mapped->media['f'] : null;
            $error = $mapped->errors[0] ?? null;
            if (null !== $error) {
                $fields[] = ['id' => $attachment['id'], 'error' => $error['code'], 'message' => $error['message']];
            } elseif (is_int($field) || (true === ($attachment['html'] ?? false) && str_contains((string) $mapped->fields['f'], 'wp-image-'))) {
                $fields[] = ['id' => $attachment['id'], 'media' => true];
            } else {
                $fields[] = ['id' => $attachment['id'], 'unexpected' => $mapped->media + ['html' => $mapped->fields['f'] ?? null]];
            }
            if (true === ($attachment['html'] ?? false)) {
                self::assertStringNotContainsString('data-flux-', (string) $mapped->fields['f']);
            }
        }
        if (null !== $lock) {
            $store->release($credentialName, $lock['token']);
            $lock = null;
        }

        self::assertSame([], $this->problems, 'the hook and refresh calls');
        self::assertSame([], $server->unexpected, 'a request no response was listed for');
        self::assertSame(
            $expected['requests'],
            array_map(static fn (array $r): array => ['url' => $r['url'], 'authorization' => $r['authorization']], $server->requests),
            'the requests',
        );
        self::assertSame($expected['hookCalls'], $this->hookCalls, 'hookCalls');
        self::assertSame($expected['refreshCalls'] ?? 0, $this->refreshCalls, 'refreshCalls');
        $tokenRequests = $protocol->calls['refresh'] + $protocol->calls['refreshWithin']
            + $protocol->calls['clientCredentials'] + $protocol->calls['clientCredentialsWithin'];
        self::assertSame($expected['tokenRequests'] ?? 0, $tokenRequests, 'tokenRequests');
        if ($tokenRequests > 0) {
            self::assertSame(['refreshWithin 15'], array_unique($protocol->log), 'a header call\'s token request, bounded');
        }

        self::assertCount(count($expected['fields']), $fields, (string) wp_json_encode($fields));
        foreach ($expected['fields'] as $i => $want) {
            $got = $fields[$i];
            self::assertSame($want['id'], $got['id']);
            if (isset($want['error'])) {
                self::assertSame($want['error'], $got['error'] ?? null, (string) wp_json_encode($got));
                self::assertStringContainsString($want['messageIncludes'], (string) $got['message']);
                if (isset($want['messageExcludes'])) {
                    self::assertStringNotContainsString($want['messageExcludes'], (string) $got['message']);
                }
                continue;
            }
            unset($got['id']);
            $wanted = $want;
            unset($wanted['id']);
            self::assertSame($wanted, $got, (string) wp_json_encode($got));
        }

        // Nothing of a header, a stored token or a thrown error's message leaves the authoriser.
        foreach ($messages as $message) {
            self::assertStringNotContainsString('test-download-token', $message);
        }
        $meta = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_value LIKE %s",
            '%' . $wpdb->esc_like('test-download-token') . '%',
        ));
        self::assertSame('0', (string) $meta, 'the media map and the post meta');
        $posts = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_content LIKE %s OR guid LIKE %s",
            '%' . $wpdb->esc_like('test-download-token') . '%',
            '%' . $wpdb->esc_like('test-download-token') . '%',
        ));
        self::assertSame('0', (string) $posts, 'the attachments');
    }

    /**
     * The template and value of one attachment's record: an `image` mapping of the attachment object (with
     * `refresh: true` for a `refreshHit`), or a `portableText` HTML mapping whose `<img>` carries it.
     *
     * @param  array<string, mixed> $attachment
     * @return array{Template, mixed}
     */
    private static function record(array $attachment): array
    {
        $html = true === ($attachment['html'] ?? false);
        $mapping = $html
            ? ['type' => 'portableText', 'from' => 'v', 'format' => 'html', 'imageErrors' => 'fail']
            : ['type' => 'image', 'from' => 'v'] + (true === ($attachment['refreshHit'] ?? false) ? ['refresh' => true] : []);
        $template = Template::fromValidated([
            'version' => 1,
            'target' => ['entity' => 'post', 'postType' => 'post'],
            'key' => ['from' => 'k'],
            'fields' => ['f' => $mapping],
        ]);
        if (! $html) {
            return [$template, array_intersect_key($attachment, array_flip(['id', 'url', 'auth', 'expiresAt', 'refresh']))];
        }
        $attributes = ['data-flux-attachment-id' => $attachment['id']];
        if (array_key_exists('auth', $attachment)) {
            $attributes['data-flux-attachment-auth'] = is_string($attachment['auth']) ? $attachment['auth'] : (string) wp_json_encode($attachment['auth']);
        }
        if (isset($attachment['refresh'])) {
            $attributes['data-flux-attachment-ref'] = $attachment['refresh'];
        }
        if (isset($attachment['expiresAt'])) {
            $attributes['data-flux-attachment-expires'] = $attachment['expiresAt'];
        }
        $attributes['src'] = $attachment['url'];
        $tag = '<img';
        foreach ($attributes as $name => $value) {
            $tag .= sprintf(' %s="%s"', $name, esc_attr((string) $value));
        }

        return [$template, '<p>' . $tag . '></p>'];
    }

    /**
     * The attachment's media key already in the media map, as a ready item of an earlier job (a `refreshHit`'s row
     * with the etag `"fixture-v1"`).
     *
     * @param array<string, mixed> $attachment
     */
    private static function mapped(array $attachment): void
    {
        $id = wp_insert_attachment([
            'post_mime_type' => 'image/png',
            'post_title' => 'Mapped ' . $attachment['id'],
            'post_status' => 'inherit',
            'post_author' => 1,
        ], '', 0, true);
        self::assertIsInt($id);
        $key = 'a' . hash('sha256', (string) $attachment['id']);
        update_post_meta($id, MediaImporter::META_SHA256, hash('sha256', 'mapped ' . $attachment['id']));
        add_post_meta($id, MediaImporter::META_MEDIA_KEY, $key);
        $row = ['url' => $attachment['url'], 'jobId' => 1, 'fetchedAt' => '2026-12-28T12:00:00Z', 'lastModified' => null];
        $row['etag'] = true === ($attachment['refreshHit'] ?? false) ? '"fixture-v1"' : null;
        update_post_meta($id, MediaImporter::META_MEDIA_PREFIX . $key, wp_slash($row));
    }

    /**
     * The case's provider: it answers `$hooks` in order (null: it has no hook), checking each call's origin and
     * `fresh`, and `$refreshes` in order.
     *
     * @param list<array<string, mixed>>|null        $hooks
     * @param list<array<string, mixed>|null>        $refreshes
     */
    private function provider(?array $hooks, array $refreshes, string $name): SourceProviderInterface
    {
        $test = $this;
        $kind = 'test-download-auth-' . substr(md5($name), 0, 8);
        if (null === $hooks) {
            return new class ($test, $kind, $refreshes) implements SourceProviderInterface, RefreshesAttachments {
                /**
                 * @param list<array<string, mixed>|null> $refreshes
                 */
                public function __construct(private readonly DownloadAuthCasesTest $test, private readonly string $kind, private array $refreshes)
                {
                }

                public function kind(): string
                {
                    return $this->kind;
                }

                public function parseConfig(array $config): array
                {
                    return $config;
                }

                public function fetchStep(FetchStepInput $in): FetchStepResult
                {
                    throw new RuntimeException('not fetched here');
                }

                public function refreshAttachment(array $config, array $secrets, string $refresh): ?array
                {
                    return $this->test->refreshed($this->refreshes);
                }
            };
        }

        return new class ($test, $kind, $hooks, $refreshes) implements SourceProviderInterface, RefreshesAttachments, SuppliesDownloadHeaders {
            /**
             * @param list<array<string, mixed>>      $hooks
             * @param list<array<string, mixed>|null> $refreshes
             */
            public function __construct(
                private readonly DownloadAuthCasesTest $test,
                private readonly string $kind,
                private array $hooks,
                private array $refreshes
            ) {
            }

            public function kind(): string
            {
                return $this->kind;
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                throw new RuntimeException('not fetched here');
            }

            public function refreshAttachment(array $config, array $secrets, string $refresh): ?array
            {
                return $this->test->refreshed($this->refreshes);
            }

            public function downloadHeaders(array $config, array $secrets, array $tokens, string $origin, bool $fresh = false): ?array
            {
                return $this->test->hooked($this->hooks, $tokens, $origin, $fresh);
            }
        };
    }

    /**
     * The provider's next `downloadHeaders` answer.
     *
     * @param list<array<string, mixed>>                                      $hooks
     * @param array<string, \FluxImporter\Sources\Provider\TokenSource>       $tokens
     * @return array<string, mixed>|null
     * @internal
     */
    public function hooked(array &$hooks, array $tokens, string $origin, bool $fresh): ?array
    {
        ++$this->hookCalls;
        $entry = array_shift($hooks);
        if (null === $entry) {
            $this->problems[] = sprintf('call %d for %s past the end of the list', $this->hookCalls, $origin);
            return null;
        }
        if ($entry['origin'] !== $origin || $entry['fresh'] !== $fresh) {
            $this->problems[] = sprintf('call %d asked for %s (fresh %s), not %s (fresh %s)', $this->hookCalls, $origin, var_export($fresh, true), $entry['origin'], var_export($entry['fresh'], true));
        }
        $answer = $entry['answer'];
        if ('throws' === $answer) {
            throw new RuntimeException('token request refused for test-download-token-9');
        }
        if ('waiting' === $answer) {
            throw new ProviderError('CONNECT_FAILED', 'token lock held for test-download-token-9', 503, null, null, null, microtime(true) + 2);
        }
        if ('token-source' === $answer) {
            // A Pro connector lets the token source's busy and too-late errors through unchanged.
            $source = $tokens['credential'];
            if ($fresh) {
                $source->invalidate();
            }
            return ['authorization' => 'Bearer ' . $source->get()];
        }

        return is_array($answer) ? $answer : null;
    }

    /**
     * The provider's next `refreshAttachment` answer.
     *
     * @param  list<array<string, mixed>|null> $refreshes
     * @return array{url: string, expiresAt?: string}|null
     * @internal
     */
    public function refreshed(array &$refreshes): ?array
    {
        ++$this->refreshCalls;
        if ([] === $refreshes) {
            $this->problems[] = sprintf('refresh %d past the end of the list', $this->refreshCalls);
            return null;
        }
        $answer = array_shift($refreshes);

        return is_array($answer) ? $answer : null; // @phpstan-ignore return.type
    }
}
