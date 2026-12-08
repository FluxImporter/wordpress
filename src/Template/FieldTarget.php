<?php

declare(strict_types=1);

namespace FluxImporter\Template;

/**
 * Where a key of `fields` writes on WordPress (template-format.md §3): a core field of the entity, `meta:<key>`,
 * `acf:<field>`, or `<prefix>:<name>` of a destination registered under that prefix.
 */
final class FieldTarget
{
    /**
     * @var array<string, list<string>> The rewrite's core fields, less the ones the top-level `slug` writes;
     *      `post_thumbnail` is the featured image (template-format.md §3), which only an `image` mapping writes.
     */
    public const CORE = [
        'post' => [
            'post_title', 'post_content', 'post_excerpt', 'post_status', 'post_date', 'post_author', 'post_parent',
            'menu_order', 'post_thumbnail',
        ],
        'user' => [
            'user_login', 'user_email', 'user_pass', 'display_name', 'first_name', 'last_name', 'description',
            'user_url', 'role',
        ],
        'term' => ['name', 'description', 'parent'],
    ];

    /** @var array<string, string> The core field the top-level `slug` writes, by entity. */
    public const SLUG_FIELD = ['post' => 'post_name', 'user' => 'user_nicename', 'term' => 'slug'];

    public const MAX_KEY_LENGTH = 200;

    /** The problem and record error for a meta key that would grant roles or capabilities (Ruling 59). */
    public const CAPABILITY_META = 'capability_meta';

    /** The problem and record error for a meta key WordPress would store without its backslashes (Ruling 60). */
    public const BACKSLASH_KEY = 'meta_key_backslash';

    /** The problem and record error for a user meta key that isn't plain ASCII (Ruling 62). */
    public const INVALID_USER_KEY = 'meta_key_invalid';

    /** What a key written to a user may be (Ruling 62): plain ASCII, so the database compares it exactly as PHP. */
    public const USER_KEY = '/^[A-Za-z0-9_-]+$/D';

    private const ENTITY_NAMES = ['post' => 'a post', 'user' => 'a user', 'term' => 'a term'];

