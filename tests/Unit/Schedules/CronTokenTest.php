<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Schedules;

use FluxImporter\Schedules\CronToken;
use PHPUnit\Framework\TestCase;

/**
 * The real-cron token (spec C14): 32 random bytes, shown once, stored as its SHA-256, compared in constant time.
 */
final class CronTokenTest extends TestCase
{
    public function test_token_is_shown_once_and_stored_hashed(): void
    {
        $tokens = new CronToken();
        self::assertFalse($tokens->exists());
        self::assertFalse($tokens->verify('anything'));
        self::assertFalse($tokens->verify(null));

        $token = $tokens->create();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        self::assertTrue($tokens->exists());
        self::assertSame(hash('sha256', $token), get_option(CronToken::OPTION));
        self::assertStringNotContainsString($token, (string) json_encode($GLOBALS['wp_test_options'] ?? []));
        self::assertTrue($tokens->verify($token));
        self::assertFalse($tokens->verify(strtoupper($token)));
        self::assertFalse($tokens->verify($token . ' '));
        self::assertFalse($tokens->verify(''));
        self::assertFalse($tokens->verify(hash('sha256', $token)), 'the stored hash is not the token');

        $again = $tokens->create();
        self::assertNotSame($token, $again);
        self::assertFalse($tokens->verify($token), 'a new token replaces the old');

        $tokens->revoke();
        self::assertFalse($tokens->exists());
        self::assertFalse($tokens->verify($again));
    }
}
