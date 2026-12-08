<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Ai;

use FluxImporter\Ai\AiRateLimit;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * The hourly limit on AI mapping suggestions (parity slice 13; EmDash `rate-limit.ts`): 30 calls per UTC hour, in one
 * options row written only while it still holds what was read.
 */
final class AiRateLimitTest extends TestCase
{
    private function stored(): ?string
    {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            AiRateLimit::OPTION,
        ));

        return is_string($value) ? $value : null;
    }

    public function test_thirty_calls_an_hour_then_none_until_the_next(): void
    {
        global $wpdb;
        $now = 1_800_000_000; // 2027-01-15T08:00:00Z
        $limit = new AiRateLimit($wpdb, static function () use (&$now): int {
            return $now;
        });

        for ($i = 0; $i < 30; ++$i) {
            self::assertTrue($limit->take(), "call {$i}");
        }
        self::assertFalse($limit->take(), 'the 31st call in the hour');
        self::assertSame('2027-01-15T08:30', $this->stored());
        self::assertSame('off', (string) $wpdb->get_var($wpdb->prepare(
            "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
            AiRateLimit::OPTION,
        )), 'never autoloaded');

        $now += 3600;
        self::assertTrue($limit->take(), 'a new hour counts afresh');
        self::assertSame('2027-01-15T09:1', $this->stored());

        // A clock that steps back reads the stored later hour as another hour, so it never wedges the limit.
        $now -= 7200;
        self::assertTrue($limit->take());
        self::assertSame('2027-01-15T07:1', $this->stored());
    }

    public function test_counts_from_what_another_request_stored(): void
    {
        global $wpdb;
        $limit = new AiRateLimit($wpdb, static fn (): int => 1_800_000_000);
        self::assertTrue($limit->take());

        // Other requests took 28 more calls: this one counts on from the row, not from what it took itself.
        $wpdb->update($wpdb->options, ['option_value' => '2027-01-15T08:29'], ['option_name' => AiRateLimit::OPTION]);
        self::assertTrue($limit->take());
        self::assertSame('2027-01-15T08:30', $this->stored());
        self::assertFalse($limit->take());
    }
}
