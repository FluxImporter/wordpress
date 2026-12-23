<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Sources\Readers\SourcePaths;

/**
 * The dot paths a sample of source records offers, and the paths the Map step and the suggester name a JSON key
 * holding a dot by (`pathOf()`, `resolve()`).
 *
 * This is the inverse of MappingPreviewer::valueAt and must stay in step with it:
 * it emits only paths valueAt can resolve, so it descends associative arrays and
 * stops at scalars and lists. The wizard's own collector emits "items[].name" for a
 * list of objects; valueAt cannot read that, so this one never proposes it.
 */
final class SourceFieldPaths
{
    /**
     * A key path's keys: one in backticks (which can hold a dot), or one without a dot or backtick, each followed by
     * a dot and another key, or by the end.
     */
    private const KEY = '/\G(?:`([^`]+)`|([^.`]+))(?:\.(?!$)|$)/D';

    /** A key JSONata reads unquoted (template-format.md §7.1): a plain name that isn't an operator or a literal. */
    private const PLAIN_NAME = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    /** The plain names JSONata reads as operators or literals, so a path writes them in backticks. */
    private const JSONATA_WORDS = ['and', 'or', 'in', 'true', 'false', 'null'];

    /**
     * The path the Map step and the suggester offer for a JSON or JSON Lines key path (the Source formats page): the
     * keys joined with dots while none holds a dot, a `from` path. Once one does, a JSONata path, which a mapping reads
     * as an expression, with every key that isn't a plain name in backticks (template-format.md §7.1: ``meta.`a.b` ``,
     * `` `product-info`.`No. of units` ``). Null when a key holds a backtick, which no path can name.
     *
     * @param list<string> $keys The keys from the record down.
     */
    public static function pathOf(array $keys): ?string
    {
        $dotted = false;
        foreach ($keys as $key) {
            if (str_contains($key, '`')) {
                return null;
            }
            $dotted = $dotted || str_contains($key, '.');
        }
        if (! $dotted) {
            return implode('.', $keys);
        }

        return implode('.', array_map(
            static fn (string $key): string => 1 === preg_match(self::PLAIN_NAME, $key)
                && ! in_array($key, self::JSONATA_WORDS, true) ? $key : '`' . $key . '`',
            $keys,
        ));
    }

    /**
     * Whether an offered path quotes a key, so a mapping reads it with `expr` rather than `from`.
     */
    public static function isExpression(string $path): bool
    {
        return str_contains($path, '`');
    }

    /**
     * Reads an offered path from a record: a quoted path key by key in a JSON or JSON Lines record, stopping at a
     * list as `SourcePaths::resolve()` does, and any other path with `SourcePaths::resolve()`. `$missing` when it isn't
     * there.
     */
    public static function resolve(mixed $record, string $path, string $format, mixed $missing = null): mixed
    {
        if (! self::isExpression($path) || SourcePaths::isFlat($format) || 'xml' === $format) {
            return SourcePaths::resolve($record, $path, $format, $missing);
        }
        $offset = 0;
        $length = strlen($path);
        $current = $record;
        while ($offset < $length) {
            if (1 !== preg_match(self::KEY, $path, $m, 0, $offset)) {
                return $missing;
            }
            $offset += strlen($m[0]);
            if (is_array($current) && array_is_list($current)) {
                return $current;
            }
            $key = '' !== $m[1] ? $m[1] : ($m[2] ?? '');
            if (! is_array($current) || ! array_key_exists($key, $current)) {
                return $missing;
            }
            $current = $current[$key];
        }

        return $current;
    }

    /**
     * Every path the sample offers, list-valued ones included.
     *
     * @param  list<array<array-key, mixed>> $records
     * @return list<string>                  Unique paths, sorted.
     */
    public function collect(array $records): array
    {
        [$paths] = $this->scan($records);
        return $this->sorted($paths);
    }

    /**
     * The subset of collect() that never resolves to an array — the only paths that can
     * serve as a unique field.
     *
     * `walk()` deliberately emits a path for a list node, because the general field list
     * legitimately wants it: "tags" is a real thing to map from. But
     * `MappingPreviewer::valueAt` resolves such a path to the array itself, and
     * `ImportEngine::composeIdentity()` refuses a non-scalar and returns null — so a
     * list path accepted as a unique field fails *every* record with
     * identity_unresolved and the import cannot run at all. That is the same reasoning
     * that made this collector skip dotted keys: a unique field the engine cannot read
     * is worse than no proposal.
     *
     * A single array reading anywhere in the sample disqualifies the path, list or
     * object alike, because a feed may well be inconsistent about one field. A null
     * value does not: composeIdentity() refuses null for the one record that holds it,
     * the way it refuses an empty string, while the rest of the feed very likely
     * carries a real value — that is a property of this sample, not of the shape.
     *
     * @param  list<array<array-key, mixed>> $records
     * @return list<string>                  Unique scalar-valued paths, sorted.
     */
    public function scalarPaths(array $records): array
    {
        [$paths, $everArray] = $this->scan($records);
        return $this->sorted(array_diff_key($paths, $everArray));
    }

    /**
     * @param  list<array<array-key, mixed>> $records
     * @return array{0: array<string, true>, 1: array<string, true>} The paths worth offering, and the
     *         paths seen holding an array at least once.
     */
    private function scan(array $records): array
    {
        $paths     = [];
        $everArray = [];
        foreach ($records as $record) {
            if (is_array($record)) {
                $this->walk($record, '', $paths, $everArray);
            }
        }
        return [$paths, $everArray];
    }

    /**
     * @param  array<string, true> $paths
     * @return list<string>
     */
    private function sorted(array $paths): array
    {
        $keys = array_keys($paths);
        sort($keys, SORT_STRING);
        // Ensure the list<string> return type: PHP normalizes numeric-string keys to ints,
        // so a field literally named "123" would otherwise break the type contract.
        return array_values(array_map('strval', $keys));
    }

    /**
     * @param array<array-key, mixed> $node
     * @param string                  $prefix    Accumulates the current path.
     * @param array<string, true>     $paths
     * @param array<string, true>     $everArray Paths this walk found holding an array.
     */
    private function walk(array $node, string $prefix, array &$paths, array &$everArray): void
    {
        if (array_is_list($node)) {
            if ('' !== $prefix) {
                $paths[$prefix]     = true;
                $everArray[$prefix] = true;
            }
            return;
        }
        foreach ($node as $key => $value) {
            $strKey = (string) $key;
            // Skip keys containing a literal dot: the dot-path grammar cannot represent such
            // a key unambiguously, and valueAt cannot resolve it. Teaching valueAt to try a
            // literal key first would change behavior for every existing importer (belongs in
            // a separate slice). A source whose field names all contain dots yields no
            // candidates, which is the safe answer. This also prevents collision between
            // 'a.b' as a literal key and 'a' -> 'b' as a nested path.
            if (str_contains($strKey, '.')) {
                continue;
            }
            $path = '' === $prefix ? $strKey : $prefix . '.' . $strKey;
            if (is_array($value)) {
                // Recorded even for an associative node, which is not itself an offered path:
                // another record may hold a scalar under the same name, and that reading must
                // not make the path look safe to key an import on.
                $everArray[$path] = true;
                $this->walk($value, $path, $paths, $everArray);
                continue;
            }
            $paths[$path] = true;
        }
    }
}
