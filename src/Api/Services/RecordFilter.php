<?php

declare(strict_types=1);

namespace FluxImporter\Api\Services;

final class RecordFilter
{
    /** @var array<string, string> */
    private const OPERATORS = [
        'equals'           => 'matchEquals',
        'not_equals'       => 'matchNotEquals',
        'contains'         => 'matchContains',
        'not_contains'     => 'matchNotContains',
        'starts_with'      => 'matchStartsWith',
        'ends_with'        => 'matchEndsWith',
        'greater_than'     => 'matchGreaterThan',
        'less_than'        => 'matchLessThan',
        'greater_or_equal' => 'matchGreaterOrEqual',
        'less_or_equal'    => 'matchLessOrEqual',
        'is_empty'         => 'matchIsEmpty',
        'is_not_empty'     => 'matchIsNotEmpty',
        'in_list'          => 'matchInList',
        'not_in_list'      => 'matchNotInList',
        'regex'            => 'matchRegex',
    ];

    /**
     * @param  list<array<string, mixed>> $records
     * @param  list<array<string, mixed>> $filters
     * @return list<array<string, mixed>>
     */
    public function apply(array $records, array $filters, string $logic = 'AND'): array
    {
        if ([] === $filters) {
            return $records;
        }

        $normalizedLogic = strtoupper($logic);
        if ('OR' !== $normalizedLogic) {
            $normalizedLogic = 'AND';
        }

        $out = [];
        foreach ($records as $record) {
            if ($this->evaluate($record, $filters, $normalizedLogic)) {
                $out[] = $record;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed>       $record
     * @param list<array<string, mixed>> $filters
     */
    private function evaluate(array $record, array $filters, string $logic): bool
    {
        $results = [];
        foreach ($filters as $rule) {
            $operator = (string) ($rule['operator'] ?? '');
            if (! isset(self::OPERATORS[$operator])) {
                continue;
            }
            $field = (string) ($rule['field'] ?? '');
            $value = $rule['value'] ?? null;
            $recordValue = $this->getValue($record, $field);
            $result = $this->{self::OPERATORS[$operator]}($recordValue, $value);
            if (null === $result) {
                continue;
            }
            $results[] = $result;
        }

        if ([] === $results) {
            return true;
        }

        return 'OR' === $logic
            ? in_array(true, $results, true)
            : ! in_array(false, $results, true);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function getValue(array $record, string $path): mixed
    {
        if ('' === $path) {
            return null;
        }
        $node = $record;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($node) || ! array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }
        return $node;
    }

    private function matchEquals(mixed $a, mixed $b): bool
    {
        return (string) $a === (string) $b;
    }

    private function matchNotEquals(mixed $a, mixed $b): bool
    {
        return (string) $a !== (string) $b;
    }

    private function matchContains(mixed $a, mixed $b): bool
    {
        return str_contains((string) $a, (string) $b);
    }

    private function matchNotContains(mixed $a, mixed $b): bool
    {
        return ! str_contains((string) $a, (string) $b);
    }

    private function matchStartsWith(mixed $a, mixed $b): bool
    {
        return str_starts_with((string) $a, (string) $b);
    }

    private function matchEndsWith(mixed $a, mixed $b): bool
    {
        return str_ends_with((string) $a, (string) $b);
    }

    private function matchGreaterThan(mixed $a, mixed $b): bool
    {
        return ($a <=> $b) > 0;
    }

    private function matchLessThan(mixed $a, mixed $b): bool
    {
        return ($a <=> $b) < 0;
    }

    private function matchGreaterOrEqual(mixed $a, mixed $b): bool
    {
        return ($a <=> $b) >= 0;
    }

    private function matchLessOrEqual(mixed $a, mixed $b): bool
    {
        return ($a <=> $b) <= 0;
    }

    private function matchIsEmpty(mixed $a, mixed $b): bool
    {
        unset($b);
        return empty($a);
    }

    private function matchIsNotEmpty(mixed $a, mixed $b): bool
    {
        unset($b);
        return ! empty($a);
    }

    private function matchInList(mixed $a, mixed $b): bool
    {
        if (! is_array($b)) {
            return false;
        }
        $needle = (string) $a;
        foreach ($b as $item) {
            if ((string) $item === $needle) {
                return true;
            }
        }
        return false;
    }

    private function matchNotInList(mixed $a, mixed $b): bool
    {
        return ! $this->matchInList($a, $b);
    }

    /**
     * Returns `null` when the pattern is invalid so the caller can drop the rule.
     */
    private function matchRegex(mixed $a, mixed $b): ?bool
    {
        $pattern = (string) $b;
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        $result = @preg_match($pattern, (string) $a);
        if (false === $result) {
            return null;
        }
        return 1 === $result;
    }
}
