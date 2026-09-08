<?php

declare(strict_types=1);

namespace FluxImporter\Ai;

use FluxImporter\Destination\DestinationFields;
use FluxImporter\Importer\MappingTransforms;

/**
 * Asks the model for a field mapping and keeps only what the import engine can use.
 *
 * The prompt carries the exact vocabulary — core fields, the meta_ rule, the tax_
 * slugs for the post type, the registered transforms — and the answer is filtered
 * against the same lists, so a key the model invents is reported, never applied.
 */
final class FieldMappingSuggester
{
    public const MAX_RECORDS      = 10;
    public const MAX_VALUE_LENGTH = 200;
    public const MAX_SAMPLE_CHARS = 12000;

    public function __construct(
        private readonly MappingTransforms $transforms,
        private readonly DestinationFields $destinations
    ) {
    }

    /**
     * @param AiClientInterface          $client       Provider to ask; the endpoint builds this from the factory.
     * @param list<array<string, mixed>> $records      Sample records from the source, after filters.
     * @param list<string>               $sourceFields Flattened source paths the wizard offers.
     * @param string                     $entityType   One of "post", "term", "user".
     * @param string                     $postType     Destination post type; only meaningful for "post".
     * @param string                     $taxonomy     Destination taxonomy; only meaningful for "term".
     * @param string                     $instructions Free-text guidance from the site owner, or "".
     * @return array{
     *     title_source: string,
     *     content_template: string,
     *     mappings: list<array{source: string, destination: string, transform: string}>,
     *     unique_fields: list<string>,
     *     confidence: float,
     *     reasoning: string,
     *     dropped: list<array{source: string, destination: string, transform: string, reason: string}>
     * }
     * @throws \FluxImporter\Ai\Exceptions\AiRequestException When the provider could not be reached or refused
     *                                                         the request.
     * @throws \FluxImporter\Ai\Exceptions\AiBadResponseException When a second answer is still not a JSON object.
     */
    public function suggest(
        AiClientInterface $client,
        array $records,
        array $sourceFields,
        string $entityType,
        string $postType,
        string $taxonomy,
        string $instructions
    ): array {
        $taxonomies = $this->destinations->taxonomiesFor($entityType, $postType);
        $answer     = (new StructuredCompletion($client))->ask(
            $this->systemPrompt($entityType, $postType, $taxonomy, $taxonomies, $instructions),
            $this->userPrompt($records, $sourceFields),
        );
        return $this->filter($answer, $sourceFields, $entityType, $taxonomies);
    }

    /**
     * @param string       $entityType   One of "post", "term", "user".
     * @param string       $postType     Destination post type; only meaningful for "post".
     * @param string       $taxonomy     Destination taxonomy; only meaningful for "term".
     * @param list<string> $taxonomies   Slugs from taxonomiesFor().
     * @param string       $instructions Free-text guidance from the site owner, or "".
     */
    private function systemPrompt(
        string $entityType,
        string $postType,
        string $taxonomy,
        array $taxonomies,
        string $instructions
    ): string {
        $target = match ($entityType) {
            'user'  => 'WordPress users',
            'term'  => sprintf('WordPress terms in the "%s" taxonomy', $taxonomy),
            default => sprintf('WordPress posts of type "%s"', '' !== $postType ? $postType : 'post'),
        };
        $lines = [
            'You help configure a WordPress import. Given sample records from a data source, propose how to map'
            . ' source fields onto ' . $target . '.',
            'Rules:',
            '- Use only these destination keys: ' . implode(', ', $this->destinations->coreFields($entityType))
            . '.',
            '- A custom field is "meta_" followed by a lowercase key of letters, digits and underscores, for example'
            . ' meta_sku.',
        ];
        if ([] !== $taxonomies) {
            $lines[] = '- Terms are assigned with one of: '
                . implode(', ', array_map(static fn (string $slug): string => 'tax_' . $slug, $taxonomies)) . '.';
        }
        $lines[] = '- Use only the source fields listed in the message, exactly as written.';
        $lines[] = '- "transform" is one of: ' . implode(', ', $this->transforms->names()) . ', or null.';
        $lines[] = '- "title_source" is the source field for the title. "content_template" is text with'
            . ' {{field}} placeholders for the main content, or an empty string.';
        $lines[] = '- "unique_fields" lists the source fields that identify a record across imports (an id or sku),'
            . ' most stable first.';
        $lines[] = '- "confidence" is a number from 0 to 1. "reasoning" is one sentence.';
        $lines[] = 'Answer with only a JSON object of this exact shape:';
        $lines[] = '{"title_source": "", "content_template": "", "mappings": [{"source": "", "destination": "",'
            . ' "transform": null}], "unique_fields": [], "confidence": 0.0, "reasoning": ""}';
        if ('' !== trim($instructions)) {
            $lines[] = 'Additional instructions from the site owner:';
            $lines[] = $instructions;
        }
        return implode("\n", $lines);
    }

