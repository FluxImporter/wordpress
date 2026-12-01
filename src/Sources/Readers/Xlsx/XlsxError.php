<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Readers\Xlsx;

use RuntimeException;

/**
 * A workbook that can't be converted (EmDash's `XlsxError`, `sources/zip.ts`): the read stops with `invalid_source`.
 */
final class XlsxError extends RuntimeException
{
}
