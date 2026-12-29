<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Media;

use Closure;
use FluxImporter\Media\DownloadAuthoriser;
use FluxImporter\Security\OAuthTokenStore;
use FluxImporter\Security\ResolvedUrl;
use FluxImporter\Security\SecretBox;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Provider\SuppliesDownloadHeaders;
use FluxImporter\Sources\Provider\TokenSource;
use FluxImporter\Security\OAuthTokenSource;
use FluxImporter\Tests\Support\FakeClock;
use FluxImporter\Tests\Support\FakeOAuthProtocol;
use FluxImporter\Tests\Support\FakeTimeLimitedOAuthProtocol;
use FluxImporter\Tests\Support\OAuthHarness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The step's download authoriser (template-format.md §12.3, connectors.md §3.6, Wave 7): one call per origin, the
 * cache and its reuse lead, the fresh re-ask and refusals, the cap, the well-formed values, the origins, the token
 * sources' deadlines and allowance, and the token errors that defer instead of being cached.
 */
final class DownloadAuthoriserTest extends TestCase
{
    private const T1 = 'Bearer test-download-token-1';

    private const T2 = 'Bearer test-download-token-2';

    private FakeClock $clock;

    /** @var list<array{origin: string, fresh: bool, tokens: array<string, TokenSource>}> */
    private array $calls = [];

    /** @var list<float> Each header call's token deadline. */
    private array $deadlines = [];

    /** @var list<mixed> */
    private array $answers = [];

    private ?OAuthHarness $h = null;

    protected function setUp(): void
    {
        $this->clock = new FakeClock(1_798_545_600.0);
    }

    protected function tearDown(): void
    {
        $this->h?->cleanup();
    }

    public function test_a_provider_without_the_hook_is_never_asked(): void
    {
        $auth = DownloadAuthoriser::forJob($this->plainProvider(), [], [], $this->tokens(), $this->clock->reader(), 0.0, 0.0);

        self::assertFalse($auth->active());
        self::assertFalse($auth->wouldCall('https://pim.example.com/1.jpg'));
        self::assertNull($auth->headerFor('https://pim.example.com/1.jpg'));
        self::assertFalse(DownloadAuthoriser::forJob(null, [], [], $this->tokens(), $this->clock->reader(), 0.0, 0.0)->active());
        self::assertFalse(DownloadAuthoriser::none()->active());
    }

    public function test_one_call_per_origin_with_the_config_secrets_and_origin(): void
    {
        $this->answers = [['authorization' => self::T1], ['authorization' => self::T2]];
        $provider = $this->provider();
        $auth = DownloadAuthoriser::forJob($provider, ['base' => 'x'], ['password' => 's'], $this->tokens(), $this->clock->reader(), $this->clock->now + 60, $this->clock->now + 600);

        self::assertTrue($auth->wouldCall('https://pim.example.com/1.jpg'));
        self::assertSame(self::T1, $auth->headerFor('https://pim.example.com/1.jpg'));
        self::assertFalse($auth->wouldCall('https://PIM.example.com:443/2.jpg'));
        self::assertSame(self::T1, $auth->headerFor('https://PIM.example.com:443/2.jpg'));
        self::assertSame(self::T2, $auth->headerFor('https://pim.example.com:8443/3.jpg'));
        self::assertSame(
            [['https://pim.example.com', false], ['https://pim.example.com:8443', false]],
            array_map(static fn (array $c): array => [$c['origin'], $c['fresh']], $this->calls),
        );
        self::assertSame([[['base' => 'x'], ['password' => 's']]], array_unique($provider->inputs, SORT_REGULAR)); // @phpstan-ignore property.notFound
    }

