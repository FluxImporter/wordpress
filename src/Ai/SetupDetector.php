<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Ai;

use FluxImporter\Ai\Exceptions\AiBadResponseException;
use FluxImporter\Ai\Exceptions\AiSampleException;
use FluxImporter\Destination\DestinationFields;

/**
 * Asks the model what this source should import into, and keeps only what exists.
 *
 * The prompt carries the site's real post types and taxonomies and the source paths
 * found in the sample; the answer is filtered against those same lists, so a
 * destination the model invents is reported in "dropped", never applied. The source
 * config (auth headers included) is never a parameter here — only records and the
 * paths already derived from them reach the prompt.
 */
final class SetupDetector
{
    public const MAX_RECORDS      = 10;
    public const MAX_VALUE_LENGTH = 200;
    public const MAX_SAMPLE_CHARS = 3000;

    /**
     * Upper bound on the "Source fields:" listing, so a source with many field paths
     * cannot use up the whole MAX_SAMPLE_CHARS budget and leave no room for any record
     * data — the model would then be asked to propose unique fields and a record path
     * having seen no records at all.
     */
    public const MAX_FIELD_CHARS = 1200;

    /** @var list<string> */
    private const ENTITY_TYPES = ['post', 'user', 'term'];

    public function __construct(private readonly DestinationFields $destinations)
    {
    }

    /**
     * @param  AiClientInterface             $client          Provider to ask.
     * @param  list<array<array-key, mixed>> $records         Sample records fetched from the source.
     * @param  list<string>                  $sourceFields    Dot paths found in the sample.
     * @param  list<string>                  $identityFields  The scalar-valued subset of $sourceFields:
     *         the only paths that may become unique fields. See SourceFieldPaths::scalarPaths().
     * @param  bool                          $recordPathIsSet Whether the source config already carries a
     *         record path, in which case the sample below is already unwrapped and no record path may be
     *         asked for or accepted.
     * @param  string                        $instructions    Free-text guidance from the site owner, or "".
     * @param  float|null                    $deadline        When the request must be done, in seconds since the
     *         epoch (the route's time limit less a margin); null for none. See StructuredCompletion.
     * @return array{
     *     entity_type: string,
     *     post_type: string,
     *     taxonomy: string,
     *     record_path: string,
     *     unique_fields: list<string>,
     *     confidence: float,
     *     reasoning: string,
     *     dropped: list<array{field: string, value: string, reason: string}>
     * }
     * @throws AiBadResponseException When the answer names no usable entity type.
     * @throws AiSampleException When the sample cannot be encoded into a prompt.
     * @throws \FluxImporter\Ai\Exceptions\AiRequestException When the provider could not be reached or refused
     *                                                         the request.
     */
    public function detect(
        AiClientInterface $client,
        array $records,
        array $sourceFields,
        array $identityFields,
        bool $recordPathIsSet,
        string $instructions,
        ?float $deadline = null
    ): array {
        $postTypes  = $this->destinations->postTypes();
        $taxonomies = $this->destinations->taxonomies();

        $answer = (new StructuredCompletion($client, $deadline))->ask(
            $this->systemPrompt($postTypes, $taxonomies, [] !== $sourceFields, $recordPathIsSet, $instructions),
            $this->userPrompt($records, $sourceFields),
        );

        return $this->filter($answer, $sourceFields, $identityFields, $recordPathIsSet, $postTypes, $taxonomies);
    }

