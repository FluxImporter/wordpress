<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Base class for the real-WordPress suite: every test starts from the same state, whatever ran before it.
 *
 * Each test runs inside a database transaction that is rolled back afterwards, as WP_UnitTestCase does. The object
 * cache is flushed and the current user reset to nobody, so cached options and a user set by one test can't leak.
 *
 * MySQL commits implicitly on DDL (CREATE, ALTER, DROP TABLE), which ends the transaction. A test that creates or
 * alters tables, a migration test for instance, must drop or restore them itself in tearDown().
 */
abstract class TestCase extends PHPUnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        global $wpdb;
        $wpdb->query('SET autocommit = 0');
        $wpdb->query('START TRANSACTION');

        wp_cache_flush();
        wp_set_current_user(0);
        if (is_multisite() && ! str_starts_with(static::class, __NAMESPACE__ . '\\Multisite\\')) {
            // The single-site suite, run on a network's main site, checks what a single site does. A network's
            // sign-up rules (usernames of lowercase letters and digits, an email address) would refuse its users'
            // logins; the multisite suite checks those rules (`Multisite\NetworkUsersTest`).
            add_filter('wpmu_validate_user_signup', [self::class, 'signupAsOnASingleSite']);
        }
    }

    /**
     * @param  array<string, mixed> $result
     * @return array<string, mixed>
     */
    public static function signupAsOnASingleSite(array $result): array
    {
        $result['errors'] = new \WP_Error();

        return $result;
    }

    protected function tearDown(): void
    {
        global $wpdb;
        remove_filter('wpmu_validate_user_signup', [self::class, 'signupAsOnASingleSite']);
        $wpdb->query('ROLLBACK');
        $wpdb->query('SET autocommit = 1');

        wp_cache_flush();
        wp_set_current_user(0);

        parent::tearDown();
    }

    /**
     * HTML that went through kses, compared in a form every supported WordPress writes alike. From 7.2, kses
     * serialises through the HTML API: attributes in name order, void tags without a `/`, and `'` as `&#39;`. Earlier
     * versions keep the source's order and form. Both sides are brought to one form; nothing else is forgiven.
     */
    protected static function assertSameHtml(string $expected, string $actual, string $message = ''): void
    {
        self::assertSame(self::canonicalHtml($expected), self::canonicalHtml($actual), $message);
    }

    protected static function assertStringContainsHtml(string $needle, string $haystack, string $message = ''): void
    {
        self::assertStringContainsString(self::canonicalHtml($needle), self::canonicalHtml($haystack), $message);
    }

    /**
     * Every start tag with its attributes sorted by name, double-quoted, and no self-closing `/`; `&#039;` as `&#39;`.
     */
    protected static function canonicalHtml(string $html): string
    {
        $attribute = '([^\s=/>]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+))?';

        return (string) preg_replace_callback(
            '#<([a-zA-Z][a-zA-Z0-9-]*)((?:\s+' . $attribute . ')*)\s*/?>#',
            static function (array $tag) use ($attribute): string {
                preg_match_all('#' . $attribute . '#', $tag[2], $found, PREG_SET_ORDER);
                $attributes = [];
                foreach ($found as $one) {
                    $name = strtolower($one[1]);
                    if (array_key_exists($name, $attributes)) {
                        continue; // HTML keeps the first of a repeated attribute.
                    }
                    $value = $one[2] ?? null;
                    if (null !== $value && 1 === preg_match('/^(["\'])(.*)\1$/s', $value, $quoted)) {
                        $value = $quoted[2]; // One outer pair of quotes, never a quote inside the value.
                    }
                    $attributes[$name] = $value;
                }
                ksort($attributes);
                $out = '<' . strtolower($tag[1]);
                foreach ($attributes as $name => $value) {
                    $out .= ' ' . $name . (null === $value ? '' : '="' . $value . '"');
                }

                return $out . '>';
            },
            str_replace('&#039;', '&#39;', $html),
        );
    }
}
