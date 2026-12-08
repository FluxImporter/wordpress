<?php

declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses

namespace {
    if (! class_exists('WP_CLI')) {
        /**
         * WP-CLI's output, for a command's `__invoke`: each call is recorded in `$GLOBALS['wp_test_cli']`, and
         * `error()` ends the command with `WpCliExit` (exit code 1), as WP-CLI's `exit(1)` would.
         */
        class WP_CLI
        {
            public static function log(string $message): void
            {
                $GLOBALS['wp_test_cli'][] = ['log', $message];
            }

            public static function line(string $message = ''): void
            {
                $GLOBALS['wp_test_cli'][] = ['line', $message];
            }

            public static function warning(string $message): void
            {
                $GLOBALS['wp_test_cli'][] = ['warning', $message];
            }

            public static function success(string $message): void
            {
                $GLOBALS['wp_test_cli'][] = ['success', $message];
            }

            public static function error(string $message, bool $exit = true): void
            {
                $GLOBALS['wp_test_cli'][] = ['error', $message];
                if ($exit) {
                    throw new \FluxImporter\Tests\Support\WpCliExit($message, 1);
                }
            }
        }
    }
}

namespace WP_CLI\Utils {
    if (! function_exists('WP_CLI\Utils\get_flag_value')) {
        /**
         * WP-CLI's own: the flag's value as parsed (`--force` true, `--no-force` false, `--force=x` the string
         * "x"), else the default.
         *
         * @param array<string, string|bool> $assoc_args
         */
        function get_flag_value(array $assoc_args, string $flag, mixed $default = null): mixed
        {
            return $assoc_args[$flag] ?? $default;
        }
    }
}
