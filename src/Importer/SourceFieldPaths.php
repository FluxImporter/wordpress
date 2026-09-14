<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

/**
 * The dot paths a sample of source records offers.
 *
 * This is the inverse of MappingPreviewer::valueAt and must stay in step with it:
 * it emits only paths valueAt can resolve, so it descends associative arrays and
 * stops at scalars and lists. The wizard's own collector emits "items[].name" for a
 * list of objects; valueAt cannot read that, so this one never proposes it.
 */
final class SourceFieldPaths
{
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
