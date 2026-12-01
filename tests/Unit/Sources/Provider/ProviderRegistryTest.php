<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Provider;

use Closure;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\SecretBox;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Tests\Support\FakeServer;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Other source kinds (spec U22): the filter that adds them, and the runner's checks on what they return.
 */
final class ProviderRegistryTest extends TestCase
{
    private SourcesHarness $h;

    protected function setUp(): void
    {
        $this->h = new SourcesHarness();
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    public function test_the_filter_adds_providers_and_skips_bad_ones(): void
    {
        $ftp = self::provider('ftp', static fn () => FetchStepResult::more([]));
        $GLOBALS['wp_test_filters'][ProviderRegistry::FILTER] = static fn (array $providers): array => array_merge($providers, [
            $ftp,
            self::provider('url', static fn () => FetchStepResult::more([])),
            self::provider('Bad Kind', static fn () => FetchStepResult::more([])),
            self::provider("sftp\n", static fn () => FetchStepResult::more([])),
            self::provider('ftp', static fn () => FetchStepResult::more([])),
            'not a provider',
        ]);

        $registry = ProviderRegistry::forSite(new UrlProvider(new UrlGuard(false), new FakeServer($this->h->clock)));

        self::assertSame(['url', 'ftp'], $registry->kinds());
        self::assertSame($ftp, $registry->get('ftp'));
        self::assertInstanceOf(UrlProvider::class, $registry->get('url'));
        self::assertNull($registry->get('sftp'));
        self::assertNull($registry->get("sftp\n"));
        self::assertCount(5, $GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? []);
    }

    public function test_a_provider_gets_its_secrets_and_its_staged_file_is_checked(): void
    {
        $this->h->credentials->set('ftp-password', 'pa55word', 'secret');
        $seen = null;
        $provider = self::provider('ftp', static function (FetchStepInput $in) use (&$seen): FetchStepResult {
            $seen = $in;
            file_put_contents($in->partPath, "a,b\n");
            return FetchStepResult::changed(new LastFetch(
                LastFetch::iso($in->now()),
                200,
                null,
                null,
                hash('sha256', "a,b\n"),
                4,
                '',
                null,
                ['path' => '/exports/a.csv', 'size' => 4, 'mtime' => 1_700_000_000],
            ));
        });
        $id = $this->providerSource($provider, ['host' => 'files.example.com', 'credentials' => ['password' => 'ftp-password']]);

        $outcome = $this->runner($provider)->run($id);

        self::assertInstanceOf(FetchStepInput::class, $seen);
        self::assertSame(['password' => 'pa55word'], $seen->secrets);
        self::assertSame('files.example.com', $seen->config['host']);
        self::assertTrue($outcome->changed);
        self::assertSame("a,b\n", $this->h->stagedContent((string) $outcome->fetch?->stagedId));
        self::assertSame(['path' => '/exports/a.csv', 'size' => 4, 'mtime' => 1_700_000_000], $this->h->row($id)['lastFetch']?->state);
    }

    public function test_a_result_that_does_not_match_its_file_is_provider_bad_result(): void
    {
        $provider = self::provider('ftp', static function (FetchStepInput $in): FetchStepResult {
            file_put_contents($in->partPath, 'abc');
            return FetchStepResult::changed(new LastFetch('t', 200, null, null, str_repeat('0', 64), 3, ''));
        });
        $id = $this->providerSource($provider, []);

        $error = $this->failure($this->runner($provider), $id);

        self::assertSame('PROVIDER_BAD_RESULT', $error->errorCode);
        self::assertSame(503, $error->httpStatus);
        self::assertSame([], $this->h->stagedFiles());
        self::assertSame([], $this->h->partFiles());
    }

    public function test_any_other_error_is_provider_failed_without_its_message(): void
    {
        $provider = self::provider('ftp', static function (): FetchStepResult {
            throw new RuntimeException('login failed for pa55word');
        });
        $id = $this->providerSource($provider, []);

        $error = $this->failure($this->runner($provider), $id);

        self::assertSame('PROVIDER_FAILED', $error->errorCode);
        self::assertSame('The source provider failed', $error->getMessage());
        self::assertStringNotContainsString('pa55word', (string) json_encode($this->h->row($id)['lastError']));
    }

    public function test_a_kind_with_no_provider_is_provider_missing(): void
    {
        $provider = self::provider('ftp', static fn () => FetchStepResult::more([]));
        $id = $this->providerSource($provider, []);

        $error = $this->failure($this->h->runner, $id);

        self::assertSame('PROVIDER_MISSING', $error->errorCode);
        self::assertSame(409, $error->httpStatus);
    }

    public function test_a_deleted_credential_is_credential_missing(): void
    {
        $this->h->credentials->set('gone', 'x', 'secret');
        $provider = self::provider('ftp', static fn () => FetchStepResult::more([]));
        $id = $this->providerSource($provider, ['credentials' => ['password' => 'gone']]);
        $this->h->credentials->delete('gone');

        $error = $this->failure($this->runner($provider), $id);

        self::assertSame('CREDENTIAL_MISSING', $error->errorCode);
        self::assertSame('Credential "gone" does not exist', $error->getMessage());
    }

    /**
     * @param Closure(FetchStepInput): FetchStepResult $step
     */
    private static function provider(string $kind, Closure $step): SourceProviderInterface
    {
        return new class ($kind, $step) implements SourceProviderInterface {
            public function __construct(private readonly string $kind, private readonly Closure $step)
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
                return ($this->step)($in);
            }
        };
    }

    /**
     * @param array<string, mixed> $config
     */
    private function providerSource(SourceProviderInterface $provider, array $config): string
    {
        $row = $this->h->sources->create(['name' => 'Files', 'kind' => $provider->kind(), 'config' => $config]);
        self::assertIsArray($row);

        return (string) $row['id'];
    }

    private function runner(SourceProviderInterface $provider): FetchRunner
    {
        return new FetchRunner(
            $this->h->sources,
            new ProviderRegistry(new UrlProvider(new UrlGuard(false), $this->h->server), [$provider]),
            new CredentialStore(static fn (): SecretBox => SecretBox::fromMaterial('test key material, at least 32 characters long')),
            $this->h->staged,
            $this->h->clock->reader(),
            static fn (): float => 20.0,
            static fn (): int => 1000,
        );
    }

    private function failure(FetchRunner $runner, string $id): ProviderError
    {
        try {
            $runner->run($id);
        } catch (ProviderError $e) {
            return $e;
        }
        self::fail('The fetch should have failed');
    }
}
