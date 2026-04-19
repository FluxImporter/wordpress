<?php

declare(strict_types=1);

namespace FluxImporter\Detectors;

use DOMDocument;
use DOMElement;
use DOMNodeList;
use FluxImporter\Utils\FilesystemReader;
use Throwable;

final class XmlRecordDetector implements RecordPathDetectorInterface
{
    public function __construct(private readonly FilesystemReader $reader)
    {
    }

    /**
     * @param  array<string, mixed> $config Expects `path` (filesystem path to XML).
     * @return list<array{path: string, sample_count: int, sample_keys: list<string>}>
     */
    public function detect(array $config): array
    {
        $path = (string) ($config['path'] ?? '');
        if ('' === $path) {
            return [];
        }

        try {
            $xml = $this->reader->read($path);
        } catch (Throwable) {
            return [];
        }

        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $loaded = $doc->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (false === $loaded || null === $doc->documentElement) {
            return [];
        }

        $candidates = [];
        $this->walk($doc->documentElement, '/' . $doc->documentElement->nodeName, $candidates);

        usort($candidates, static fn (array $a, array $b): int => $b['sample_count'] <=> $a['sample_count']);
        return array_slice($candidates, 0, 10);
    }

    /**
     * @phpstan-param list<array{path: string, sample_count: int, sample_keys: list<string>}> $out
     */
    private function walk(DOMElement $node, string $path, array &$out): void
    {
        $groups = $this->groupChildrenByName($node->childNodes);

        foreach ($groups as $name => $elements) {
            if (count($elements) >= 2) {
                $out[] = [
                    'path'         => $path . '/' . $name,
                    'sample_count' => count($elements),
                    'sample_keys'  => $this->childKeys($elements[0]),
                ];
            }
            foreach ($elements as $child) {
                $this->walk($child, $path . '/' . $name, $out);
            }
        }
    }

    /**
     * @param  DOMNodeList<\DOMNode> $nodes
     * @return array<string, list<DOMElement>>
     */
    private function groupChildrenByName(DOMNodeList $nodes): array
    {
        $groups = [];
        foreach ($nodes as $child) {
            if ($child instanceof DOMElement) {
                $groups[$child->nodeName] ??= [];
                $groups[$child->nodeName][] = $child;
            }
        }
        return $groups;
    }

    /**
     * @return list<string>
     */
    private function childKeys(DOMElement $node): array
    {
        $keys = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $keys[] = $child->nodeName;
            }
        }
        return array_values(array_unique($keys));
    }
}
