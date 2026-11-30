<?php

declare(strict_types=1);

namespace FluxImporter\Expressions;

/**
 * One expression's outcome on one record, as EmDash's `Evaluation`. `ok` with `undefined` means
 * the expression gave no result (JSONata's undefined), which is not the same as `null`. A failure
 * has `limit` when a step, time, depth or sequence limit stopped it rather than the data.
 */
final class Evaluation
{
    public function __construct(
        public readonly bool $ok,
        public readonly mixed $value = null,
        public readonly bool $undefined = false,
        public readonly bool $limit = false,
        public readonly string $message = ''
    ) {
    }
}
