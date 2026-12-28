<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Security\CredentialStore;
use FluxImporter\Security\SecretBox;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Storage\Repositories\SourceRepository;
use RuntimeException;
use wpdb;

/**
 * The URL-source machinery wired as `Plugin` wires it, over the stub `wpdb`, a temporary uploads directory,
 * `FakeServer` and `FakeClock`. Host names resolve through `$hosts` (a public address by default).
 */
final class SourcesHarness
{
    public const PUBLIC_IP = '93.184.216.34';

    public readonly FakeClock $clock;

    public readonly FakeServer $server;

    public readonly SourceRepository $sources;

    public readonly StagedFiles $staged;

    public readonly CredentialStore $credentials;

    public readonly FetchRunner $runner;

    public readonly UrlGuard $guard;

    public readonly string $dir;

    /** @var array<string, list<string>> */
    public array $hosts = [];

    public int $resolverCalls = 0;

    /** With `$oauth`: the OAuth machinery the runner uses, a protocol registered. */
    public readonly ?OAuthHarness $oauth;

    /** @var list<float> The runner's waits for a step's `retryAt`. */
    public array $slept = [];

    public function __construct(
        public int $maxBytes = 1_000_000,
        public float $stepSeconds = 20.0,
        string $keyMaterial = 'test key material, at least 32 characters long',
        bool $allowPrivateNetwork = false,
        bool $oauth = false,
        array $providers = []
    ) {
        $this->dir = sys_get_temp_dir() . '/flux-sources-' . bin2hex(random_bytes(6));
        if (! mkdir($this->dir, 0700, true) && ! is_dir($this->dir)) {
            throw new RuntimeException('Could not create ' . $this->dir);
        }
        $this->clock = new FakeClock();
        $this->server = new FakeServer($this->clock);
        $this->oauth = $oauth ? new OAuthHarness(true, $this->clock) : null;
        $GLOBALS['wpdb'] = null === $this->oauth ? new wpdb() : $this->oauth->db;
        $this->sources = new SourceRepository($GLOBALS['wpdb']);
        $this->staged = new StagedFiles($this->dir . '/flux-importer');
        $this->credentials = null === $this->oauth
            ? new CredentialStore(static fn (): SecretBox => SecretBox::fromMaterial($keyMaterial))
            : $this->oauth->credentials;
        $this->guard = new UrlGuard($allowPrivateNetwork, function (string $host): array {
            $this->resolverCalls++;
            return $this->hosts[$host] ?? [self::PUBLIC_IP];
        });
        $this->runner = new FetchRunner(
            $this->sources,
            new ProviderRegistry(new UrlProvider($this->guard, $this->server), $providers),
            $this->credentials,
            $this->staged,
            $this->clock->reader(),
            fn (): float => $this->stepSeconds,
            fn (): int => $this->maxBytes,
            $this->oauth?->tokens,
            function (float $seconds): void {
                $this->slept[] = $seconds;
                $this->clock->advance($seconds);
            },
        );
    }

    /**
     * Saves a URL source and returns its id.
     */
    public function source(string $url, ?string $credential = null, string $name = 'Feed'): string
    {
        $row = $this->sources->create(array_filter([
            'name'       => $name,
            'url'        => $url,
            'credential' => $credential,
        ], static fn (?string $v): bool => null !== $v));
        if (null === $row) {
            throw new RuntimeException('The source was not saved');
        }

        return (string) $row['id'];
    }

    /**
     * @return array<string, mixed>
     */
    public function row(string $id): array
    {
        $row = $this->sources->find($id);
        if (null === $row) {
            throw new RuntimeException('No source ' . $id);
        }

        return $row;
    }

    public function stagedContent(string $stagedId): string
    {
        $path = $this->staged->path($stagedId);
        if (null === $path) {
            throw new RuntimeException('No staged file ' . $stagedId);
        }

        return (string) file_get_contents($path);
    }

    /**
     * @return list<string> The staged files' names.
     */
    public function stagedFiles(): array
    {
        return $this->files('staged');
    }

    /**
     * @return list<string> The part files' names.
     */
    public function partFiles(): array
    {
        return $this->files('parts');
    }

    public function cleanup(): void
    {
        $this->oauth?->cleanup();
        self::remove($this->dir);
    }

    /**
     * @return list<string>
     */
    private function files(string $dir): array
    {
        $found = glob($this->dir . '/flux-importer/' . $dir . '/*') ?: [];
        $names = array_map('basename', $found);

        // The folder's guard files (`PrivateFolder`) aren't staged files.
        return array_values(array_filter($names, static fn (string $n): bool => ! in_array($n, ['index.php', 'web.config'], true)));
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ('.' !== $entry && '..' !== $entry) {
                    self::remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }
}
