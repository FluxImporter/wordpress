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
     * Whether a user meta key holds a user's roles or level on a site (Ruling 59): `<prefix>capabilities` or
     * `<prefix>user_level`, where `<prefix>` is the database's base prefix, alone (a single site, or a network's main
     * site) or followed by a site ID and `_` (every other site of a network). The key is folded as the meta column's
     * collation compares it (case, accents, ignorable characters and trailing spaces), so a look-alike key that the
     * database would store under the same name is caught too. An import never writes these.
     */
    public static function isCapabilityKey(string $key, string $tablePrefix): bool
    {
        $folded = static function (string $text): string {
            $text = strtr($text, SlugFolding::MAP);
            $text = (string) preg_replace('/[\p{Mn}\p{Cf}]/u', '', $text);

            return rtrim(mb_strtolower($text), ' ');
        };

        return 1 === preg_match(
            '/^' . preg_quote($folded($tablePrefix), '/') . '(?:[0-9]+_)?(?:capabilities|user_level)$/D',
            $folded($key),
        );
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
