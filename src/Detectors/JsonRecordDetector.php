<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

final class JsonRecordDetector implements RecordPathDetectorInterface
{
    /**
     * @param  array<string, mixed> $config Expects `body` (string JSON) or `data` (pre-decoded array).
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array
    {
        $data = $config['data'] ?? null;
        if (null === $data && isset($config['body'])) {
            $decoded = json_decode((string) $config['body'], true);
            if (! is_array($decoded)) {
                return [];
            }
            $data = $decoded;
        }
        if (! is_array($data)) {
            return [];
        }

        $candidates = [];
        $this->walk($data, '', $candidates);

        usort($candidates, static fn (array $a, array $b): int => $b['sample_count'] <=> $a['sample_count']);
        return array_slice($candidates, 0, 10);
    }

    /**
     * @phpstan-param list<array{path: string, sample_count: int, sample_keys: list<string>}> $out
     */
    private function walk(mixed $node, string $path, array &$out): void
    {
        if (! is_array($node)) {
            return;
        }

        if ($this->isListOfHomogeneousObjects($node)) {
            /** @var array<string, mixed> $first */
            $first = $node[0];
            $out[] = [
                'path'         => $path,
                'sample_count' => count($node),
                'sample_keys'  => array_map('strval', array_keys($first)),
            ];
        }

        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $next = ('' === $path) ? (string) $key : $path . '.' . $key;
                $this->walk($child, $next, $out);
            }
        }
    }

    /**
     * @param array<int|string, mixed> $node
     */
    private function isListOfHomogeneousObjects(array $node): bool
    {
        if (count($node) < 2 || ! array_is_list($node)) {
            return false;
        }
        $firstKeys = null;
        foreach ($node as $child) {
            if (! is_array($child) || array_is_list($child)) {
                return false;
            }
            $keys = array_keys($child);
            if (null === $firstKeys) {
                $firstKeys = $keys;
                continue;
            }
            if ($keys !== $firstKeys) {
                return false;
            }
        }
        return true;
    }
}
