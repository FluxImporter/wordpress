<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Provider;

use Closure;
use FluxImporter\Api\Endpoints\SourcesEndpoint;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\SourcesHarness;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use WP_REST_Request;
use WP_REST_Response;
use wpdb;

/**
 * A provider's pins (EmDash `withPin`, `plugin/sources.ts:777-815`; `tests/unit/source-provider.test.ts`, "provider
 * pins" and "pins and schedules"): values a fetch asks the core to keep in the source's config, such as an SFTP host
 * key from the first successful key exchange.
 */
final class ProviderPinsTest extends TestCase
{
    private const KEY = 'SHA256:ht+qb8ckV14AvQbgJldN09NwZ23vdwTiRnXHtaFRcEY';

    private SourcesHarness $h;

    /** @var Closure(FetchStepInput): FetchStepResult */
    private Closure $step;

    /** @var list<FetchStepInput> */
    private array $seen = [];

    private ?SourceProviderInterface $provider = null;

    protected function setUp(): void
    {
        $this->h = new SourcesHarness();
        $GLOBALS['wp_test_current_user_can'] = true;
        $this->step = self::staging('x');
    }

    protected function tearDown(): void
    {
        $this->h->cleanup();
    }

    public function test_a_result_s_pin_is_stored_in_config_once_and_listed_in_pinned_keys(): void
    {
        $id = $this->source(['body' => 'x']);
        $this->step = self::staging('x', ['hostKey' => self::KEY]);

        $this->runner()->run($id);

        $row = $this->h->row($id);
        self::assertSame(['body' => 'x', 'hostKey' => self::KEY], $row['config']);
        self::assertSame(['hostKey'], $row['pinnedKeys']);
        self::assertNull($row['lastError']);
        self::assertInstanceOf(LastFetch::class, $row['lastFetch']);

        // The next fetch gets the pinned key in its config.
        $this->step = self::staging('x');
        $this->runner()->run($id, true);
        self::assertSame(self::KEY, end($this->seen)->config['hostKey'] ?? null);
    }

    public function test_a_stored_pin_is_never_replaced(): void
    {
        $id = $this->source(['body' => 'x', 'hostKey' => self::KEY]);
        $this->step = self::staging('x', ['hostKey' => 'SHA256:other']);

        $this->runner()->run($id);

        $row = $this->h->row($id);
        self::assertSame(self::KEY, $row['config']['hostKey'] ?? null);
        self::assertSame([], $row['pinnedKeys'], 'A key the user set is not the core\'s pin');
    }

    public function test_the_merged_config_is_re_parsed_and_a_pin_parse_config_refuses_is_dropped(): void
    {
        $id = $this->source(['body' => 'x']);
        $this->provider = self::provider('fake', fn (FetchStepInput $in): FetchStepResult => $this->record($in), static function (array $config): array {
            if (isset($config['hostKey']) && ! str_starts_with((string) $config['hostKey'], 'SHA256:')) {
                throw ProviderError::badConfig('hostKey must be a SHA-256 fingerprint');
            }
            ksort($config);
            return $config;
        });
        $this->step = self::staging('x', ['hostKey' => 'md5:ab']);

        $outcome = $this->runner()->run($id);

        self::assertTrue($outcome->done);
        self::assertSame(['body' => 'x'], $this->h->row($id)['config']);
        self::assertSame([], $this->h->row($id)['pinnedKeys']);

        // A pin it accepts is stored as parseConfig returns it.
        $this->step = self::staging('x', ['hostKey' => self::KEY]);
        $this->runner()->run($id, true);
        self::assertSame(['body' => 'x', 'hostKey' => self::KEY], $this->h->row($id)['config']);
    }

    public function test_credentials_and_pins_that_are_not_maps_of_strings_are_ignored(): void
    {
        $id = $this->source(['body' => 'x']);
        foreach ([['credentials' => 'other'], ['hostKey' => 5], [], ['a', 'b'], ['hostKey' => self::KEY, 'credentials' => 'x']] as $pin) {
            $this->step = self::staging('x', $pin);
            $this->runner()->run($id, true);
            self::assertSame(['body' => 'x'], $this->h->row($id)['config'], (string) wp_json_encode($pin));
        }
    }

