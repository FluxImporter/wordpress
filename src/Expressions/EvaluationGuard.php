<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Expressions;

use Closure;
use FluxImporter\Vendor\Jsonata\EvaluationException;
use FluxImporter\Vendor\Jsonata\EvaluationHooks;
use FluxImporter\Vendor\Jsonata\TailCall;
use RuntimeException;
use stdClass;

/**
 * One evaluation's step count and the checks EmDash's `compileExpression` adds to JSONata's
 * built-ins. A step is one node entered, plus the weight of what the node built: an array's
 * length, plus one per BYTES_PER_STEP of a string or of an array's or object's contents. A node
 * that reads a large value therefore costs in proportion to it, and so does a loop that reads it
 * again; a built-in call that reads its context value instead of an argument, and a field name
 * looked up on an array, are charged for that value on entry. The built-ins that can build far
 * more than they are given are capped (`$pad`, `$fromMillis`) or checked against the remaining
 * steps before they build anything (`$split`, `$join`, `$replace`).
 *
 * Use a new guard for each evaluation.
 */
final class EvaluationGuard implements EvaluationHooks
{
    /**
     * JavaScript's `\s`, as UTF-8 bytes: matched without `/u`, so a picture holding a lone
     * surrogate (not UTF-8) is read too, and exactly JavaScript's set (PCRE's Unicode `\s` adds
     * U+0085 and leaves out U+FEFF).
     */
    private const JS_WHITESPACE = '/(?:[\t\n\x0B\f\r ]|\xC2\xA0|\xE1\x9A\x80|\xE2\x80[\x80-\x8A\xA8\xA9\xAF]'
        . '|\xE2\x81\x9F|\xE3\x80\x80|\xEF\xBB\xBF)+/';

    private int $steps = 0;

    public function __construct(private readonly int $maxSteps = ExpressionLimits::STEPS)
    {
    }

    public function steps(): int
    {
        return $this->steps;
    }

    /**
     * @param array<string, mixed> $node
     */
    public function enter(array $node, mixed $input): void
    {
        $type = $node['type'] ?? null;
        $cost = 1;

        $readsInput = true === ($node[ExpressionPolicy::READS_CONTEXT] ?? false)
            || ('identifier' === $type && is_array($input) && array_is_list($input));
        if ($readsInput) {
            $cost += self::resultWeight($input);
        }

        // An object constructor whose context is an array groups its members, which JSONata does
        // by copying arrays: charged as that quadratic worst case, in steps of about 1,000 copies.
        if ('object' === $type && is_array($input) && array_is_list($input)) {
            $cost += (int) ceil(count($input) * count($input) / 1024);
        }

        $this->charge($cost);
    }

    /**
     * @param array<string, mixed> $node
     */
    public function leave(array $node, mixed $input, mixed $result): void
    {
        $cost = self::resultWeight($result);
        if ($cost > 0) {
            $this->charge($cost);
        }
    }

    /**
     * @param string            $name The built-in's name, without `$`.
     * @param array<int, mixed> $arguments After signature validation.
     * @param mixed             $context The call's context value.
     * @return array<int, mixed>
     * @throws RuntimeException When the call is not allowed in templates, or (ExpressionLimitReached) when
     *     its result would pass the step limit.
     */
    public function callBuiltin(string $name, array $arguments, mixed $context): array
    {
        switch ($name) {
            case 'string':
                // Indenting a value nested a few thousand deep builds a string quadratic in its depth.
                if (true === ($arguments[1] ?? null)) {
                    throw new RuntimeException('$string with indentation is not available in templates');
                }
                break;
            case 'pad':
                // A missing width is NaN on EmDash, which its check refuses.
                $width = $arguments[1] ?? null;
                $wide = is_int($width) || is_float($width) ? abs((float) $width) : NAN;
                if (! (floor($wide) <= ExpressionLimits::PAD_MAX_WIDTH)) {
                    throw new RuntimeException(
                        sprintf('$pad width is limited to %d characters', ExpressionLimits::PAD_MAX_WIDTH),
                    );
                }
                break;
            case 'contains':
                // String patterns only: a template lambda as matcher could copy the string per call.
                self::requireString($name, $arguments, 1);
                break;
            case 'replace':
                $this->checkReplace($arguments);
                break;
            case 'split':
                $this->checkSplit($arguments);
                break;
            case 'join':
                $this->checkJoin($arguments);
                break;
            case 'toMillis':
                // With a picture JSONata builds a regular expression from it, which can backtrack
                // for minutes; the picture may come from the record.
                if (isset($arguments[1]) && is_string($arguments[1])) {
                    throw new RuntimeException(
                        '$toMillis with a picture is not available in templates; use the date field\'s format option',
                    );
                }
                break;
            case 'fromMillis':
                if (isset($arguments[1]) && is_string($arguments[1])) {
                    self::checkPicture($arguments[1]);
                }
                break;
        }

        return $arguments;
    }

