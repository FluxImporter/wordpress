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

    /**
     * Upper bound on the "Source fields:" listing, so a wide source cannot use up the
     * whole MAX_SAMPLE_CHARS budget and leave no room for any record data — the model
     * would then be asked to map fields onto a destination having seen no values at all.
     * AiEndpoint admits up to 500 fields of 200 characters, which is 100,000 characters
     * of field list against a 12,000-character message; a third of the budget holds a
     * few hundred ordinary field paths and still leaves two thirds for the sample.
     */
    public const MAX_FIELD_CHARS = 4000;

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
     * Builds the sample the model reasons over. The field list gets its own bound
     * (MAX_FIELD_CHARS), truncated by whole names only — see fieldsSection() — so a
     * source with many fields, or one enormous field path, cannot crowd every record
     * out of the message: MAX_SAMPLE_CHARS used to cap the encoded JSON alone while
     * this prefix ran unbounded. Whatever is left of MAX_SAMPLE_CHARS after the field
     * list goes to the JSON, via the record-popping loop below.
     *
     * The truncation marker's own length is reserved out of the JSON budget from the
     * start, not added afterward: if it were appended only after a cut decided against
     * that smaller budget, the assembled message would overshoot MAX_SAMPLE_CHARS by
     * exactly the marker's length, and the final mb_strcut below — needed as a backstop
     * against fieldsSection() ever slipping its own cap — would then silently trim the
     * marker itself off the end, leaving a truncated sample with no signal that
     * anything was cut. Reserving the room first means a cut, when one happens, always
     * fits its marker inside MAX_SAMPLE_CHARS. mb_strcut cuts on a character boundary,
     * so a multi-byte character at the edge survives whole either way.
     *
     * NOTE: this method and fieldsSection() are a second copy of the algorithm in
     * SetupDetector::userPrompt() and SetupDetector::fieldsSection(), differing only in
     * the constants and in this class not throwing on an unencodable sample. The two
     * should be merged into one shared helper; that refactor is deliberately separate
     * from the fix that introduced this copy.
     *
     * @param list<array<string, mixed>> $records
     * @param list<string>               $sourceFields
     */
    private function userPrompt(array $records, array $sourceFields): string
    {
        $sample = array_slice($records, 0, self::MAX_RECORDS);
        $sample = array_map(fn (array $record): array => $this->truncate($record), $sample);

        $fields = $this->fieldsSection($sourceFields);
        $label  = "Sample records (JSON):\n";
        $marker = "\n…(sample truncated)";
        $budget = max(strlen($label), self::MAX_SAMPLE_CHARS - strlen($fields) - strlen($marker));

        $json   = (string) wp_json_encode($sample);
        $length = strlen($label . $json);
        $count  = count($sample);
        while ($length > $budget && $count > 1) {
            array_pop($sample);
            $json   = (string) wp_json_encode($sample);
            $length = strlen($label . $json);
            $count  = count($sample);
        }
        $body = $label . $json;
        if (strlen($body) > $budget) {
            $body = mb_strcut($body, 0, $budget, 'UTF-8') . $marker;
        }

        $full = $fields . $body;
        if (strlen($full) > self::MAX_SAMPLE_CHARS) {
            // Backstop only. With the marker's room reserved above, this does not fire from an ordinary
            // truncation — it would only fire if fieldsSection()'s own cap or the budget above stopped
            // holding, so a future change to either cannot silently exceed MAX_SAMPLE_CHARS unnoticed.
            $full = mb_strcut($full, 0, self::MAX_SAMPLE_CHARS, 'UTF-8');
        }
        return $full;
    }

    /**
     * The "Source fields:" listing, built by including whole names only — never a
     * partial one — while the running header-plus-names tally stays within
     * MAX_FIELD_CHARS, with a count of what was left out so the model knows the list
     * is not exhaustive. The tally checked against MAX_FIELD_CHARS covers only the
     * header and the included names; the trailing blank line and the
     * "…(+N more fields)" marker are appended after that check, so the string this
     * returns can run a little past the constant itself (a few dozen bytes at most).
     * userPrompt() accounts for that by measuring this return value's real strlen(),
     * not by assuming MAX_FIELD_CHARS.
     *
     * There is no escape hatch that forces the first name in regardless of its size:
     * the wizard flattens nested keys into dot paths without bounding the result, so an
     * oversized path can land first. If even the first candidate does not fit, no names
     * are included at all — only the marker — because a whole-names-or-nothing list is
     * the only shape that keeps this section, and so the whole message, bounded by
     * construction.
     *
     * @param list<string> $sourceFields
     */
    private function fieldsSection(array $sourceFields): string
    {
        if ([] === $sourceFields) {
            return '';
        }
        $header   = 'Source fields:';
        $included = [];
        $length   = strlen($header);
        foreach ($sourceFields as $field) {
            $addition = strlen("\n- " . $field);
            if ($length + $addition > self::MAX_FIELD_CHARS) {
                break;
            }
            $included[] = $field;
            $length    += $addition;
        }
        $omitted = count($sourceFields) - count($included);
        $lines   = array_map(static fn (string $field): string => '- ' . $field, $included);
        if ($omitted > 0) {
            $lines[] = "…(+{$omitted} more fields)";
        }
        return $header . "\n" . implode("\n", $lines) . "\n\n";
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
