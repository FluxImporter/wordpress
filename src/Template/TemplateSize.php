<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use FluxImporter\Expressions\JsonValue;

/**
 * EmDash's `assertTemplateSize` (`plugin/templates.ts`): a template's compact JSON is at most 262,144 UTF-8 bytes,
 * wherever one is saved (the REST route, the CLI).
 */
final class TemplateSize
{
    public const MAX_BYTES = 262144;

    public const CODE = 'template_too_large';

    /** EmDash answers 413 Payload Too Large. */
    public const STATUS = 413;

    /** EmDash's message when `$template` (in `JsonValue::decode` form) is too large, or null. */
    public static function problem(mixed $template): ?string
    {
        $bytes = strlen(JsonValue::encode($template));
        if ($bytes <= self::MAX_BYTES) {
            return null;
        }

        return sprintf('The template is %d bytes of JSON; at most %d are allowed', $bytes, self::MAX_BYTES);
    }
}