    public function test_null_a_thrown_error_and_a_malformed_answer_are_each_cached_as_null(): void
    {
        $this->answers = [null, new RuntimeException('token request refused for test-download-token-9'), ['authorization' => 12345]];
        $auth = $this->authoriser();

        foreach (['https://a.example.com', 'https://b.example.com', 'https://c.example.com'] as $origin) {
            self::assertNull($auth->headerFor($origin . '/1.jpg'));
            self::assertNull($auth->headerFor($origin . '/2.jpg'));
            self::assertFalse($auth->wouldCall($origin . '/3.jpg'));
        }
        self::assertCount(3, $this->calls);
    }

    public function test_a_fresh_ask_bypasses_the_cache_once_per_origin(): void
    {
        $this->answers = [['authorization' => self::T1], ['authorization' => self::T2]];
        $auth = $this->authoriser();

        self::assertSame(self::T1, $auth->headerFor('https://pim.example.com/1.jpg'));
        self::assertTrue($auth->wouldCall('https://pim.example.com/1.jpg', true));
        self::assertSame(self::T2, $auth->headerFor('https://pim.example.com/1.jpg', true));
        self::assertSame(self::T2, $auth->headerFor('https://pim.example.com/2.jpg'), 'the fresh header is cached');
        self::assertFalse($auth->wouldCall('https://pim.example.com/2.jpg', true));

        // A second re-ask refuses the origin, without a call.
        self::assertNull($auth->headerFor('https://pim.example.com/2.jpg', true));
        self::assertTrue($auth->isRefused('https://pim.example.com/3.jpg'));
        self::assertNull($auth->headerFor('https://pim.example.com/3.jpg'));
        self::assertSame([false, true], array_column($this->calls, 'fresh'));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function failedFreshAnswers(): array
    {
        return [
            'null' => [null],
            'a thrown error' => [new RuntimeException('token request refused for test-download-token-9')],
            'a malformed answer' => [['authorization' => "Bearer test-download-token-2\r\n"]],
        ];
    }

    #[DataProvider('failedFreshAnswers')]
    public function test_a_fresh_ask_that_fails_refuses_the_origin(mixed $answer): void
    {
        $this->answers = [['authorization' => self::T1], $answer];
        $auth = $this->authoriser();

        self::assertSame(self::T1, $auth->headerFor('https://pim.example.com/1.jpg'));
        self::assertNull($auth->headerFor('https://pim.example.com/1.jpg', true));
        self::assertTrue($auth->isRefused('https://pim.example.com/2.jpg'));
        self::assertFalse($auth->isRefused('https://pim.example.com:8443/2.jpg'));
        self::assertFalse($auth->wouldCall('https://pim.example.com/2.jpg'));
    }

    public function test_refuse_marks_the_origin_for_the_step(): void
    {
        $this->answers = [['authorization' => self::T1]];
        $auth = $this->authoriser();
        $auth->headerFor('https://pim.example.com/1.jpg');

        $auth->refuse('https://PIM.example.com/other.jpg');

        self::assertTrue($auth->isRefused('https://pim.example.com/2.jpg'));
        self::assertNull($auth->headerFor('https://pim.example.com/2.jpg'));
    }

    public function test_at_most_fifty_calls_fresh_ones_included(): void
    {
        $this->answers = array_fill(0, 60, ['authorization' => self::T1]);
        $auth = $this->authoriser();

        for ($i = 1; $i <= 49; ++$i) {
            self::assertSame(self::T1, $auth->headerFor("https://img{$i}.example.com/{$i}.jpg"));
        }
        self::assertSame(self::T1, $auth->headerFor('https://img49.example.com/49.jpg', true), 'the 50th call');
        self::assertFalse($auth->wouldCall('https://img50.example.com/50.jpg'));
        self::assertNull($auth->headerFor('https://img50.example.com/50.jpg'), 'past the cap: no call, no header');
        self::assertFalse($auth->isRefused('https://img50.example.com/50.jpg'));
        self::assertNull($auth->headerFor('https://img1.example.com/1.jpg', true), 'a fresh ask past the cap refuses');
        self::assertTrue($auth->isRefused('https://img1.example.com/2.jpg'));
        self::assertCount(DownloadAuthoriser::MAX_CALLS, $this->calls);
    }

    public function test_a_cached_header_is_reused_while_more_than_sixty_seconds_are_left(): void
    {
        $at = static fn (float $t): string => gmdate('Y-m-d\TH:i:s\Z', (int) $t);
        $this->answers = [
            ['authorization' => self::T1, 'expiresAt' => $at($this->clock->now + 60)],
            ['authorization' => self::T2, 'expiresAt' => $at($this->clock->now + 61)],
        ];
        $auth = $this->authoriser();

        self::assertSame(self::T1, $auth->headerFor('https://pim.example.com/1.jpg'), 'used for its own download');
        self::assertTrue($auth->wouldCall('https://pim.example.com/2.jpg'), 'exactly 60 s asks again');
        self::assertSame(self::T2, $auth->headerFor('https://pim.example.com/2.jpg'));
        self::assertSame(self::T2, $auth->headerFor('https://pim.example.com/3.jpg'));
        $this->clock->advance(1.0);
        self::assertTrue($auth->wouldCall('https://pim.example.com/4.jpg'));
        self::assertCount(2, $this->calls);
    }

    public function test_an_expires_at_that_is_not_a_time_is_ignored(): void
    {
        $this->answers = [['authorization' => self::T1, 'expiresAt' => 'tomorrow']];
        $auth = $this->authoriser();

        self::assertSame(self::T1, $auth->headerFor('https://pim.example.com/1.jpg'));
        $this->clock->advance(86_400.0);
        self::assertSame(self::T1, $auth->headerFor('https://pim.example.com/2.jpg'));
        self::assertCount(1, $this->calls);
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function answers(): array
    {
        return [
            'a header' => [['authorization' => self::T1], true],
            'with expiresAt' => [['authorization' => self::T1, 'expiresAt' => '2026-12-29T13:00:00.000Z'], true],
            'a tab inside' => [['authorization' => "Bearer\ttest-download-token-1"], true],
            '8,192 characters' => [['authorization' => str_pad(self::T1, 8192, 'x')], true],
            '8,193 characters' => [['authorization' => str_pad(self::T1, 8193, 'x')], false],
            'empty' => [['authorization' => ''], false],
            'CR LF' => [['authorization' => self::T1 . "\r\nX-Flux-Injected: 1"], false],
            'NUL' => [['authorization' => self::T1 . "\0"], false],
            'another control character' => [['authorization' => self::T1 . "\x01"], false],
            'DEL' => [['authorization' => self::T1 . "\x7F"], false],
            'non-ASCII' => [['authorization' => self::T1 . '€'], false],
            'a trailing space' => [['authorization' => self::T1 . ' '], false],
            'a leading tab' => [['authorization' => "\t" . self::T1], false],
            'not a string' => [['authorization' => 12345], false],
            'expiresAt not a string' => [['authorization' => self::T1, 'expiresAt' => 1767009600], false],
            'expiresAt null' => [['authorization' => self::T1, 'expiresAt' => null], false],
            'no authorization' => [['expiresAt' => '2026-12-29T13:00:00.000Z'], false],
            'a list' => [[self::T1], false],
            'a string' => [self::T1, false],
            'null' => [null, false],
        ];
    }

    #[DataProvider('answers')]
    public function test_well_formed(mixed $answer, bool $ok): void
    {
        $header = DownloadAuthoriser::wellFormed($answer);

        if (! $ok) {
            self::assertNull($header);
            return;
        }
        self::assertIsArray($answer);
        self::assertSame($answer, $header);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function origins(): array
    {
        return [
            'default https port' => ['https://PIM.Example.com:443/a.jpg?x=1', 'https://pim.example.com'],
            'no port' => ['https://pim.example.com/a.jpg', 'https://pim.example.com'],
            'explicit https port' => ['https://pim.example.com:8443/a.jpg', 'https://pim.example.com:8443'],
            'default http port' => ['http://pim.example.com:80/a.jpg', 'http://pim.example.com'],
            'http on 443' => ['http://pim.example.com:443/a.jpg', 'http://pim.example.com:443'],
            'IPv6' => ['https://[2001:DB8::1]:8443/a.jpg', 'https://[2001:db8::1]:8443'],
            'trailing dot' => ['https://pim.example.com./a.jpg', 'https://pim.example.com'],
        ];
    }

    #[DataProvider('origins')]
    public function test_origin_writes_what_new_url_origin_writes(string $url, string $origin): void
    {
        self::assertSame($origin, DownloadAuthoriser::origin($url));
    }

    public function test_download_authoriser_origin_and_resolved_url_origin_agree_for_default_and_explicit_ports(): void
    {
        $urls = [
            'https://pim.example.com/a.jpg',
            'https://PIM.example.com:443/b.jpg',
            'https://pim.example.com:8443/c.jpg',
            'http://pim.example.com/d.jpg',
            'http://pim.example.com:80/e.jpg',
            'http://pim.example.com:443/f.jpg',
            'https://cdn.example.net/g.jpg',
            'https://[2001:db8::1]/h.jpg',
            'https://[2001:db8::1]:443/i.jpg',
        ];
        $guard = new UrlGuard(true, static fn (string $host): array => ['93.184.216.34']);
        foreach ($urls as $a) {
            foreach ($urls as $b) {
                $resolved = $guard->check($a)->origin() === $guard->check($b)->origin();
                self::assertSame($resolved, DownloadAuthoriser::origin($a) === DownloadAuthoriser::origin($b), "{$a} / {$b}");
            }
            // The same parts: scheme, host and port.
            $r = $guard->check($a);
            self::assertInstanceOf(ResolvedUrl::class, $r);
            self::assertSame(
                DownloadAuthoriser::origin($a),
                DownloadAuthoriser::origin(sprintf('%s://%s:%d/', $r->scheme, str_contains($r->host, ':') ? '[' . $r->host . ']' : $r->host, $r->port)),
            );
        }
    }

    public function test_the_token_sources_are_built_per_header_call_with_their_deadlines(): void
    {
        $now = $this->clock->now;
        $this->answers = array_fill(0, 4, ['authorization' => self::T1]);
        // The media deadline 3 s away, the stop point far: the first call gets now + 22 s, later ones the media
        // deadline.
        $auth = DownloadAuthoriser::forJob($this->provider(), [], [], $this->tokens(), $this->clock->reader(), $now + 3, $now + 600);
        $auth->headerFor('https://a.example.com/1.jpg');
        $this->clock->advance(1.0);
        $auth->headerFor('https://b.example.com/1.jpg');
        $auth->headerFor('https://b.example.com/1.jpg', true);
        self::assertSame([$now + 22, $now + 3, $now + 3], $this->deadlines);

        // A media deadline later than now + 22 s is the first call's; the stop point caps every one.
        $this->deadlines = [];
        $auth = DownloadAuthoriser::forJob($this->provider(), [], [], $this->tokens(), $this->clock->reader(), $this->clock->now + 40, $this->clock->now + 30);
        $auth->headerFor('https://a.example.com/1.jpg');
        $auth->headerFor('https://b.example.com/1.jpg');
        self::assertSame([$this->clock->now + 30, $this->clock->now + 30], $this->deadlines);

        $this->deadlines = [];
        $auth = DownloadAuthoriser::forJob($this->provider(), [], [], $this->tokens(), $this->clock->reader(), $this->clock->now + 40, $this->clock->now + 600);
        $auth->headerFor('https://a.example.com/1.jpg');
        self::assertSame([$this->clock->now + 40], $this->deadlines);
        self::assertSame(20, DownloadAuthoriser::TOKEN_ALLOWANCE_SECONDS);
        self::assertSame(2, DownloadAuthoriser::TOKEN_MARGIN_SECONDS);
    }

    public function test_a_waiting_or_too_late_token_defers_keeps_nothing_of_the_error_and_is_not_cached(): void
    {
        foreach ([
            new ProviderError('CONNECT_FAILED', 'token lock held for test-download-token-9', 503, null, null, null, $this->clock->now + 2),
            new ProviderError('CONNECT_FAILED', 'too late for test-download-token-9', tooLate: true),
        ] as $error) {
            $this->calls = [];
            $this->answers = [$error, ['authorization' => self::T1]];
            $auth = $this->authoriser();
            try {
                $auth->headerFor('https://pim.example.com/1.jpg');
                self::fail('The token error should have come through');
            } catch (ProviderError $e) {
                self::assertNotSame($error, $e);
                self::assertTrue(null !== $e->retryAt || $e->tooLate);
                self::assertSame($error->retryAt, $e->retryAt);
                self::assertStringNotContainsString('test-download-token', $e->getMessage());
            }
            self::assertTrue($auth->wouldCall('https://pim.example.com/1.jpg'), 'nothing was cached');
            self::assertSame(self::T1, $auth->headerFor('https://pim.example.com/1.jpg'));
        }
    }

    public function test_a_token_error_wrapped_in_another_is_any_other_throw_cached_as_null(): void
    {
        $this->answers = [
            new RuntimeException('connector failed', 0, ProviderError::waiting($this->clock->now + 2)),
            ['authorization' => self::T1],
        ];
        $auth = $this->authoriser();

        self::assertNull($auth->headerFor('https://pim.example.com/1.jpg'), 'only the error itself defers');
        self::assertFalse($auth->wouldCall('https://pim.example.com/1.jpg'), 'cached');
        self::assertNull($auth->headerFor('https://pim.example.com/2.jpg'));
        self::assertCount(1, $this->calls);
    }

    public function test_past_the_cap_nothing_would_call_so_a_short_step_answers_null_rather_than_deferring(): void
    {
        // MediaImporter defers a header call with too little time left only when `wouldCall()` says one would be
        // made; past the cap none would, so the answer is null (and a fresh ask refuses), as in EmDash.
        $this->answers = array_fill(0, 50, ['authorization' => self::T1]);
        $auth = $this->authoriser();
        for ($i = 0; $i < DownloadAuthoriser::MAX_CALLS; ++$i) {
            $auth->headerFor("https://img{$i}.example.com/a.jpg");
        }

        self::assertFalse($auth->wouldCall('https://late.example.com/a.jpg'));
        self::assertFalse($auth->wouldCall('https://img0.example.com/a.jpg', true));
        self::assertNull($auth->headerFor('https://img0.example.com/a.jpg', true));
        self::assertTrue($auth->isRefused('https://img0.example.com/a.jpg'));
        self::assertCount(DownloadAuthoriser::MAX_CALLS, $this->calls);
    }

    public function test_a_header_call_token_source_uses_the_time_limited_methods_when_the_protocol_has_them(): void
    {
        foreach ([[new FakeOAuthProtocol(), ['refresh', 'clientCredentials']], [new FakeTimeLimitedOAuthProtocol(), ['refreshWithin 15', 'clientCredentialsWithin 15']]] as $i => [$protocol, $log]) {
            $this->h?->cleanup();
            $this->h = new OAuthHarness(true, null, $protocol);
            // Names of their own: the options outlive a harness.
            [$api, $client] = ['api' . $i, 'client' . $i];
            $this->h->signIn($api);
            $this->h->connect($api, ['accessToken' => 'test-download-token-old', 'refreshToken' => 'test-download-token-r', 'expiresAt' => (int) $this->h->clock->now - 5]);
            $this->h->credentials->setOAuth($client, 'oauth2-client', ['tokenUrl' => 'https://auth.example.com/oauth/token', 'clientId' => 'test-client-not-real'], 'test-client-secret-not-real');

            $deadline = $this->h->clock->now + 22;
            $this->h->source($api, $deadline, DownloadAuthoriser::TOKEN_REQUEST_SECONDS, DownloadAuthoriser::TOKEN_WRITE_MARGIN_SECONDS)->get();
            $this->h->source($client, $deadline, DownloadAuthoriser::TOKEN_REQUEST_SECONDS, DownloadAuthoriser::TOKEN_WRITE_MARGIN_SECONDS)->get();

            self::assertSame($log, $protocol->log, $protocol::class);
        }
    }

    public function test_a_fetch_token_source_always_calls_the_old_methods(): void
    {
        $protocol = new FakeTimeLimitedOAuthProtocol();
        $this->h = new OAuthHarness(true, null, $protocol);
        $this->h->signIn('api');
        $this->h->connect('api', ['accessToken' => 'test-download-token-old', 'refreshToken' => 'test-download-token-r', 'expiresAt' => (int) $this->h->clock->now - 5]);
        $this->h->credentials->setOAuth('client', 'oauth2-client', ['tokenUrl' => 'https://auth.example.com/oauth/token', 'clientId' => 'test-client-not-real'], 'test-client-secret-not-real');

        $this->h->source('api', $this->h->clock->now + 120)->get();
        $this->h->source('client', $this->h->clock->now + 120)->get();

        self::assertSame(['refresh', 'clientCredentials'], $protocol->log);
    }

    public function test_a_header_call_token_source_refuses_a_refresh_only_with_less_than_twenty_seconds_left(): void
    {
        $this->h = new OAuthHarness();
        $this->h->signIn('api');
        $this->h->connect('api', ['accessToken' => 'test-download-token-old', 'refreshToken' => 'test-download-token-r', 'expiresAt' => (int) $this->h->clock->now - 5]);
        $source = fn (float $left): OAuthTokenSource => $this->h->source('api', $this->h->clock->now + $left, 15, 5);

        try {
            $source(19.9)->get();
            self::fail('A refresh started with 19.9 s left');
        } catch (ProviderError $e) {
            self::assertTrue($e->tooLate);
            self::assertSame('CONNECT_FAILED', $e->errorCode);
        }
        self::assertSame(0, $this->h->protocol->calls['refresh']);
        $source(20.0)->get();
        self::assertSame(1, $this->h->protocol->calls['refresh']);
    }

    /**
     * The shared cases' clocks stand still between the hook call and the threshold check; here the clock moves inside
     * the token source's lock and read, with no media time left and the stop point far.
     */
    public function test_the_first_calls_threshold_check_still_finds_twenty_seconds_after_the_lock_and_the_stored_credential_take_up_to_two_seconds(): void
    {
        foreach ([[1.9, true], [2.1, false]] as [$spent, $refreshes]) {
            $this->h?->cleanup();
            $clock = new FakeClock(1_798_545_600.0);
            $this->h = new OAuthHarness(true, $clock);
            $this->h->signIn('api');
            $this->h->connect('api', ['accessToken' => 'test-download-token-old', 'refreshToken' => 'test-download-token-r', 'expiresAt' => (int) $clock->now - 5]);
            $this->h->protocol->onRefresh = static fn (): array => ['accessToken' => 'test-download-token-new', 'expiresAt' => (int) $clock->now + 3600];
            // A store whose lock takes `$spent` seconds to take.
            $armed = true;
            $slow = function () use ($clock, &$armed, $spent): float {
                if ($armed) {
                    $armed = false;
                    $clock->advance($spent);
                }
                return $clock->now;
            };
            $store = new OAuthTokenStore($this->h->db, static fn (): SecretBox => SecretBox::fromMaterial(OAuthHarness::KEY), $slow);
            $tokens = fn (float $deadline): array => ['credential' => new OAuthTokenSource(
                'api',
                $this->h->credentials,
                $store,
                $this->h->protocol,
                $clock->reader(),
                $deadline,
                DownloadAuthoriser::TOKEN_REQUEST_SECONDS,
                DownloadAuthoriser::TOKEN_WRITE_MARGIN_SECONDS,
            )];
            $provider = $this->tokenProvider();
            $auth = DownloadAuthoriser::forJob($provider, [], [], $tokens, $clock->reader(), $clock->now, $clock->now + 600);

            if ($refreshes) {
                self::assertSame('Bearer test-download-token-new', $auth->headerFor('https://pim.example.com/1.jpg'), (string) $spent);
                self::assertSame(1, $this->h->protocol->calls['refresh']);
                continue;
            }
            try {
                $auth->headerFor('https://pim.example.com/1.jpg');
                self::fail('A refresh started with less than 20 s left');
            } catch (ProviderError $e) {
                self::assertTrue($e->tooLate, (string) $spent);
            }
            self::assertSame(0, $this->h->protocol->calls['refresh']);
        }
    }

    private function authoriser(): DownloadAuthoriser
    {
        return DownloadAuthoriser::forJob($this->provider(), [], [], $this->tokens(), $this->clock->reader(), $this->clock->now + 60, $this->clock->now + 600);
    }

    /**
     * @return Closure(float): array<string, TokenSource>
     */
    private function tokens(): Closure
    {
        return function (float $deadline): array {
            $this->deadlines[] = $deadline;
            return [];
        };
    }

    /**
     * A provider whose `downloadHeaders` answers `$this->answers` in order (a `Throwable` is thrown), recording each
     * call.
     */
    private function provider(): SourceProviderInterface
    {
        $test = $this;

        return new class ($test) implements SourceProviderInterface, SuppliesDownloadHeaders {
            /** @var list<array{0: array<string, mixed>, 1: array<string, string>}> */
            public array $inputs = [];

            public function __construct(private readonly DownloadAuthoriserTest $test)
            {
            }

            public function kind(): string
            {
                return 'test-headers';
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                throw new RuntimeException('not fetched here');
            }

            public function downloadHeaders(array $config, array $secrets, array $tokens, string $origin, bool $fresh = false): ?array
            {
                $this->inputs[] = [$config, $secrets];
                $answer = $this->test->answer($origin, $fresh, $tokens);
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer; // @phpstan-ignore return.type
            }
        };
    }

    /**
     * A provider that answers `Bearer` and its `credential` token source's token (`invalidate()` first when fresh).
     */
    private function tokenProvider(): SourceProviderInterface
    {
        return new class () implements SourceProviderInterface, SuppliesDownloadHeaders {
            public function kind(): string
            {
                return 'test-token-headers';
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                throw new RuntimeException('not fetched here');
            }

            public function downloadHeaders(array $config, array $secrets, array $tokens, string $origin, bool $fresh = false): ?array
            {
                if ($fresh) {
                    $tokens['credential']->invalidate();
                }

                return ['authorization' => 'Bearer ' . $tokens['credential']->get()];
            }
        };
    }

    /**
     * The provider's next answer, recording the call.
     *
     * @param array<string, TokenSource> $tokens
     * @internal
     */
    public function answer(string $origin, bool $fresh, array $tokens): mixed
    {
        $this->calls[] = ['origin' => $origin, 'fresh' => $fresh, 'tokens' => $tokens];

        return array_shift($this->answers);
    }

    /**
     * A provider without the hook.
     */
    private function plainProvider(): SourceProviderInterface
    {
        return new class () implements SourceProviderInterface {
            public function kind(): string
            {
                return 'test-plain';
            }

            public function parseConfig(array $config): array
            {
                return $config;
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                throw new RuntimeException('not fetched here');
            }
        };
    }
}
