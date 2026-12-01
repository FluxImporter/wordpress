<?php

declare(strict_types=1);

namespace FluxImporter\Cli;

use FluxImporter\Schedules\CronToken;
use WP_CLI;

/**
 * Makes the real-cron endpoint's token, shown this once, or revokes it (spec C14). The crontab line it suggests reads
 * the header from a file of mode 600, never the token on a command line, which `ps` shows.
 *
 * ## OPTIONS
 *
 * [--revoke]
 * : Revoke the token instead; the endpoint then refuses every request.
 *
 * ## EXAMPLES
 *
 *     wp flux-importer cron-token
 *     wp flux-importer cron-token --revoke
 */
final class CronTokenCommand
{
    public function __construct(private readonly CronToken $token)
    {
    }

    /**
     * @param list<string>               $args
     * @param array<string, string|bool> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        unset($args);
        if (true === ($assoc['revoke'] ?? false)) {
            $this->token->revoke();
            WP_CLI::success('The cron token is revoked.');
            return;
        }
        $token = $this->token->create();
        WP_CLI::log('A new cron token. It is not shown again.');
        WP_CLI::log('Save the next line, alone, in a file only the cron\'s user can read, such as');
        WP_CLI::log('~/.flux-cron-header, and run chmod 600 on it:');
        WP_CLI::log(CronToken::HEADER . ': ' . $token);
        WP_CLI::log('Then add this crontab line. curl (7.55 or later) reads the header from the file, so the token is');
        WP_CLI::log('never on a command line, where ps would show it to other users of the server:');
        WP_CLI::log(sprintf(
            '*/5 * * * * curl -s -X POST -H @$HOME/.flux-cron-header %s',
            rest_url('flux-importer/v1/cron'),
        ));
        WP_CLI::success('Any token made before is revoked.');
    }
}
