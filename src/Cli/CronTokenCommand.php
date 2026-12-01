<?php

declare(strict_types=1);

namespace FluxImporter\Cli;

use FluxImporter\Schedules\CronToken;
use WP_CLI;

/**
 * Makes the real-cron endpoint's token, shown this once, or revokes it (spec C14).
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
        WP_CLI::log('A new cron token. It is not shown again. Have a cron send it every minute or five:');
        WP_CLI::log(sprintf(
            "curl -s -X POST -H '%s: %s' %s",
            CronToken::HEADER,
            $token,
            rest_url('flux-importer/v1/cron'),
        ));
        WP_CLI::success('Any token made before is revoked.');
    }
}
