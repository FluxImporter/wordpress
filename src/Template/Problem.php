<?php

declare(strict_types=1);

namespace FluxImporter\Template;

use Stringable;

/**
 * One problem with a template: the path of the key, as EmDash writes it (`fields.price`, `''` for the template
 * itself), the message, and for the cases a caller acts on, a code (`unsupported_date_format`, `layout_not_found`,
 * `filter_rewrite_needed`).
 */
final class Problem implements Stringable
{
    public function __construct(
        public readonly string $path,
        public readonly string $message,
        public readonly ?string $code = null,
        public readonly bool $alwaysPrefixed = false
    ) {
    }

    /**
     * EmDash's text for the problem: `fields.price: thousands must differ from decimal`, `template: …` for the
     * template itself, and the message alone when it already names its path (`source.records is not allowed for
     * jsonl`), unless EmDash prefixes it all the same (`$alwaysPrefixed`: `children: children needs …`).
     */
    public function __toString(): string
    {
        if ('' !== $this->path && ! $this->alwaysPrefixed && str_starts_with($this->message, $this->path . ' ')) {
            return $this->message;
        }

        return ('' === $this->path ? 'template' : $this->path) . ': ' . $this->message;
    }
}
