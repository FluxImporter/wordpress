<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Sources;

use FluxImporter\Api\Endpoints\SourcesEndpoint;
use FluxImporter\Plugin;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\DescribesForm;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\FileFields;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Sources\Url\WpHttpTransport;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\WordPress\TestCase;
use WP_REST_Request;
use WP_REST_Response;

/**
 * A provider's `file` field on a real WordPress (connectors.md §2.8, §4.2, Wave 5 train 5B): `POST sources/files`
 * stages the upload in the plugin's protected folder, which the web server never serves; the provider reads it with
 * `FetchStepInput::file()`; and a source's upload goes when the source replaces it or is deleted.
 */
final class ProviderFileTest extends TestCase
{
    /** wp-env's web server, seen from its tests-cli container (the compose service's name). */
    private const WEB = 'http://tests-wordpress';

    private const KIND = 'test-wxr';

    /** @var list<string> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once ABSPATH . 'wp-admin/includes/file.php';
        // The site's REST routes, and the provider registry behind them, are built once per process, on first use.
        // Build them before this class's kind is registered, so they never have it, whichever test runs first.
        rest_get_server();
        add_filter(ProviderRegistry::FILTER, static fn (array $providers): array => array_merge($providers, [
            new class implements SourceProviderInterface, DescribesForm {
                public function kind(): string
                {
                    return ProviderFileTest::kind();
                }

                public function parseConfig(array $config): array
                {
                    return $config;
                }

                public function form(): array
                {
                    return [
                        'label'  => 'Test WXR',
                        'fields' => [['name' => 'file', 'label' => 'Export file', 'type' => 'file', 'accept' => ['.xml']]],
                    ];
                }

                public function fetchStep(FetchStepInput $in): FetchStepResult
                {
                    $body = (string) file_get_contents($in->file('file'));
                    file_put_contents($in->partPath, $body);

                    return FetchStepResult::changed(new LastFetch(
                        LastFetch::iso($in->now()),
                        200,
                        null,
                        null,
                        hash('sha256', $body),
                        strlen($body),
                        '',
                    ));
                }
            },
        ]));
    }

    protected function tearDown(): void
    {
        remove_all_filters(ProviderRegistry::FILTER);
        remove_all_filters('upload_size_limit');
        foreach ($this->cleanup as $file) {
            foreach ([$file, $file . '.json'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
        parent::tearDown();
    }

    public static function kind(): string
    {
        return self::KIND;
    }

    public function test_an_upload_is_staged_with_its_size_and_sha256_read_by_the_provider_and_never_served(): void
    {
        wp_set_current_user(1);
        $body = "<?xml version=\"1.0\"?>\n<rss><channel><item>do-not-serve</item></channel></rss>\n";

        $answer = $this->upload('flux-blog.WordPress.2026-12-01.xml', $body);

        self::assertSame(201, $answer->get_status(), (string) wp_json_encode($answer->get_data()));
        $value = $answer->get_data();
        self::assertSame(['uploadId', 'name', 'bytes', 'sha256'], array_keys($value));
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $value['uploadId']);
        self::assertSame('flux-blog.WordPress.2026-12-01.xml', $value['name']);
        self::assertSame(strlen($body), $value['bytes']);
        self::assertSame(hash('sha256', $body), $value['sha256']);
        $base = wp_upload_dir()['basedir'] . '/flux-importer/' . FileFields::FOLDER;
        $path = $base . '/' . $value['uploadId'];
        $this->cleanup[] = $path;
        self::assertSame($body, file_get_contents($path));
        self::assertStringContainsString('Require all denied', (string) file_get_contents($base . '/.htaccess'));
        self::assertFileExists($base . '/index.php');

        // The provider reads it as a source's file field, once saved.
        $row = $this->repository()->create(['name' => 'WXR', 'kind' => self::KIND, 'config' => ['file' => $value]]);
        self::assertIsArray($row);
        $outcome = $this->runner()->run((string) $row['id']);
        self::assertTrue($outcome->changed);
        self::assertSame(hash('sha256', $body), $outcome->fetch?->sha256);

        // The web server serves the uploads directory, so a refusal below is the deny rules' doing.
        $probe = wp_upload_dir()['basedir'] . '/flux-probe-' . wp_generate_password(12, false) . '.txt';
        file_put_contents($probe, 'served');
        $this->cleanup[] = $probe;
        self::assertSame(200, wp_remote_retrieve_response_code(wp_remote_get(self::url($probe))));
        foreach ([$path, $path . '.json', $base . '/'] as $file) {
            $got = wp_remote_get(self::url($file));
            self::assertContains(wp_remote_retrieve_response_code($got), [403, 404], $file);
            self::assertStringNotContainsString('do-not-serve', wp_remote_retrieve_body($got));
            self::assertStringNotContainsString($value['sha256'], wp_remote_retrieve_body($got));
        }
    }

    public function test_the_extension_is_checked_without_case_and_another_is_bad_config_with_nothing_staged(): void
    {
        wp_set_current_user(1);
        $before = $this->staged();

        $upper = $this->upload('EXPORT.XML', '<rss/>');
        self::assertSame(201, $upper->get_status());
        $this->cleanup[] = wp_upload_dir()['basedir'] . '/flux-importer/fields/' . $upper->get_data()['uploadId'];
        $before[] = $upper->get_data()['uploadId'];

        // A control or bidi character could make the dialog show another extension ("export\u{202E}lmx.php").
        foreach (['export.csv', 'export.xml.php', 'export', "report\u{202E}php.xml", "tab\t.xml"] as $name) {
            $answer = $this->upload($name, '<rss/>');
            self::assertSame(400, $answer->get_status(), $name);
            self::assertSame('BAD_CONFIG', $answer->get_data()['code'] ?? null, $name);
            self::assertSame('"file" takes a file whose name ends in .xml', $answer->get_data()['message'] ?? null);
        }
        $wrongField = $this->upload('export.xml', '<rss/>', 'other');
        self::assertSame('BAD_CONFIG', $wrongField->get_data()['code'] ?? null);
        self::assertEqualsCanonicalizing($before, $this->staged());
    }

    public function test_past_the_site_s_upload_limit_is_too_large_with_nothing_staged(): void
    {
        wp_set_current_user(1);
        add_filter('upload_size_limit', static fn (): int => 10);
        $before = $this->staged();

        $answer = $this->upload('export.xml', str_repeat('x', 11));

        self::assertSame(413, $answer->get_status());
        self::assertSame('TOO_LARGE', $answer->get_data()['code'] ?? null);
        self::assertSame($before, $this->staged());
        $fits = $this->upload('export.xml', str_repeat('x', 10));
        self::assertSame(201, $fits->get_status());
        $this->cleanup[] = wp_upload_dir()['basedir'] . '/flux-importer/fields/' . $fits->get_data()['uploadId'];

        // A body past post_max_size reaches PHP with no fields and no files: still TOO_LARGE, not "no such kind".
        $request = new WP_REST_Request('POST', '/flux-importer/v1/sources/files');
        $request->set_header('Content-Length', (string) (wp_convert_hr_to_bytes((string) ini_get('post_max_size')) + 1));
        $empty = $this->endpoint()->upload($request);
        self::assertInstanceOf(\WP_Error::class, $empty);
        self::assertSame(['TOO_LARGE', 413], [$empty->get_error_code(), $empty->get_error_data()['status'] ?? null]);

        // The kinds answer gives the dialog the limit.
        $kinds = $this->endpoint()->kinds()->get_data()['kinds'];
        $form = $kinds[array_search(self::KIND, array_column($kinds, 'kind'), true)]['form'];
        self::assertSame(['.xml'], $form['fields'][0]['accept']);
        self::assertSame(10, $form['fields'][0]['maxBytes']);
    }

    public function test_only_an_admin_with_the_rest_nonce_reaches_the_upload(): void
    {
        $subscriber = wp_insert_user([
            'user_login' => 'flux-files-' . wp_generate_password(6, false),
            'user_pass'  => wp_generate_password(),
            'role'       => 'subscriber',
        ]);
        self::assertIsInt($subscriber);
        $tmp = (string) wp_tempnam('flux-upload');
        file_put_contents($tmp, '<rss/>');
        $this->cleanup[] = $tmp;
        $request = static function (bool $nonce) use ($tmp): WP_REST_Request {
            $request = new WP_REST_Request('POST', '/flux-importer/v1/sources/files');
            $request->set_param('kind', self::KIND);
            $request->set_param('field', 'file');
            $request->set_file_params(['file' => ['name' => 'export.xml', 'tmp_name' => $tmp, 'size' => 6, 'error' => 0]]);
            if ($nonce) {
                $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
            }
            return $request;
        };

        foreach ([0 => [401, 'rest_forbidden'], $subscriber => [403, 'rest_forbidden']] as $user => [$status, $code]) {
            wp_set_current_user($user);
            $answer = rest_do_request($request(true));
            self::assertSame([$status, $code], [$answer->get_status(), $answer->get_data()['code'] ?? null]);
        }
        wp_set_current_user(1);
        $without = rest_do_request($request(false));
        self::assertSame([403, 'rest_cookie_invalid_nonce'], [$without->get_status(), $without->get_data()['code'] ?? null]);

        // With the nonce the handler runs (the site's own endpoint, built in setUp() before this test's kind was added,
        // answers that it has no such kind) ...
        $with = rest_do_request($request(true));
        self::assertSame([400, 'BAD_CONFIG'], [$with->get_status(), $with->get_data()['code'] ?? null]);
        self::assertStringContainsString('No source provider', $with->get_data()['message'] ?? '');
        // ... and, knowing the kind, refuses a file PHP didn't receive as an upload.
        $direct = $this->endpoint(false)->upload($request(true));
        $direct = $direct instanceof \WP_Error ? rest_convert_error_to_response($direct) : $direct;
        self::assertSame([400, 'upload_failed'], [$direct->get_status(), $direct->get_data()['code'] ?? null]);
        self::assertFileExists($tmp);
    }

    public function test_a_source_s_upload_goes_when_it_is_replaced_or_the_source_is_deleted(): void
    {
        wp_set_current_user(1);
        $first = $this->upload('one.xml', '<rss>1</rss>')->get_data();
        $second = $this->upload('two.xml', '<rss>2</rss>')->get_data();
        $dir = wp_upload_dir()['basedir'] . '/flux-importer/fields/';
        $this->cleanup[] = $dir . $first['uploadId'];
        $this->cleanup[] = $dir . $second['uploadId'];
        $endpoint = $this->endpoint();

        $create = new WP_REST_Request('POST', '/flux-importer/v1/sources');
        $create->set_header('Content-Type', 'application/json');
        $create->set_body((string) wp_json_encode(['name' => 'WXR', 'kind' => self::KIND, 'config' => ['file' => $first]]));
        $created = $endpoint->create($create);
        self::assertInstanceOf(WP_REST_Response::class, $created);
        $id = (string) $created->get_data()['id'];

        $update = new WP_REST_Request('PATCH', '/flux-importer/v1/sources/' . $id);
        $update->set_url_params(['id' => $id]);
        $update->set_header('Content-Type', 'application/json');
        $update->set_body((string) wp_json_encode(['config' => ['file' => $second]]));
        self::assertInstanceOf(WP_REST_Response::class, $endpoint->update($update));
        self::assertFileDoesNotExist($dir . $first['uploadId']);
        self::assertFileDoesNotExist($dir . $first['uploadId'] . '.json');
        self::assertFileExists($dir . $second['uploadId']);

        $delete = new WP_REST_Request('DELETE', '/flux-importer/v1/sources/' . $id);
        $delete->set_url_params(['id' => $id]);
        self::assertInstanceOf(WP_REST_Response::class, $endpoint->delete($delete));
        self::assertFileDoesNotExist($dir . $second['uploadId']);
        try {
            FileFields::pickerPath($second);
            self::fail('A deleted upload is refused');
        } catch (ProviderError $e) {
            self::assertSame(['BAD_CONFIG', 'Upload the file again'], [$e->errorCode, $e->getMessage()]);
        }
    }

    /**
     * Uploads `$body` as `$name` through the route's handler, the file moved as PHP would move a received upload.
     *
     * @return WP_REST_Response|\WP_Error
     */
    private function upload(string $name, string $body, string $field = 'file'): mixed
    {
        $tmp = (string) wp_tempnam('flux-upload');
        file_put_contents($tmp, $body);
        $this->cleanup[] = $tmp;
        $request = new WP_REST_Request('POST', '/flux-importer/v1/sources/files');
        $request->set_param('kind', self::KIND);
        $request->set_param('field', $field);
        $request->set_file_params(['file' => [
            'name'     => $name,
            'tmp_name' => $tmp,
            'size'     => strlen($body),
            'error'    => UPLOAD_ERR_OK,
        ]]);
        $answer = $this->endpoint()->upload($request);

        return $answer instanceof \WP_Error ? rest_convert_error_to_response($answer) : $answer;
    }

