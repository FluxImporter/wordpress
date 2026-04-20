<?php

declare(strict_types=1);

namespace FluxImporter\Api\Services;

use FluxImporter\Core\Exceptions\XmlProcessorException;
use SimpleXMLElement;

final class XmlProcessor
{
    /**
     * @return list<array<string, mixed>>
     *
     * @throws XmlProcessorException When the XML string is malformed and cannot be parsed.
     */
    public function extract(string $xml, string $xpath = '/*/*'): array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $root = simplexml_load_string($xml);
            if (false === $root) {
                $errors = libxml_get_errors();
                libxml_clear_errors();
                $message = $errors[0]->message ?? 'Failed to parse XML';
                throw new XmlProcessorException(trim((string) $message));
            }

            $nodes = $root->xpath($xpath);
            if (!is_array($nodes) || [] === $nodes) {
                return [];
            }

            $records = [];
            foreach ($nodes as $node) {
                $records[] = self::toAssoc($node);
            }
            return $records;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function toAssoc(SimpleXMLElement $element): array
    {
        $assoc = [];

        foreach ($element->attributes() as $attrName => $attrValue) {
            $assoc['@' . $attrName] = (string) $attrValue;
        }

        foreach ($element->children() as $childName => $child) {
            if (0 === $child->count() && 0 === $child->attributes()->count()) {
                $assoc[(string) $childName] = (string) $child;
                continue;
            }
            $assoc[(string) $childName] = self::toAssoc($child);
        }

        if ([] === $assoc) {
            return ['value' => (string) $element];
        }

        return $assoc;
    }
}
