<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Readers\Xlsx;

/**
 * A workbook's shared strings, packed (spec X10): one string holding them all and the offset where each ends, so a
 * million short strings don't cost a PHP string each.
 */
final class SharedStrings
{
    private string $text = '';

    /** @var list<int> */
    private array $ends = [];

    public function add(string $value): void
    {
        $this->text .= $value;
        $this->ends[] = strlen($this->text);
    }

    public function count(): int
    {
        return count($this->ends);
    }

    /** The string at `$index`, or null when there is none. */
    public function get(int $index): ?string
    {
        if ($index < 0 || $index >= count($this->ends)) {
            return null;
        }
        $start = 0 === $index ? 0 : $this->ends[$index - 1];

        return substr($this->text, $start, $this->ends[$index] - $start);
    }
}
