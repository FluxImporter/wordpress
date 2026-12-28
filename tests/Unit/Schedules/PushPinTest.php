<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Schedules;

use FluxImporter\Schedules\Scheduler;
use FluxImporter\Tests\Support\ScheduleHarness;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The keys push owns are left out of a schedule's source pin (`connectors.md` §11.6): turning push on or off, or
 * setting or rotating a push-only secret, pauses no schedule, and every other config change pins as before. An add-on
 * that owns push names the keys through `Scheduler::PUSH_KEYS_FILTER`. The shared cases are
 * `tests/Fixtures/shared/push/pin-cases.json`.
 */
final class PushPinTest extends TestCase
{
    private const URL = 'https://example.com/feed.csv';

    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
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
        $before = Scheduler::sourcePin(['kind' => $case['kind'], 'config' => $case['before']]);
        $after = Scheduler::sourcePin(['kind' => $case['kind'], 'config' => $case['after']]);

        self::assertSame($case['samePin'], $before === $after);
    }

    public function test_a_config_without_push_keys_keeps_the_pin_older_versions_stored(): void
    {
        self::proKeys();
        $config = ['shop' => 's', 'auth' => 'token', 'credentials' => ['token' => 'shop-token']];
        $legacy = hash('sha256', (string) wp_json_encode(['kind' => 'shopify', 'config' => $config]));

        self::assertSame($legacy, Scheduler::sourcePin(['kind' => 'shopify', 'config' => $config]));
    }

    public function test_without_the_filter_every_key_pins(): void
    {
        $off = Scheduler::sourcePin(['kind' => 'woocommerce', 'config' => ['store' => 's']]);
        $on = Scheduler::sourcePin(['kind' => 'woocommerce', 'config' => ['store' => 's', 'push' => true]]);

        self::assertNotSame($off, $on);
    }

    public function test_a_url_source_s_pin_never_asks_the_filter(): void
    {
        add_filter(Scheduler::PUSH_KEYS_FILTER, static function (): array {
            throw new RuntimeException('asked');
        });

        self::assertSame(
            hash('sha256', (string) wp_json_encode(['url' => self::URL, 'credential' => null])),
            Scheduler::sourcePin(['kind' => 'url', 'url' => self::URL]),
        );
    }

    public function test_a_filter_that_answers_no_list_of_names_pins_every_key(): void
    {
        add_filter(Scheduler::PUSH_KEYS_FILTER, static fn (): string => 'push');
        $off = Scheduler::sourcePin(['kind' => 'woocommerce', 'config' => ['store' => 's']]);
        $on = Scheduler::sourcePin(['kind' => 'woocommerce', 'config' => ['store' => 's', 'push' => true]]);

        self::assertNotSame($off, $on);
    }

    public function test_turning_push_on_or_off_pauses_no_schedule_and_another_change_still_does(): void
    {
        self::proKeys();
        $h = new ScheduleHarness();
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