    /**
     * @param list<array<string, mixed>> $records
     * @param list<string>               $sourceFields
     */
    private function userPrompt(array $records, array $sourceFields): string
    {
        $sample = array_slice($records, 0, self::MAX_RECORDS);
        $sample = array_map(fn (array $record): array => $this->truncate($record), $sample);
        $json   = (string) wp_json_encode($sample);
        $length = strlen($json);
        $count  = count($sample);
        while ($length > self::MAX_SAMPLE_CHARS && $count > 1) {
            array_pop($sample);
            $json   = (string) wp_json_encode($sample);
            $length = strlen($json);
            $count  = count($sample);
        }
        if (strlen($json) > self::MAX_SAMPLE_CHARS) {
            $json = mb_strcut($json, 0, self::MAX_SAMPLE_CHARS) . "\n…(sample truncated)";
        }
        return "Source fields:\n- " . implode("\n- ", $sourceFields) . "\n\nSample records (JSON):\n" . $json;
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private function truncate(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->truncate($item);
            } elseif (is_string($item) && mb_strlen($item) > self::MAX_VALUE_LENGTH) {
                $value[$key] = mb_substr($item, 0, self::MAX_VALUE_LENGTH) . '…';
            }
        }
        return $value;
    }

    /**
     * @param array<string, mixed> $answer       Decoded JSON answer from the model.
     * @param list<string>         $sourceFields Flattened source paths the wizard offers.
     * @param string               $entityType   One of "post", "term", "user".
     * @param list<string>         $taxonomies   Slugs from taxonomiesFor().
     * @return array{
     *     title_source: string,
     *     content_template: string,
     *     mappings: list<array{source: string, destination: string, transform: string}>,
     *     unique_fields: list<string>,
     *     confidence: float,
     *     reasoning: string,
     *     dropped: list<array{source: string, destination: string, transform: string, reason: string}>
     * }
     */
    private function filter(array $answer, array $sourceFields, string $entityType, array $taxonomies): array
    {
        $known    = array_fill_keys($sourceFields, true);
        $seen     = [];
        $mappings = [];
        $dropped  = [];
        foreach ((array) ($answer['mappings'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $source      = is_string($row['source'] ?? null) ? $row['source'] : '';
            $destination = is_string($row['destination'] ?? null) ? $row['destination'] : '';
            $transform   = is_string($row['transform'] ?? null) ? $row['transform'] : '';
            $entry       = ['source' => $source, 'destination' => $destination, 'transform' => $transform];

            $reason = null;
            if (! isset($known[$source])) {
                $reason = 'unknown_source';
            } elseif (! $this->destinations->isAllowed($destination, $entityType, $taxonomies)) {
                $reason = 'unknown_destination';
            } elseif ('' !== $transform && ! $this->transforms->has($transform)) {
                $reason = 'unknown_transform';
            } elseif (isset($seen[$source])) {
                $reason = 'duplicate_source';
            }

            if (null === $reason) {
                $seen[$source] = true;
                $mappings[]    = $entry;
            } else {
                $dropped[] = $entry + ['reason' => $reason];
            }
        }

        $unique = [];
        foreach ((array) ($answer['unique_fields'] ?? []) as $field) {
            if (is_string($field) && isset($known[$field])) {
                $unique[] = $field;
            }
        }
        $title      = is_string($answer['title_source'] ?? null) ? $answer['title_source'] : '';
        $confidence = is_numeric($answer['confidence'] ?? null) ? (float) $answer['confidence'] : 0.0;

        return [
            'title_source'     => isset($known[$title]) ? $title : '',
            'content_template' => is_string($answer['content_template'] ?? null) ? $answer['content_template'] : '',
            'mappings'         => $mappings,
            'unique_fields'    => $unique,
            'confidence'       => max(0.0, min(1.0, $confidence)),
            'reasoning'        => is_string($answer['reasoning'] ?? null) ? $answer['reasoning'] : '',
            'dropped'          => $dropped,
        ];
    }
}