    /**
     * @throws ExpressionLimitReached Past the step limit.
     */
    private function charge(int $cost): void
    {
        $this->steps += $cost;
        if ($this->steps > $this->maxSteps) {
            throw new ExpressionLimitReached(sprintf('Expression exceeded %d evaluation steps', $this->maxSteps));
        }
    }

    /**
     * Fails before building a result that would cost more than the steps left.
     *
     * @throws ExpressionLimitReached When it would.
     */
    private function ensureRoom(int $cost): void
    {
        if ($this->steps + $cost > $this->maxSteps) {
            throw new ExpressionLimitReached(sprintf('Expression exceeded %d evaluation steps', $this->maxSteps));
        }
    }

    /**
     * @param array<int, mixed> $arguments
     * @throws ExpressionLimitReached When the result would pass the step limit.
     */
    private function checkReplace(array $arguments): void
    {
        self::requireString('replace', $arguments, 1);
        self::requireString('replace', $arguments, 2);
        $str = $arguments[0] ?? null;
        $pattern = $arguments[1] ?? null;
        $replacement = $arguments[2] ?? null;
        $limit = $arguments[3] ?? null;

        if (
            ! is_string($str) || ! is_string($pattern) || ! is_string($replacement) || '' === $pattern
            || ((is_int($limit) || is_float($limit)) && $limit < 0)
        ) {
            return; // Nothing to build, or JSONata's own errors (D3010, D3011).
        }

        $matches = substr_count($str, $pattern);
        if (is_int($limit) || is_float($limit)) {
            $matches = (int) min($matches, $limit);
        }
        $size = strlen($str) + $matches * (strlen($replacement) - strlen($pattern));
        $this->ensureRoom((int) ceil($matches / 16) + self::weightOf($size));
    }

    /**
     * @param array<int, mixed> $arguments
     * @throws ExpressionLimitReached When the result would pass the step limit.
     */
    private function checkSplit(array $arguments): void
    {
        self::requireString('split', $arguments, 1);
        $str = $arguments[0] ?? null;
        $separator = $arguments[1] ?? null;
        $limit = $arguments[2] ?? null;

        if (! is_string($str) || ! is_string($separator)) {
            return; // Nothing to build: the engine gives no result for a missing value.
        }

        $max = (is_int($limit) || is_float($limit)) && $limit >= 0 ? $limit : PHP_INT_MAX;
        $pieces = '' === $separator ? min(mb_strlen($str), $max) : min(substr_count($str, $separator) + 1, $max);
        $this->ensureRoom((int) $pieces + self::weightOf(strlen($str)));
    }

    /**
     * @param array<int, mixed> $arguments
     * @throws ExpressionLimitReached When the result would pass the step limit.
     */
    private function checkJoin(array $arguments): void
    {
        $strings = $arguments[0] ?? null;
        $separator = $arguments[1] ?? '';

        if (! is_array($strings)) {
            return;
        }

        $size = max(count($strings) - 1, 0) * (is_string($separator) ? strlen($separator) : 0);
        foreach ($strings as $string) {
            $size += is_string($string) ? strlen($string) : 0;
        }
        $this->ensureRoom(self::weightOf($size));
    }

    /**
     * Fails as JSONata's signature check does when an argument is not text (a function).
     *
     * @param string            $name The built-in's name.
     * @param array<int, mixed> $arguments Its arguments.
     * @param int               $index The argument that must be text.
     * @throws EvaluationException T0410 when it isn't.
     */
    private static function requireString(string $name, array $arguments, int $index): void
    {
        if (array_key_exists($index, $arguments) && ! is_string($arguments[$index])) {
            throw new EvaluationException(
                sprintf('Argument %d of function "%s" does not match function signature', $index + 1, $name),
                'T0410',
            );
        }
    }

