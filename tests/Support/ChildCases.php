<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Expressions\JsonValue;
use stdClass;

/**
 * `tests/Fixtures/shared/children-cases.json` (template-format.md §13) read for WordPress: EmDash's templates write
 * collections, which WordPress reads as post types of the same names, with `title` (and a tutor's `name`) as the
 * post title, every other field as meta of its own name, and the parent field `course` as the meta `_course_id`.
 */
final class ChildCases
{
    public const FIXTURE = __DIR__ . '/../Fixtures/shared/children-cases.json';

    /** The parent link's meta key on WordPress. */
    public const PARENT_META = '_course_id';

    /**
     * The fixture as `JsonValue::decode` reads it (records), and as `decodeTemplate` reads it (templates).
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public static function load(): array
    {
        $json = (string) file_get_contents(self::FIXTURE);
        $values = JsonValue::decode($json);
        $templates = JsonValue::decodeTemplate($json);

        return [is_array($values) ? $values : [], is_array($templates) ? $templates : []];
    }

    /**
     * An EmDash template of the fixture, as WordPress writes it.
     *
     * @param  array<string, mixed>|stdClass $template In `decodeTemplate` form.
     * @return array<string, mixed>
     */
    public static function template(array|stdClass $template): array
    {
        $t = self::arr($template);
        $collection = $t['collection'] ?? null;
        unset($t['collection'], $t['locale']);
        if (is_string($collection)) {
            $t = ['target' => ['entity' => 'post', 'postType' => $collection]] + $t;
        }
        if (isset($t['fields'])) {
            $t['fields'] = self::fields($t['fields']);
        }
        if (isset($t['children'])) {
            $maps = [];
            foreach (self::arr($t['children']) as $name => $map) {
                $map = self::arr($map);
                $collection = $map['collection'] ?? null;
                unset($map['collection'], $map['locale']);
                if (is_string($collection)) {
                    $map = ['target' => ['entity' => 'post', 'postType' => $collection]] + $map;
                }
                if (isset($map['fields'])) {
                    $map['fields'] = self::fields($map['fields']);
                }
                if ('course' === ($map['parent'] ?? null)) {
                    $map['parent'] = 'meta:' . self::PARENT_META;
                }
                $maps[(string) $name] = $map;
            }
            $t['children'] = $maps;
        }

        return $t;
    }

    /**
     * A template problem of the fixture as WordPress words it: EmDash's collection checks are post type checks here.
     */
    public static function problem(string $problem): string
    {
        $problem = (string) preg_replace(
            '/^(children\.\w+)\.collection: a child map can\'t write to the template\'s collection and locale$/',
            '$1.target: a child map can\'t write to the template\'s post type',
            $problem,
        );

        return (string) preg_replace(
            '/^(children\.\w+)\.collection: a child map can\'t write to the same collection and locale as (.*)$/',
            '$1.target: a child map can\'t write to the same post type as $2',
            $problem,
        );
    }

    /**
     * A fixture field name as a WordPress field target.
     */
    public static function field(string $name): string
    {
        return match ($name) {
            'title', 'name' => 'post_title',
            'course' => 'meta:' . self::PARENT_META,
            default => 'meta:' . $name,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(mixed $fields): array
    {
        $out = [];
        foreach (self::arr($fields) as $name => $mapping) {
            $out[self::field((string) $name)] = $mapping;
        }

        return $out;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function arr(mixed $value): array
    {
        return $value instanceof stdClass ? get_object_vars($value) : (array) $value;
    }
}
