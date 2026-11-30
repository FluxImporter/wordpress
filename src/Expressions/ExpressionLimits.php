<?php

declare(strict_types=1);

namespace FluxImporter\Expressions;

/**
 * The limits every template expression runs with, copied from EmDash's `EXPRESSION_LIMITS` and
 * its neighbours (`packages/emdash/src/engine/expressions.ts`). Fixed in code: a template can't
 * change them.
 */
final class ExpressionLimits
{
    /** Longest expression, in UTF-8 bytes. */
    public const MAX_BYTES = 4096;

    /** Evaluation steps per evaluation: one per node entered, plus the weight of what it built. */
    public const STEPS = 100000;

    /** Wall-clock milliseconds per evaluation. */
    public const TIMEOUT_MS = 1000;

    /** Nesting of node evaluations (JSONata `stack`, D1011). */
    public const DEPTH = 200;

    /** Longest sequence (JSONata `sequence`, D2015). */
    public const SEQUENCE = 100000;

    /** Widest `$pad`, in characters. */
    public const PAD_MAX_WIDTH = 10000;

    /** Deepest nesting of arrays a record may have; a deeper record fails every expression. */
    public const ARRAY_MAX_DEPTH = 32;

    /** Longest `$fromMillis` picture, in characters, and its widest width modifier. */
    public const PICTURE_MAX_LENGTH = 256;
    public const PICTURE_MAX_WIDTH = 64;

    /** Bytes of a built value charged as one step. */
    public const BYTES_PER_STEP = 256;
}
