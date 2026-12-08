<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Destination\PrefixedFieldInterface;
use FluxImporter\Template\FieldTarget;
use PHPUnit\Framework\TestCase;

/**
 * Field targets on WordPress (template-format.md §3, spec S10).
 */
final class FieldTargetTest extends TestCase
{
    public function test_core_meta_acf_and_prefixed_targets(): void
    {
        $prefixes = ['woo' => self::destination(['post'])];

        $core = FieldTarget::parse('post_title', 'post', $prefixes);
        $meta = FieldTarget::parse('meta:_price', 'post', $prefixes);
        $acf = FieldTarget::parse('acf:hero', 'user', $prefixes);
        $woo = FieldTarget::parse('woo:regular_price', 'post', $prefixes);

        self::assertInstanceOf(FieldTarget::class, $core);
        self::assertSame(['core', 'post_title', null], [$core->kind, $core->name, $core->prefix]);
        self::assertInstanceOf(FieldTarget::class, $meta);
        self::assertSame(['meta', '_price'], [$meta->kind, $meta->name]);
        self::assertInstanceOf(FieldTarget::class, $acf);
        self::assertSame(['acf', 'hero'], [$acf->kind, $acf->name]);
        self::assertInstanceOf(FieldTarget::class, $woo);
        self::assertSame(['prefix', 'regular_price', 'woo'], [$woo->kind, $woo->name, $woo->prefix]);
    }

    public function test_problems_name_what_is_wrong(): void
    {
        $prefixes = ['woo' => self::destination(['post'])];

        self::assertSame(
            '"price" is not a core field of a post; meta keys take the "meta:" prefix',
            FieldTarget::parse('price', 'post', $prefixes),
        );
        self::assertSame('"slug" is written by the top-level "slug"', FieldTarget::parse('slug', 'term', $prefixes));
        self::assertSame('A meta key is 1 to 195 characters', FieldTarget::parse('meta:', 'post', $prefixes));
        self::assertInstanceOf(FieldTarget::class, FieldTarget::parse('meta:' . str_repeat('k', 195), 'post', $prefixes));
        self::assertSame('An ACF field is 1 to 196 characters', FieldTarget::parse('acf:', 'post', $prefixes));
        self::assertSame('No destination is registered for the prefix "pods"', FieldTarget::parse('pods:x', 'post', $prefixes));
        self::assertSame('"woo:" names no field after its prefix', FieldTarget::parse('woo:', 'post', $prefixes));
        self::assertSame('The "woo" destination doesn\'t write to a user', FieldTarget::parse('woo:x', 'user', $prefixes));
        self::assertSame('A field key is at most 200 characters', FieldTarget::parse(str_repeat('a', 201), 'post', $prefixes));
    }

    public function test_a_key_valid_for_some_entity(): void
    {
        self::assertTrue(FieldTarget::validForSomeEntity('user_email', []));
        self::assertTrue(FieldTarget::validForSomeEntity('meta:x', []));
        self::assertFalse(FieldTarget::validForSomeEntity('price', []));
        self::assertFalse(FieldTarget::validForSomeEntity('woo:x', []));
    }

