<?php

declare(strict_types=1);

namespace FluxImporter\Expressions;

use RuntimeException;

/**
 * The step limit stopped an evaluation. Not a JSONata error, so nothing inside the engine
 * catches it on the way out.
 */
final class ExpressionLimitReached extends RuntimeException
{
}
