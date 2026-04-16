<?php

declare(strict_types=1);

namespace FluxImporter\Api\Services;

final class JsonProcessor
{
    /**
     * @return array<mixed>
     * @throws \JsonException On invalid input.
     */
    public function decode(string $json): array
    {
        /** @var array<mixed> $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        return $decoded;
    }

    /**
     * Navigate dot-notation path; return a list of records.
     *
     * @param array<mixed> $decoded
     * @return list<array<string, mixed>>
     */
    public function extract(array $decoded, string $path = ''): array
    {
        $node = $decoded;
        if ('' !== $path) {
            foreach (explode('.', $path) as $segment) {
                if (! is_array($node) || ! array_key_exists($segment, $node)) {
                    return [];
                }
                $node = $node[$segment];
            }
        }

        if (! is_array($node)) {
            return [];
        }

        // If the node is already a list of associative arrays, return it directly.
        if (array_is_list($node)) {
            /** @var list<array<string, mixed>> $list */
            $list = array_values(array_filter($node, 'is_array'));
            return $list;
        }

        // Single associative record → wrap in list.
        /** @var array<string, mixed> $record */
        $record = $node;
        return [$record];
    }
}