    private function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly ?string $prefix = null
    ) {
    }

    /**
     * The target of `$key` for `$entity`, or the problem with it.
     *
     * @param array<string, \FluxImporter\Destination\PrefixedFieldInterface> $prefixes
     */
    public static function parse(string $key, string $entity, array $prefixes): self|string
    {
        if (mb_strlen($key) > self::MAX_KEY_LENGTH) {
            return 'A field key is at most ' . self::MAX_KEY_LENGTH . ' characters';
        }
        $colon = strpos($key, ':');
        if (false === $colon) {
            if (in_array($key, self::CORE[$entity] ?? [], true)) {
                return new self('core', $key);
            }
            if ((self::SLUG_FIELD[$entity] ?? null) === $key) {
                return sprintf('"%s" is written by the top-level "slug"', $key);
            }

            return sprintf(
                '"%s" is not a core field of %s; meta keys take the "meta:" prefix',
                $key,
                self::ENTITY_NAMES[$entity] ?? $entity,
            );
        }
        $prefix = substr($key, 0, $colon);
        $name = substr($key, $colon + 1);
        $length = mb_strlen($name);
        if ('meta' === $prefix) {
            return $length < 1 || $length > 195 ? 'A meta key is 1 to 195 characters' : new self('meta', $name);
        }
        if ('acf' === $prefix) {
            return $length < 1 || $length > 196 ? 'An ACF field is 1 to 196 characters' : new self('acf', $name);
        }
        $destination = $prefixes[$prefix] ?? null;
        if (null === $destination) {
            return sprintf('No destination is registered for the prefix "%s"', $prefix);
        }
        if ('' === $name) {
            return sprintf('"%s" names no field after its prefix', $key);
        }
        if (! in_array($entity, $destination->entityTypes(), true)) {
            $what = self::ENTITY_NAMES[$entity] ?? $entity;
            return sprintf('The "%s" destination doesn\'t write to %s', $prefix, $what);
        }

        return new self('prefix', $name, $prefix);
    }

    /**
     * The meta key WordPress stores for `$name` (Ruling 60): `update_metadata()` and `delete_metadata()` run the key
     * through `wp_unslash()`, which on a string is `stripslashes()`, so `wp_\\capabilities` is stored as
     * `wp_capabilities`.
     */
    public static function storedKey(string $name): string
    {
        return stripslashes($name);
    }

    /**
     * Whether a user meta key holds a user's roles or level on a site (Rulings 59, 60): `<prefix>capabilities` or
     * `<prefix>user_level`, where `<prefix>` is the database's base prefix, alone (a single site, or a network's main
     * site) or followed by a site ID and `_` (every other site of a network). The key is taken as WordPress stores it
     * (`storedKey()`), then folded as the meta column's collation compares it (case, accents, ignorable characters and
     * trailing spaces), so a look-alike key that the database would store under the same name is caught too.
     */
    public static function isCapabilityKey(string $key, string $tablePrefix): bool
    {
        return 1 === preg_match(
            '/^' . preg_quote(self::folded($tablePrefix), '/') . '(?:[0-9]+_)?(?:capabilities|user_level)$/D',
            self::folded(self::storedKey($key)),
        );
    }

    /**
     * The problem with a key a meta-writing target would store (Rulings 59, 60, 62), or null:
     * - every `meta:`, `acf:` and registered destination's key must be stored as written: a key `wp_unslash()` changes
     *   is `meta_key_backslash`;
     * - a key written to a user must be plain ASCII (`USER_KEY`), so no look-alike can collate with a key that holds
     *   roles: anything else is `meta_key_invalid`;
     * - on a user target, a key that holds roles and capabilities (`$isCapability`, given the stored key) is
     *   `capability_meta`.
     *
     * @param  callable(string): bool $isCapability
     * @return array{code: string, message: string}|null
     */
    public static function metaKeyProblem(string $entity, self $target, callable $isCapability): ?array
    {
        if ('meta' !== $target->kind && 'acf' !== $target->kind && 'prefix' !== $target->kind) {
            return null;
        }
        $stored = self::storedKey($target->name);
        if ($stored !== $target->name) {
            return [
                'code' => self::BACKSLASH_KEY,
                'message' => sprintf(
                    '"%s" would be stored as "%s": WordPress removes backslashes from meta keys; write it '
                        . 'without them',
                    $target->name,
                    $stored,
                ),
            ];
        }
        if ('user' !== $entity) {
            return null;
        }
        if (1 !== preg_match(self::USER_KEY, $stored)) {
            return [
                'code' => self::INVALID_USER_KEY,
                'message' => sprintf(
                    '"%s" isn\'t a key an import writes to a user: use letters a-z and A-Z, digits, "_" and "-" only',
                    $target->name,
                ),
            ];
        }
        if ($isCapability($stored)) {
            return [
                'code' => self::CAPABILITY_META,
                'message' => sprintf(
                    '"%s" holds a user\'s roles and capabilities, so an import can\'t write it; map the role to role',
                    $target->name,
                ),
            ];
        }

        return null;
    }

    /**
     * A key as the meta column's collation compares it, near enough: NFKD-folded (SlugFolding), marks and format
     * characters removed, lower case, trailing spaces dropped.
     */
    private static function folded(string $text): string
    {
        $text = strtr($text, SlugFolding::MAP);
        $text = (string) preg_replace('/[\p{Mn}\p{Cf}]/u', '', $text);

        return rtrim(mb_strtolower($text), ' ');
    }

    /**
     * A `meta:` target for the key, as a registered destination names the meta keys it stores
     * (`JournaledFieldInterface::metaKeys()`), so they are judged as `meta:` keys are.
     */
    public static function meta(string $key): self
    {
        return new self('meta', $key);
    }

    /**
     * Whether `$key` is a valid target for some entity: how a template without a `target` (one from EmDash) is
     * checked, besides EmDash's own field slugs.
     *
     * @param array<string, \FluxImporter\Destination\PrefixedFieldInterface> $prefixes
     */
    public static function validForSomeEntity(string $key, array $prefixes): bool
    {
        foreach (array_keys(self::CORE) as $entity) {
            if (self::parse($key, $entity, $prefixes) instanceof self) {
                return true;
            }
        }

        return false;
    }
}
