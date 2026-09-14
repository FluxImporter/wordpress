<?php

declare(strict_types=1);

namespace FluxImporter\Ai\Exceptions;

/**
 * The sample fetched from the source could not be turned into a prompt.
 *
 * `wp_json_encode()` returns false for a record nested past the encoder's depth limit,
 * and `(string) false` is `''` — a prompt carrying a sample label and no records at
 * all, the same starved-model state the field-list bound exists to prevent. The model
 * would then guess confidently and the user would be invited to apply the guess, so
 * this is thrown instead, before the provider is asked anything.
 */
final class AiSampleException extends \RuntimeException
{
}