    public function test_a_thrown_error_s_pin_is_stored_and_the_last_fetch_is_kept(): void
    {
        $id = $this->source(['body' => 'x']);
        $this->runner()->run($id);
        $before = $this->h->row($id)['lastFetch'];
        $this->step = static function (): FetchStepResult {
            throw new ProviderError('AUTH_FAILED', 'sftp.example.com:22 refused the login', 503, null, null, ['hostKey' => self::KEY]);
        };

        try {
            $this->runner()->run($id, true);
            self::fail('The fetch should have failed');
        } catch (ProviderError $e) {
            self::assertSame('AUTH_FAILED', $e->errorCode);
        }

        $row = $this->h->row($id);
        self::assertSame(['body' => 'x', 'hostKey' => self::KEY], $row['config']);
        self::assertSame(['hostKey'], $row['pinnedKeys']);
        self::assertSame('AUTH_FAILED', $row['lastError']['code'] ?? null);
        self::assertEquals($before, $row['lastFetch']);
        self::assertNull($row['fetchState']);
    }

    public function test_a_pin_on_an_error_with_a_status_outside_4xx_and_5xx_is_kept(): void
    {
        $id = $this->source(['body' => 'x']);
        $this->step = static function (): FetchStepResult {
            throw new ProviderError('NOT_FOUND', 'No such file', 200, null, null, ['hostKey' => self::KEY]);
        };

        try {
            $this->runner()->run($id);
            self::fail('The fetch should have failed');
        } catch (ProviderError $e) {
            self::assertSame(503, $e->httpStatus);
            self::assertSame(['hostKey' => self::KEY], $e->pin);
        }
        self::assertSame(self::KEY, $this->h->row($id)['config']['hostKey'] ?? null);
    }

    public function test_a_result_that_does_not_check_out_pins_nothing(): void
    {
        $id = $this->source(['body' => 'x']);
        $this->step = static function (FetchStepInput $in): FetchStepResult {
            file_put_contents($in->partPath, 'x');
            return FetchStepResult::changed(new LastFetch('t', 200, null, null, hash('sha256', 'x'), 999, ''))
                ->withPin(['hostKey' => self::KEY]);
        };

        try {
            $this->runner()->run($id);
            self::fail('The fetch should have failed');
        } catch (ProviderError $e) {
            self::assertSame('PROVIDER_BAD_RESULT', $e->errorCode);
        }
        self::assertSame(['body' => 'x'], $this->h->row($id)['config']);
    }

    public function test_a_step_that_returns_more_pins_before_the_next_step(): void
    {
        $id = $this->source(['body' => 'x']);
        $this->step = static fn (FetchStepInput $in): FetchStepResult => null === $in->cursor
            ? FetchStepResult::more(['offset' => 0])->withPin(['hostKey' => self::KEY])
            : self::staging('x')($in);

        $first = $this->runner()->step($id);

        self::assertFalse($first->done);
        self::assertSame(self::KEY, $this->h->row($id)['config']['hostKey'] ?? null);
        $this->runner()->run($id);
        self::assertSame(self::KEY, end($this->seen)->config['hostKey'] ?? null);
        self::assertSame(['hostKey'], $this->h->row($id)['pinnedKeys']);
    }

    public function test_an_unchanged_result_s_pin_is_stored(): void
    {
        $id = $this->source(['body' => 'x']);
        $this->runner()->run($id);
        $this->step = function (FetchStepInput $in): FetchStepResult {
            $this->seen[] = $in;
            self::assertNotNull($in->previous);
            return FetchStepResult::unchanged($in->previous->with(['at' => LastFetch::iso($in->now())]))
                ->withPin(['hostKey' => self::KEY]);
        };

        $outcome = $this->runner()->run($id);

        self::assertFalse($outcome->changed);
        self::assertSame(['hostKey'], $this->h->row($id)['pinnedKeys']);
    }

    public function test_pinned_keys_are_left_out_of_the_schedule_pin_and_forget_moves_nothing(): void
    {
        $id = $this->source(['body' => 'x']);
        $armed = Scheduler::sourcePin($this->h->row($id));
        $this->step = self::staging('x', ['hostKey' => self::KEY]);
        $this->runner()->run($id);
        self::assertSame($armed, Scheduler::sourcePin($this->h->row($id)));

        // Forget: the next fetch pins again, and the schedule pin never moves.
        $forgotten = $this->patch($id, ['config' => ['body' => 'x']]);
        self::assertArrayNotHasKey('pinnedKeys', $forgotten);
        self::assertSame([], $this->h->row($id)['pinnedKeys']);
        self::assertSame($armed, Scheduler::sourcePin($this->h->row($id)));
        $this->step = self::staging('x', ['hostKey' => 'SHA256:new']);
        $this->runner()->run($id);
        self::assertSame(['body' => 'x', 'hostKey' => 'SHA256:new'], $this->h->row($id)['config']);
        self::assertSame($armed, Scheduler::sourcePin($this->h->row($id)));

        // A rename, or the same config, keeps the pinned keys.
        $renamed = $this->patch($id, ['name' => 'Files 2', 'config' => ['body' => 'x', 'hostKey' => 'SHA256:new']]);
        self::assertSame(['hostKey'], $renamed['pinnedKeys'] ?? null);
    }

