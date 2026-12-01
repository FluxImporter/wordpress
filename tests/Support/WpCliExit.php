<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use RuntimeException;

/**
 * Thrown by the test `WP_CLI::error()` where WP-CLI would exit; the code is the exit status.
 */
final class WpCliExit extends RuntimeException
{
}
