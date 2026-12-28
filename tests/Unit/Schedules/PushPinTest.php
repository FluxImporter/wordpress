<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Schedules;

use FluxImporter\Schedules\Scheduler;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Tests\Support\FakeClock;
use FluxImporter\Tests\Support\FakeServer;
use FluxImporter\Tests\Support\FormProvider;
use FluxImporter\Tests\Support\ScheduleHarness;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The keys push owns are left out of a schedule's source pin (`connectors.md` §11.6): turning push on or off, or
 * setting or rotating a push-only secret, pauses no schedule, and every other config change pins as before. An add-on
 * that owns push names the keys through `Scheduler::PUSH_KEYS_FILTER`, bounded by the kind's form. The shared cases
 * are `tests/Fixtures/shared/push/pin-cases.json`.
 */
final class PushPinTest extends TestCase
{
    private const URL = 'https://example.com/feed.csv';

    private ProviderRegistry $providers;

    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_calls'] = [];
        $this->providers = self::registry();
    }

    private static function registry(): ProviderRegistry
    {
        return new ProviderRegistry(
            new UrlProvider(UrlGuard::forSite(), new FakeServer(new FakeClock())),
            [FormProvider::woocommerce(), FormProvider::shopify()],
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function pin(string $kind, array $config): string
    {
        return Scheduler::sourcePin(['kind' => $kind, 'config' => $config], $this->providers);
    }

    protected function tearDown(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    /**
     * Flux Importer Pro's keys: `push` for both receivers, and Shopify's `webhookSecret` with an access token.
     */
    private static function proKeys(): void
    {
        add_filter(
            Scheduler::PUSH_KEYS_FILTER,
            static function (array $keys, string $kind, array $config): array {
                if ('woocommerce' === $kind) {
                    return array_merge($keys, ['push']);
                }
                if ('shopify' === $kind) {
                    $token = 'token' === ($config['auth'] ?? 'token');
                    return array_merge($keys, $token ? ['push', 'webhookSecret'] : ['push']);
                }
                return $keys;
            },
            10,
            3,
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function sharedCases(): iterable
    {
        $path = dirname(__DIR__, 2) . '/Fixtures/shared/push/pin-cases.json';
        $json = json_decode((string) file_get_contents($path), true);
        if (! is_array($json) || ! is_array($json['cases'] ?? null)) {
            throw new RuntimeException('pin-cases.json is unreadable');
        }
        foreach ($json['cases'] as $case) {
            yield (string) $case['name'] => [$case];
        }
    }

    /**
     * @dataProvider sharedCases
     * @param array<string, mixed> $case
     */
    public function test_the_shared_pin_case(array $case): void
    {
        self::proKeys();
        $before = $this->pin((string) $case['kind'], (array) $case['before']);
        $after = $this->pin((string) $case['kind'], (array) $case['after']);

        self::assertSame($case['samePin'], $before === $after);
    }

    public function test_a_config_without_push_keys_keeps_the_pin_older_versions_stored(): void
    {
        self::proKeys();
        $config = ['shop' => 's', 'auth' => 'token', 'credentials' => ['token' => 'shop-token']];
        $legacy = hash('sha256', (string) wp_json_encode(['kind' => 'shopify', 'config' => $config]));

        self::assertSame($legacy, $this->pin('shopify', $config));
    }

    public function test_without_the_filter_or_the_providers_every_key_pins(): void
    {
        self::assertNotSame($this->pin('woocommerce', ['store' => 's']), $this->pin('woocommerce', ['store' => 's', 'push' => true]));
        self::proKeys();
        self::assertNotSame(
            Scheduler::sourcePin(['kind' => 'woocommerce', 'config' => ['store' => 's']]),
            Scheduler::sourcePin(['kind' => 'woocommerce', 'config' => ['store' => 's', 'push' => true]]),
        );
    }

    public function test_names_outside_the_kind_s_form_bounds_still_pin_with_a_notice(): void
    {
        add_filter(
            Scheduler::PUSH_KEYS_FILTER,
            static fn (array $keys, string $kind): array => 'shopify' === $kind
                ? ['push', 'shop', 'auth', 'resource', 'inventory', 'credentials', 'credential', 'nope', 7]
                : ['push', 'store', 'resource', 'status', 'variations', 'consumerKey'],
            10,
            2,
        );
        // On Pro's forms (`store` optional), store, resource and status still move the pin; the toggle stays out.
        $woo = ['store' => 'https://a.example', 'resource' => 'products', 'status' => 'publish', 'push' => true];
        foreach ([['store' => 'https://b.example'], ['resource' => 'orders'], ['status' => 'draft']] as $change) {
            self::assertNotSame($this->pin('woocommerce', $woo), $this->pin('woocommerce', array_merge($woo, $change)));
        }
        self::assertSame(
            $this->pin('woocommerce', array_merge($woo, ['push' => false])),
            $this->pin('woocommerce', $woo),
        );
        // Shopify's shop, auth and resource still move it, and so does the fetch credential's name.
        $shop = ['shop' => 'a', 'auth' => 'token', 'resource' => 'products', 'push' => true];
        foreach ([['shop' => 'b'], ['auth' => 'client-credentials'], ['resource' => 'collections']] as $change) {
            self::assertNotSame($this->pin('shopify', $shop), $this->pin('shopify', array_merge($shop, $change)));
        }
        $keyed = static fn (string $credential): array => [
            'shop'        => 's',
            'auth'        => 'client-credentials',
            'credential'  => 'x',
            'credentials' => ['credential' => $credential],
        ];
        self::assertNotSame($this->pin('shopify', $keyed('one')), $this->pin('shopify', $keyed('two')));
        $notices = array_map(
            static fn (array $call): string => html_entity_decode((string) $call['message'], ENT_QUOTES),
            $GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? [],
        );
        $names = ['"store"', '"resource"', '"status"', '"variations"', '"consumerKey"', '"shop"', '"auth"', '"inventory"',
            '"credentials"', '"credential"', '"nope"'];
        foreach ($names as $name) {
            self::assertNotSame(
                [],
                array_filter($notices, static fn (string $m): bool => str_contains($m, $name)),
                $name . ' is noticed',
            );
        }
    }

    public function test_the_first_name_is_the_toggle_and_must_be_a_boolean_field(): void
    {
        add_filter(Scheduler::PUSH_KEYS_FILTER, static fn (): array => ['consumerSecret', 'push']);

        // `consumerSecret` isn't a boolean, so it pins; `push` isn't a secret, so it pins too.
        self::assertNotSame(
            $this->pin('woocommerce', ['store' => 's']),
            $this->pin('woocommerce', ['store' => 's', 'push' => true]),
        );
        $notices = implode("\n", array_map(
            static fn (array $call): string => html_entity_decode((string) $call['message'], ENT_QUOTES),
            $GLOBALS['wp_test_calls']['_doing_it_wrong'] ?? [],
        ));
        self::assertStringContainsString('The push toggle "consumerSecret"', $notices);
        self::assertStringContainsString('The push key "push"', $notices);
    }

    public function test_a_url_source_s_pin_never_asks_the_filter(): void
    {
        add_filter(Scheduler::PUSH_KEYS_FILTER, static function (): array {
            throw new RuntimeException('asked');
        });

        self::assertSame(
            hash('sha256', (string) wp_json_encode(['url' => self::URL, 'credential' => null])),
            Scheduler::sourcePin(['kind' => 'url', 'url' => self::URL], $this->providers),
        );
    }

    public function test_a_filter_that_answers_no_list_of_names_pins_every_key(): void
    {
        add_filter(Scheduler::PUSH_KEYS_FILTER, static fn (): string => 'push');

        self::assertNotSame($this->pin('woocommerce', ['store' => 's']), $this->pin('woocommerce', ['store' => 's', 'push' => true]));
    }

    public function test_turning_push_on_or_off_pauses_no_schedule_and_another_change_still_does(): void
    {
        self::proKeys();
        $h = new ScheduleHarness([FormProvider::woocommerce()]);
        try {
            $template = $h->template();
            $row = $h->s->sources->create([
                'name'   => 'Shop',
                'kind'   => 'woocommerce',
                'config' => ['store' => 'https://shop.example.com', 'resource' => 'products'],
            ]);
            self::assertIsArray($row);
            $source = (string) $row['id'];
            $id = $h->schedule($template, $source);

            foreach ([true, false] as $push) {
                $current = $h->s->row($source);
                $h->s->sources->update($source, (int) $current['revision'], [
                    'config' => ['store' => 'https://shop.example.com', 'resource' => 'products', 'push' => $push],
                ]);
                $h->scheduler->tick();
                $after = $h->row($id);
                self::assertNotSame('source_changed', $after['pause']['reason'] ?? null, 'push ' . ($push ? 'on' : 'off'));
                self::assertNotSame('SOURCE_CHANGED', $after['lastLaunch']['errorCode'] ?? null);
                if (! $after['enabled']) {
                    // Another refusal (the fake provider) is not this test's; switch it back on.
                    $h->schedules->write($id, (int) $after['version'], ['enabled' => true, 'pause' => null]);
                }
                $h->dueAgain($id);
            }

            $current = $h->s->row($source);
            $h->s->sources->update($source, (int) $current['revision'], [
                'config' => ['store' => 'https://other.example.com', 'resource' => 'products', 'push' => true],
            ]);
            $h->scheduler->tick();
            self::assertSame('source_changed', $h->row($id)['pause']['reason'] ?? null);
        } finally {
            $h->cleanup();
        }
    }
}
