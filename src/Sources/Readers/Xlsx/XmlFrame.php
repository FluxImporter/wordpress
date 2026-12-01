<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Readers\Xlsx;

/**
 * An element being read by `PartXml`, finished as EmDash's `finish` does (`sources/xml-record.ts`).
 */
final class XmlFrame
{
    /** @var list<array{0: string, 1: string}> */
    public array $attrs = [];

    /** @var array<string, list<mixed>> */
    public array $children = [];

    public string $text = '';

    public function __construct(public readonly string $name)
    {
    }

    /** Adds a finished child element. */
    public function add(self $child): void
    {
        $this->children[$child->name][] = $child->value();
    }

    /** An element inside a record: its text when it has no attributes or children, else its object. */
    public function value(): mixed
    {
        if ([] === $this->attrs && [] === $this->children) {
            return $this->text;
        }

        return $this->record();
    }

    /**
     * The element as an object: `@name` for each attribute, children by name (repeats as a list), `#text` when the
     * text isn't empty.
     *
     * @return array<string, mixed>
     */
    public function record(): array
    {
        $out = [];
        foreach ($this->attrs as [$name, $value]) {
            $out['@' . $name] = $value;
        }
        foreach ($this->children as $name => $values) {
            $out[$name] = 1 === count($values) ? $values[0] : $values;
        }
        if ('' !== $this->text) {
            $out['#text'] = $this->text;
        }

        return $out;
    }
}
