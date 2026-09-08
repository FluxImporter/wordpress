<?php

declare(strict_types=1);

namespace FluxImporter\Ai\Exceptions;

/**
 * The provider could not be reached, refused the request, or answered nonsense.
 * Messages never contain the API key.
 */
final class AiRequestException extends \RuntimeException
{
}