    /**
     * A `$fromMillis` picture's length and every width modifier, scanned as JSONata scans it:
     * `[[` is a literal, a marker runs to the next `]`, whitespace in it is ignored, and the
     * width follows its last comma as `min` or `min-max`.
     *
     * @throws RuntimeException When the picture is too long or a width too wide.
     */
    private static function checkPicture(string $picture): void
    {
        if (self::utf16Length($picture) > ExpressionLimits::PICTURE_MAX_LENGTH) {
            throw new RuntimeException(
                sprintf('$fromMillis pictures are limited to %d characters', ExpressionLimits::PICTURE_MAX_LENGTH),
            );
        }

        $length = strlen($picture);
        $pos = 0;
        while ($pos < $length) {
            if ('[' !== $picture[$pos]) {
                $pos++;
                continue;
            }
            if ('[' === ($picture[$pos + 1] ?? '')) {
                $pos += 2;
                continue;
            }
            $close = strpos($picture, ']', $pos);
            if (false === $close) {
                return; // JSONata reports the missing bracket (D3135).
            }
            // A failed match must not skip the check, so a pattern error refuses the picture.
            $marker = preg_replace(self::JS_WHITESPACE, '', substr($picture, $pos + 1, $close - $pos - 1));
            if (null === $marker) {
                throw new RuntimeException('$fromMillis picture could not be read');
            }
            $comma = strrpos($marker, ',');
            if (false !== $comma) {
                foreach (explode('-', substr($marker, $comma + 1)) as $part) {
                    // JavaScript's parseInt: leading digits, so `100x` is 100.
                    $matched = preg_match('/^[+-]?\d+/', $part, $digits);
                    if (false === $matched) {
                        throw new RuntimeException('$fromMillis picture could not be read');
                    }
                    $width = 1 === $matched ? (int) $digits[0] : 0;
                    if ($width > ExpressionLimits::PICTURE_MAX_WIDTH) {
                        throw new RuntimeException(
                            sprintf('$fromMillis widths are limited to %d', ExpressionLimits::PICTURE_MAX_WIDTH),
                        );
                    }
                }
            }
            $pos = $close + 1;
        }
    }

    /**
     * A string's length in UTF-16 units, as JavaScript counts it: one per character, two for one
     * outside the Basic Multilingual Plane (a four-byte UTF-8 sequence). Read from the lead bytes,
     * so a lone surrogate (three WTF-8 bytes) counts as one. A string that is neither UTF-8 nor
     * WTF-8 (raw bytes from a CSV) counts every byte: at least the replacement characters a
     * decoder would make of them, where its stray continuation bytes would otherwise count nothing.
     */
    private static function utf16Length(string $value): int
    {
        $withoutSurrogates = preg_replace('/\xED[\xA0-\xBF][\x80-\xBF]/', '', $value);
        if (null === $withoutSurrogates || ! mb_check_encoding($withoutSurrogates, 'UTF-8')) {
            return strlen($value);
        }

        $units = 0;
        foreach (count_chars($value, 1) as $byte => $count) {
            if ($byte < 0x80 || ($byte >= 0xC0 && $byte < 0xF0)) {
                $units += $count;
            } elseif ($byte >= 0xF0) {
                $units += 2 * $count;
            }
        }

        return $units;
    }

    private static function weightOf(int $bytes): int
    {
        return (int) ceil($bytes / ExpressionLimits::BYTES_PER_STEP);
    }

    /**
     * The work a node's result stands for, on top of the one step for entering it.
     */
    private static function resultWeight(mixed $result): int
    {
        if (is_string($result)) {
            return self::weightOf(strlen($result));
        }
        if (is_array($result)) {
            return (array_is_list($result) ? count($result) : 0) + self::weightOf(self::sizeOf($result));
        }
        if ($result instanceof stdClass) {
            return self::weightOf(self::sizeOf($result));
        }
        // A function value, or a call in tail position (jsonata-js's tail-call thunk, a lambda):
        // an object of 8 bytes on EmDash.
        if ($result instanceof Closure || $result instanceof TailCall) {
            return self::weightOf(8);
        }

        return 0;
    }

    /**
     * A value's approximate size in bytes: a string's length, 8 for other scalars and functions,
     * and the sum of an array's or object's members, with its keys.
     */
    private static function sizeOf(mixed $value): int
    {
        if (is_string($value)) {
            return strlen($value);
        }
        if ($value instanceof Closure) {
            return 8;
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (! is_array($value)) {
            return 8;
        }

        $list = array_is_list($value);
        $size = $list ? 8 : 16;
        foreach ($value as $key => $member) {
            $size += ($list ? 0 : strlen((string) $key)) + 8 + self::sizeOf($member);
        }

        return $size;
    }
}