    /**
     * Builds the vocabulary text from the post types and taxonomies detect() already
     * fetched once for this request. Passing them in, rather than looking them up
     * again here, means there is only one lookup for the prompt and the filter to
     * possibly disagree about — and they are given the same values, so they cannot.
     *
     * @param list<array{slug: string, label: string, hierarchical: bool}>                           $postTypes
     * @param list<array{slug: string, label: string, hierarchical: bool, post_types: list<string>}> $taxonomies
     * @param bool                                                                                   $hasFields
     *        Whether the message below carries a source-field list to choose unique fields from.
     * @param bool                                                                                   $recordPathIsSet
     *        Whether the source already applies a record path, so asking for one is meaningless.
     * @param string                                                                                 $instructions
     *        Free-text guidance from the site owner, or "".
     */
    private function systemPrompt(
        array $postTypes,
        array $taxonomies,
        bool $hasFields,
        bool $recordPathIsSet,
        string $instructions
    ): string {
        $postTypeList = array_map(
            static fn (array $row): string => sprintf('%s (%s)', $row['slug'], $row['label']),
            $postTypes,
        );
        $taxonomyList = array_map(
            static fn (array $row): string => sprintf(
                '%s (%s), on: %s',
                $row['slug'],
                $row['label'],
                implode(',', $row['post_types']),
            ),
            $taxonomies,
        );

        $lines = [
            'You help set up a WordPress import. Given a sample of records from the configured data source,'
            . ' propose which WordPress destination to import them into, where the records live inside the'
            . ' payload, and which fields identify a record across import runs.',
            'Rules:',
            '- "entity_type" is one of: post, user, term.',
        ];
        if ([] !== $postTypeList) {
            $lines[] = '- Use only these post types: ' . implode(', ', $postTypeList) . '.';
        }
        if ([] !== $taxonomyList) {
            $lines[] = '- Use only these taxonomies: ' . implode('; ', $taxonomyList) . '.';
        }
        $lines[] = '- Set "post_type" only when "entity_type" is "post" and leave it "" otherwise; set'
            . ' "taxonomy" only when "entity_type" is "term".';
        if ($hasFields) {
            // With no field list in the message there is nothing to choose from, and every name the
            // model invented would come straight back as a dropped "unknown_source" detail.
            $lines[] = '- "unique_fields" must be chosen from the source fields listed in the message, most'
                . ' stable first (an id or sku before a mutable name).';
        }
        if (! $recordPathIsSet) {
            // Both source branches apply the configured path before returning records, so once one is
            // set the sample below is the unwrapped list and the wrapper is not visible in it. Asking
            // where the records live inside a payload the model cannot see only invites a wrong answer.
            $lines[] = '- "record_path" is the dot path to where the records live inside the response payload,'
                . ' or an empty string when they are already at the top level.';
        }
        $lines[] = '- "confidence" is a number from 0 to 1. "reasoning" is one sentence.';
        $lines[] = 'Answer with only a JSON object of this exact shape:';
        $lines[] = '{"entity_type": "", "post_type": "", "taxonomy": "", "record_path": "", "unique_fields": [],'
            . ' "confidence": 0.0, "reasoning": ""}';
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
     * out of the message. Whatever is left of MAX_SAMPLE_CHARS after the field list
     * goes to the JSON, via the same record-popping loop the field-mapping suggester
     * uses.
     *
     * The truncation marker's own length is reserved out of the JSON budget from the
     * start, not added afterward: if it were appended only after a cut decided against
     * that smaller budget, the assembled message would overshoot MAX_SAMPLE_CHARS by
     * exactly the marker's length, and the final mb_strcut below — needed as a backstop
     * against fieldsSection() ever slipping its own cap — would then silently trim the
     * marker itself off the end, leaving a truncated sample with no signal that
     * anything was cut. Reserving the room first means a cut, when one happens, always
     * fits its marker inside MAX_SAMPLE_CHARS, so the backstop has nothing left to trim
     * in the ordinary case and only exists for a future regression in the pieces above.
     * mb_strcut cuts on a character boundary, so a multi-byte character at the edge
     * survives whole either way.
     *
     * NOTE: this method and fieldsSection() are one of two copies of this algorithm —
     * FieldMappingSuggester::userPrompt() and FieldMappingSuggester::fieldsSection()
     * are the other, differing only in the constants and in not throwing on an
     * unencodable sample. The two should be merged into one shared helper; that
     * refactor is deliberately separate from the fix that introduced the copy.
     *
     * @param  list<array<array-key, mixed>> $records
     * @param  list<string>                  $sourceFields
     * @throws AiSampleException When the sample cannot be encoded as JSON.
     */
    private function userPrompt(array $records, array $sourceFields): string
    {
        $sample = array_slice($records, 0, self::MAX_RECORDS);
        $sample = array_map(fn (array $record): array => $this->truncate($record), $sample);

        $fields = $this->fieldsSection($sourceFields);
        $label  = "Sample records (JSON):\n";
        $marker = "\n…(sample truncated)";
        $budget = max(strlen($label), self::MAX_SAMPLE_CHARS - strlen($fields) - strlen($marker));

        $json   = $this->encode($sample);
        $length = strlen($label . $json);
        $count  = count($sample);
        while ($length > $budget && $count > 1) {
            array_pop($sample);
            $json   = $this->encode($sample);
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
     * A `false` from the encoder is a hard failure, not an empty sample.
     *
     * `(string) wp_json_encode($sample)` is `''` when the encoder gives up — a record
     * nested past its depth limit, say — and the prompt would then carry a sample label
     * with no records under it. That is the starved-model state MAX_FIELD_CHARS exists
     * to prevent, reached by another route: the model guesses, confidently, and the user
     * is invited to apply the guess. Throwing here means the provider is never asked.
     *
     * @param  list<array<array-key, mixed>> $sample
     * @throws AiSampleException When the sample cannot be encoded as JSON.
     */
    private function encode(array $sample): string
    {
        $json = wp_json_encode($sample);
        if (false === $json) {
            throw new AiSampleException('The source sample could not be encoded as JSON.');
        }
        return $json;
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
     * `SourceFieldPaths::collect()` joins nested keys with dots and does not bound the
     * result, and it sorts, so an oversized path can land first. If even the first
     * candidate does not fit, no names are included at all — only the marker — because
     * a whole-names-or-nothing list is the only shape that keeps this section, and so
     * the whole message, bounded by construction.
     *
     * @param  list<string> $sourceFields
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
            } elseif (is_string($item) && mb_strlen($item, 'UTF-8') > self::MAX_VALUE_LENGTH) {
                $value[$key] = mb_substr($item, 0, self::MAX_VALUE_LENGTH, 'UTF-8') . '…';
            }
        }
        return $value;
    }

    /**
     * Implements the spec's post-filter table: entity_type gates the whole answer,
     * post_type only survives for a "post" entity, taxonomy only for a "term" entity,
     * unique_fields must be paths present in the sample and not already used, and
     * record_path must be a string. Everything rejected is reported in "dropped"
     * rather than silently ignored. A literal null for post_type, taxonomy or
     * record_path is read as "the model left this unanswered" rather than a bad
     * value, so it is kept as "" without an entry in "dropped" — only a value the
     * model actually supplied and that was then rejected is reported.
     *
     * @param  array<string, mixed>                                                                   $answer
     *         Decoded JSON answer from the model.
     * @param  list<string>                                                                           $sourceFields
     *         Dot paths found in the sample.
     * @param  list<string>                                                                           $identityFields
     *         The scalar-valued subset of $sourceFields.
     * @param  bool                                                                                   $recordPathIsSet
     *         Whether the source already applies a record path.
     * @param  list<array{slug: string, label: string, hierarchical: bool}>                           $postTypes
     * @param  list<array{slug: string, label: string, hierarchical: bool, post_types: list<string>}> $taxonomies
     * @return array{
     *     entity_type: string,
     *     post_type: string,
     *     taxonomy: string,
     *     record_path: string,
     *     unique_fields: list<string>,
     *     confidence: float,
     *     reasoning: string,
     *     dropped: list<array{field: string, value: string, reason: string}>
     * }
     * @throws AiBadResponseException When the answer names no usable entity type.
     */
    private function filter(
        array $answer,
        array $sourceFields,
        array $identityFields,
        bool $recordPathIsSet,
        array $postTypes,
        array $taxonomies
    ): array {
        $entityTypeRaw = $answer['entity_type'] ?? null;
        $entityType    = is_string($entityTypeRaw) ? $entityTypeRaw : '';
        if (! in_array($entityType, self::ENTITY_TYPES, true)) {
            throw new AiBadResponseException(sprintf(
                'The AI provider proposed an unknown entity type: "%s".',
                $this->describe($entityTypeRaw),
            ));
        }

        $known         = array_fill_keys($sourceFields, true);
        $identity      = array_fill_keys($identityFields, true);
        $postTypeSlugs = array_column($postTypes, 'slug');
        $taxonomySlugs = array_column($taxonomies, 'slug');
        $dropped       = [];

        $postTypeRaw = $answer['post_type'] ?? null;
        $postType    = null === $postTypeRaw ? '' : $this->describe($postTypeRaw);
        if ('' !== $postType && ('post' !== $entityType || ! in_array($postType, $postTypeSlugs, true))) {
            $dropped[] = ['field' => 'post_type', 'value' => $postType, 'reason' => 'unknown_post_type'];
            $postType  = '';
        }

        $taxonomyRaw = $answer['taxonomy'] ?? null;
        $taxonomy    = null === $taxonomyRaw ? '' : $this->describe($taxonomyRaw);
        if ('' !== $taxonomy && ('term' !== $entityType || ! in_array($taxonomy, $taxonomySlugs, true))) {
            $dropped[] = ['field' => 'taxonomy', 'value' => $taxonomy, 'reason' => 'unknown_taxonomy'];
            $taxonomy  = '';
        }

        $recordPathRaw = $answer['record_path'] ?? null;
        $recordPath    = '';
        if (null !== $recordPathRaw) {
            if (is_string($recordPathRaw)) {
                $recordPath = $recordPathRaw;
            } else {
                $dropped[] = [
                    'field'  => 'record_path',
                    'value'  => $this->describe($recordPathRaw),
                    'reason' => 'invalid_record_path',
                ];
            }
        }
        if ($recordPathIsSet && '' !== $recordPath) {
            // The sample the model saw was already unwrapped by that same path, so it never saw the
            // wrapper and any path it names is wrong by construction. Applying one makes
            // JsonProcessor::extract() return nothing and silently zeroes the source for the preview,
            // Step 5 and the run alike.
            $dropped[]  = [
                'field'  => 'record_path',
                'value'  => $this->describe($recordPath),
                'reason' => 'path_already_set',
            ];
            $recordPath = '';
        }

        $unique = [];
        $seen   = [];
        foreach ((array) ($answer['unique_fields'] ?? []) as $field) {
            if (! is_string($field) || ! isset($known[$field])) {
                $dropped[] = [
                    'field'  => 'unique_fields',
                    'value'  => $this->describe($field),
                    'reason' => 'unknown_source',
                ];
                continue;
            }
            if (! isset($identity[$field])) {
                // A path the sample offers, but one that reads back as an array. composeIdentity()
                // refuses a non-scalar, so accepting it would fail every record with
                // identity_unresolved rather than only mis-key some of them.
                $dropped[] = ['field' => 'unique_fields', 'value' => $field, 'reason' => 'non_scalar_source'];
                continue;
            }
            if (isset($seen[$field])) {
                $dropped[] = ['field' => 'unique_fields', 'value' => $field, 'reason' => 'duplicate_source'];
                continue;
            }
            $seen[$field] = true;
            $unique[]     = $field;
        }

        $confidence = is_numeric($answer['confidence'] ?? null) ? (float) $answer['confidence'] : 0.0;

        return [
            'entity_type'   => $entityType,
            'post_type'     => $postType,
            'taxonomy'      => $taxonomy,
            'record_path'   => $recordPath,
            'unique_fields' => $unique,
            'confidence'    => max(0.0, min(1.0, $confidence)),
            'reasoning'     => is_string($answer['reasoning'] ?? null) ? $answer['reasoning'] : '',
            'dropped'       => $dropped,
        ];
    }

    /**
     * A short, always-string, length-bounded form of a value the model returned where
     * a string was expected. Used both for a "dropped" entry's "value" and for the
     * unknown-entity-type exception message below, so neither can carry an unbounded
     * blob of model output — the exception message reaches the endpoint's error
     * response, which is itself shown to the site owner.
     */
    private function describe(mixed $value): string
    {
        $text = is_string($value) ? $value : (string) wp_json_encode($value);
        return mb_strimwidth($text, 0, 100, '…', 'UTF-8');
    }
}