    public function test_a_key_is_judged_as_wordpress_stores_it(): void
    {
        $prefixes = ['crm' => self::destination(['user', 'post'])];
        $caps = static fn (string $key): bool => FieldTarget::isCapabilityKey($key, 'wp_');
        $problem = static function (string $key, string $entity) use ($prefixes, $caps): ?string {
            $target = FieldTarget::parse($key, $entity, $prefixes);
            self::assertInstanceOf(FieldTarget::class, $target, $key);

            return FieldTarget::metaKeyProblem($entity, $target, $caps)['code'] ?? null;
        };

        self::assertSame('wp_capabilities', FieldTarget::storedKey('wp_\capabilities'));
        self::assertSame('wp_\capabilities', FieldTarget::storedKey('wp_\\\capabilities'), 'one level is removed');
        self::assertTrue(FieldTarget::isCapabilityKey('wp_\capabilities', 'wp_'), 'as stored');
        self::assertSame('meta_key_backslash', $problem('meta:wp_\capabilities', 'user'));
        self::assertSame('meta_key_backslash', $problem('meta:wp_\\\capabilities', 'user'), 'a double backslash');
        self::assertSame('meta_key_backslash', $problem('acf:wp_\user_level', 'user'));
        self::assertSame('meta_key_backslash', $problem('crm:wp_\capabilities', 'user'), 'a registered destination');
        self::assertSame('meta_key_backslash', $problem('meta:price\_old', 'post'), 'any meta key is stored as written');
        self::assertSame('capability_meta', $problem('meta:wp_capabilities', 'user'));
        self::assertSame('capability_meta', $problem('acf:wp_2_capabilities', 'user'));
        self::assertSame('capability_meta', $problem('crm:wp_user_level', 'user'));
        self::assertNull($problem('meta:wp_myplugin_capabilities', 'user'), 'a plugin\'s own key holds no roles');
        self::assertNull($problem('crm:wp_capabilities', 'post'), 'a post grants nothing');
        self::assertSame('meta_key_backslash', $problem('crm:notes\x', 'post'), 'every destination stores as written');
        // Ruling 62: a key written to a user is plain ASCII, so no look-alike reaches the database.
        self::assertSame('meta_key_invalid', $problem("meta:wp_\u{0662}_capabilities", 'user'), 'an Arabic-Indic digit');
        self::assertSame('meta_key_invalid', $problem("meta:wp_2\u{FF3F}capabilities", 'user'), 'a fullwidth low line');
        self::assertSame('meta_key_invalid', $problem("acf:caf\u{00E9}_notes", 'user'), 'any non-ASCII key');
        self::assertSame('meta_key_invalid', $problem('meta:wp_capabilities ', 'user'), 'a trailing space');
        self::assertSame('meta_key_invalid', $problem('crm:has space', 'user'));
        self::assertNull($problem('meta:billing_phone-2', 'user'), 'an ordinary plugin key');
        self::assertNull($problem("meta:caf\u{00E9}_notes", 'post'), 'post meta keeps its own rules');
    }

    /**
     * @param list<string> $entities
     */
    private static function destination(array $entities): PrefixedFieldInterface
    {
        return new class ($entities) implements PrefixedFieldInterface {
            /**
             * @param list<string> $entities
             */
            public function __construct(private readonly array $entities)
            {
            }

            public function entityTypes(): array
            {
                return $this->entities;
            }

            public function write(string $entity, int $id, string $name, mixed $value): void
            {
            }
        };
    }

    public function test_capability_keys_under_every_site_prefix_and_as_the_database_compares_them(): void
    {
        foreach (
            [
                'wp_capabilities', 'wp_user_level', 'wp_2_capabilities', 'wp_15_user_level', 'WP_Capabilities',
                "wp_capabilities  ", "wp_capabiliti\u{00E9}s", "wp_capa\u{00AD}bilities",
            ] as $key
        ) {
            self::assertTrue(FieldTarget::isCapabilityKey($key, 'wp_'), $key);
        }
        foreach (['capabilities', 'user_level', 'wp_capabilities_backup', 'other_capabilities', 'wp_x_capabilities'] as $key) {
            self::assertFalse(FieldTarget::isCapabilityKey($key, 'wp_'), $key);
        }
        self::assertTrue(FieldTarget::isCapabilityKey('shop7_3_capabilities', 'shop7_'), 'the site\'s own prefix');
        self::assertFalse(FieldTarget::isCapabilityKey('wp_capabilities', 'shop7_'));
        self::assertTrue(FieldTarget::isCapabilityKey('capabilities', ''), 'an empty table prefix leaves the key unprefixed');
    }
}
