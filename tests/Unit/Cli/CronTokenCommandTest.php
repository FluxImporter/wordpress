<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Cli;

use FluxImporter\Cli\CronTokenCommand;
use FluxImporter\Schedules\CronToken;
use PHPUnit\Framework\TestCase;

/**
 * `wp flux-importer cron-token [--revoke]` (spec C14): prints a new token once, with the request a cron sends.
 */
final class CronTokenCommandTest extends TestCase
{
    public function test_prints_a_new_token_once_and_revokes_it(): void
    {
        $GLOBALS['wp_test_cli'] = [];
        $tokens = new CronToken();
        $command = new CronTokenCommand($tokens);

        $command([], []);

        $out = $GLOBALS['wp_test_cli'];
        $all = implode("\n", array_column($out, 1));
        self::assertSame(1, preg_match('/\b([0-9a-f]{64})\b/', $all, $m), $all);
        $token = $m[1];
        self::assertTrue($tokens->verify($token));
        self::assertSame(1, substr_count($all, $token), 'the token is printed once');
        self::assertStringContainsString('X-Flux-Cron-Token: ' . $token, $all);
        self::assertStringContainsString('chmod 600', $all);
        $crontab = array_values(array_filter(
            array_column($out, 1),
            static fn (string $line): bool => str_contains($line, 'curl -s'),
        ));
        self::assertCount(1, $crontab, $all);
        self::assertStringContainsString('-H @$HOME/.flux-cron-header', $crontab[0], 'curl reads the header from the file');
        self::assertStringNotContainsString($token, $crontab[0], 'never on a command line, where ps shows it');
        self::assertStringContainsString('/wp-json/flux-importer/v1/cron', $crontab[0]);
        self::assertStringContainsString('It is not shown again.', $all);

        $GLOBALS['wp_test_cli'] = [];
        $command([], ['revoke' => true]);
        self::assertFalse($tokens->exists());
        self::assertSame([['success', 'The cron token is revoked.']], $GLOBALS['wp_test_cli']);
    }
}