    /**
     * The endpoint, over this test's kind; it moves an upload with `rename()` unless told to keep the default mover
     * (`move_uploaded_file()`, which refuses a file PHP didn't receive).
     */
    private function endpoint(bool $rename = true): SourcesEndpoint
    {
        $c = Plugin::getInstance()->container();

        return new SourcesEndpoint(
            $this->repository(),
            $this->registry(),
            $c->get(CredentialStore::class),
            $this->runner(),
            $c->get(ScheduleRepository::class),
            new TemplateValidator(),
            $rename ? static fn (string $from, string $to): bool => rename($from, $to) : null,
        );
    }

    private function runner(): FetchRunner
    {
        return new FetchRunner(
            $this->repository(),
            $this->registry(),
            Plugin::getInstance()->container()->get(CredentialStore::class),
            StagedFiles::forSite(),
        );
    }

    private function registry(): ProviderRegistry
    {
        return ProviderRegistry::forSite(new UrlProvider(UrlGuard::forSite(), new WpHttpTransport()));
    }

    private function repository(): SourceRepository
    {
        return Plugin::getInstance()->container()->get(SourceRepository::class);
    }

    /**
     * The uploads staged now.
     *
     * @return list<string>
     */
    private function staged(): array
    {
        $dir = wp_upload_dir()['basedir'] . '/flux-importer/fields';

        return array_values(array_filter(
            is_dir($dir) ? (array) scandir($dir) : [],
            static fn (mixed $name): bool => is_string($name) && 1 === preg_match(FileFields::ID, $name),
        ));
    }

    private static function url(string $file): string
    {
        $uploads = wp_upload_dir();
        $path = (string) wp_parse_url($uploads['baseurl'], PHP_URL_PATH);

        return self::WEB . $path . substr($file, strlen($uploads['basedir']));
    }
}