    public function test_a_user_s_edit_moves_the_schedule_pin_and_a_user_s_value_is_no_longer_pinned(): void
    {
        $id = $this->source(['body' => 'x']);
        $this->step = self::staging('x', ['hostKey' => self::KEY]);
        $this->runner()->run($id);
        $armed = Scheduler::sourcePin($this->h->row($id));

        $edited = $this->patch($id, ['config' => ['body' => 'y', 'hostKey' => self::KEY]]);
        self::assertSame(['hostKey'], $edited['pinnedKeys'] ?? null);
        self::assertNotSame($armed, Scheduler::sourcePin($this->h->row($id)));

        $own = $this->patch($id, ['config' => ['body' => 'x', 'hostKey' => 'SHA256:mine']]);
        self::assertArrayNotHasKey('pinnedKeys', $own);
        self::assertNotSame($armed, Scheduler::sourcePin($this->h->row($id)));
    }

    public function test_a_source_without_pins_keeps_the_schedule_pin_it_had(): void
    {
        $row = $this->h->row($this->source(['body' => 'x']));
        $legacy = hash('sha256', (string) wp_json_encode(['kind' => 'fake', 'config' => ['body' => 'x']]));

        self::assertSame($legacy, Scheduler::sourcePin($row));
    }

    /**
     * A step that stages `$body` as changed, with `$pin` when given.
     *
     * @param  array<array-key, mixed>|null $pin
     * @return Closure(FetchStepInput): FetchStepResult
     */
    private static function staging(string $body, ?array $pin = null): Closure
    {
        return static function (FetchStepInput $in) use ($body, $pin): FetchStepResult {
            file_put_contents($in->partPath, $body);
            $result = FetchStepResult::changed(new LastFetch(
                LastFetch::iso($in->now()),
                200,
                null,
                null,
                hash('sha256', $body),
                strlen($body),
                '',
            ));
            /** @var array<string, string>|null $pin */
            return null === $pin ? $result : $result->withPin($pin);
        };
    }

    private function record(FetchStepInput $in): FetchStepResult
    {
        $this->seen[] = $in;

        return ($this->step)($in);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function source(array $config): string
    {
        $row = $this->h->sources->create(['name' => 'Files', 'kind' => 'fake', 'config' => $config]);
        self::assertIsArray($row);

        return (string) $row['id'];
    }

    private function registry(): ProviderRegistry
    {
        $this->provider ??= self::provider(
            'fake',
            fn (FetchStepInput $in): FetchStepResult => $this->record($in),
            static fn (array $config): array => $config,
        );

        return new ProviderRegistry(new UrlProvider(new UrlGuard(false), $this->h->server), [$this->provider]);
    }

    private function runner(): FetchRunner
    {
        return new FetchRunner(
            $this->h->sources,
            $this->registry(),
            $this->h->credentials,
            $this->h->staged,
            $this->h->clock->reader(),
            static fn (): float => 20.0,
            static fn (): int => 1000,
        );
    }

    /**
     * `PATCH sources/{id}` with `$body`; the row as the route answers it.
     *
     * @param  array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function patch(string $id, array $body): array
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);
        $endpoint = new SourcesEndpoint(
            $this->h->sources,
            $this->registry(),
            $this->h->credentials,
            $this->runner(),
            new ScheduleRepository($wpdb),
            new TemplateValidator(),
        );
        $request = new WP_REST_Request('PATCH', '/flux-importer/v1/sources/' . $id);
        $request->set_url_params(['id' => $id]);
        foreach ($body as $key => $value) {
            $request->set_param($key, $value);
        }
        $request->set_body((string) wp_json_encode($body));
        $answer = $endpoint->update($request);
        if (! $answer instanceof WP_REST_Response) {
            throw new RuntimeException('The update was refused: ' . (string) wp_json_encode($answer));
        }
        $data = $answer->get_data();
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @param Closure(FetchStepInput): FetchStepResult           $step
     * @param Closure(array<string, mixed>): array<string, mixed> $parse
     */
    private static function provider(string $kind, Closure $step, Closure $parse): SourceProviderInterface
    {
        return new class ($kind, $step, $parse) implements SourceProviderInterface {
            public function __construct(
                private readonly string $kind,
                private readonly Closure $step,
                private readonly Closure $parse
            ) {
            }

            public function kind(): string
            {
                return $this->kind;
            }

            public function parseConfig(array $config): array
            {
                return ($this->parse)($config);
            }

            public function fetchStep(FetchStepInput $in): FetchStepResult
            {
                return ($this->step)($in);
            }
        };
    }
}
