<?php

declare(strict_types=1);

namespace FluxImporter\Ai\Exceptions;

/**
 * The provider answered, but not with the JSON object that was asked for.
 */
final class AiBadResponseException extends \RuntimeException
{
}
