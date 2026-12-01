<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

use FluxImporter\Core\Exceptions\ChunkFailedException;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Queue\ChunkQueueInterface;
use FluxImporter\Template\MapContext;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateEngine;
use stdClass;
use Throwable;

/**
 * Runs one chunk of a job's records through the template and the writer, within the step budget (spec S13). Each
 * queued item is a record as JSON (`json`) or a reader's record error (`error`), with its `seq`.
 */
final class ChunkedProcessor
{
    public const DEFAULT_CHUNK_SIZE = 50;

    public const CACHE_CLEAR_INTERVAL = 10;

    /** Maximum error/warning strings retained per run before further issues are dropped. */
    public const MAX_ISSUE_ENTRIES = 100;

    public function __construct(
        private readonly ChunkQueueInterface $queue,
        private readonly TemplateEngine $engine,
        private readonly RecordWriter $writer,
        private readonly ImportBudget $budget
    ) {
    }

    /**
     * @param  float|null $seconds The step's time, when less than the budget (a scheduled tick's, spec C6).
     * @throws ChunkFailedException When a record raises, carrying the figures banked until then.
     */
    public function processChunk(
        string $queueKey,
        int $chunkIndex,
        int $resumeOffset,
        Template $template,
        MapContext $ctx,
        ?float $seconds = null
    ): ChunkResult {
        $items = $this->queue->dequeue($queueKey, $chunkIndex);
        if (null === $items) {
            return ChunkResult::chunkNotFound($chunkIndex);
        }

        $this->budget->start($seconds);
        $stats = self::emptyStats();
        $templateArray = self::plain($template->toArray());
        $total = count($items);
        try {
            for ($i = $resumeOffset; $i < $total; ++$i) {
                $this->one($items[$i], $template, $templateArray, $ctx, $stats);

                $nextOffset = $i + 1;
                $clear = 0 === ($nextOffset - $resumeOffset) % self::CACHE_CLEAR_INTERVAL;
                if ($clear && function_exists('wp_cache_flush_runtime')) {
                    wp_cache_flush_runtime();
                }
                if ($nextOffset >= $total) {
                    break;
                }
                // Checked after every record, and only after one: an evaluation can take a second (spec S13).
                if ($this->budget->exhausted()) {
                    return ChunkResult::paused($chunkIndex, $nextOffset, $this->budget->reason(), $stats);
                }
            }
        } catch (Throwable $e) {
            throw new ChunkFailedException($stats, $e);
        }

        return ChunkResult::completed($chunkIndex + 1, $stats);
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $templateArray
     * @param array<string, mixed> $stats
     */
    private function one(array $item, Template $template, array $templateArray, MapContext $ctx, array &$stats): void
    {
        $seq = (int) ($item['seq'] ?? 0);
        ++$stats['processed'];
        if (isset($item['error']) && is_array($item['error'])) {
            ++$stats['failed'];
            self::issue($stats, 'errors', sprintf(
                'Record %d: %s: %s',
                $seq + 1,
                (string) ($item['error']['code'] ?? ''),
                (string) ($item['error']['message'] ?? ''),
            ));
            return;
        }
        $record = JsonValue::decode((string) ($item['json'] ?? 'null'));
        $mapped = $this->engine->map($template, $record, $ctx);
        if ($mapped->filtered) {
            ++$stats['filtered'];
            return;
        }
        if ($mapped->failed()) {
            ++$stats['failed'];
            foreach ($mapped->errors as $error) {
                self::issue($stats, 'errors', sprintf(
                    'Record %d, %s: %s: %s',
                    $seq + 1,
                    $error['field'],
                    $error['code'],
                    $error['message'],
                ));
            }
            return;
        }
        $result = $this->writer->write($template, $mapped, $record, $ctx);
        match ($result->status) {
            'created' => ++$stats['created'],
            'updated' => ++$stats['updated'],
            'skipped' => ++$stats['skipped'],
            default   => ++$stats['failed'],
        };
        if ('failed' === $result->status) {
            self::issue($stats, 'errors', sprintf('Record %d, %s', $seq + 1, (string) $result->error));
        }
        foreach ($result->warnings as $warning) {
            self::issue($stats, 'warnings', sprintf('Record %d, %s', $seq + 1, $warning));
        }

        // §19.4 freezes these three names, their argument order and their firing rule: exactly one per record,
        // matching its outcome, never for a failed one. The record and the template are plain PHP arrays, where the
        // rewrite passed its mapping (spec S15).
        $plain = self::plain($record);
        $plain = is_array($plain) ? $plain : ['value' => $plain];
        match ($result->status) {
            'created' => do_action('flux_importer/import/record_created', $result->postId, $plain, $templateArray),
            'updated' => do_action('flux_importer/import/record_updated', $result->postId, $plain, $templateArray),
            'skipped' => do_action('flux_importer/import/record_skipped', $result->postId ?? 0, $plain, $templateArray),
            default   => null,
        };
    }

    /**
     * @param array<string, mixed> $stats
     */
    private static function issue(array &$stats, string $list, string $text): void
    {
        /** @var list<string> $issues */
        $issues = $stats[$list];
        if (count($issues) < self::MAX_ISSUE_ENTRIES) {
            $issues[] = $text;
            $stats[$list] = $issues;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function emptyStats(): array
    {
        return [
            'processed' => 0,
            'created'   => 0,
            'updated'   => 0,
            'skipped'   => 0,
            'filtered'  => 0,
            'failed'    => 0,
            'errors'    => [],
            'warnings'  => [],
        ];
    }

    /**
     * A value in `JsonValue::decode` form as plain PHP arrays.
     */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map([self::class, 'plain'], $value) : $value;
    }
}
