<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Template\PortableTextHtml;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateEngine;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Tests\Support\ChildCases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The pure cases of `tests/Fixtures/shared/children-cases.json` (template-format.md §13.1, §13.6): how a parent
 * record's children read, a child key built with `$parent`, and the template problems. The job cases run in the
 * WordPress suite's `ChildCasesTest`.
 */
final class ChildCasesTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
     */
    public static function cases(): array
    {
        [$values, $templates] = ChildCases::load();
        $rows = [];
        foreach (['arrays', 'keys', 'templateProblems'] as $group) {
            foreach ((array) $values[$group] as $i => $case) {
                $rows[$group . ': ' . $case['name']] = [$group, $case, (array) $templates[$group][$i]];
            }
        }

        return $rows;
    }

    public function test_fixture_has_every_case(): void
    {
        self::assertCount(16 + 1 + 11, self::cases());
    }

    /**
     * @param array<string, mixed> $case     In `JsonValue::decode` form.
     * @param array<string, mixed> $template The case in `decodeTemplate` form, for its template.
     */
    #[DataProvider('cases')]
    public function test_children_case(string $group, array $case, array $template): void
    {
        match ($group) {
            'arrays' => $this->arrays($case, $template),
            'keys' => $this->keys($case),
            default => $this->templateProblems($case, $template),
        };
    }

    /**
     * @param array<string, mixed> $case
     * @param array<string, mixed> $template
     */
    private function arrays(array $case, array $template): void
    {
        $raw = ChildCases::template($template['template']);
        self::assertSame([], array_map('strval', (new TemplateValidator())->validate($raw)));
        $record = $case['record'] ?? self::generate($case['generate']);
        $read = self::engine()->children(Template::fromValidated($raw), $record);

        $result = $case['result'];
        if (false === $result['ok']) {
            self::assertFalse($read['ok']);
            self::assertSame($result['error'], $read['error'] ?? null);
            return;
        }
        self::assertTrue($read['ok'], JsonValue::encode($read['error'] ?? null));
        $maps = array_map(static fn (?array $items): ?int => null === $items ? null : count($items), $read['lists']);
        self::assertSame($result['maps'], $maps);
        self::assertCount($result['total'], $read['items']);
    }

    /**
     * @param array<string, mixed> $case
     */
    private function keys(array $case): void
    {
        $raw = [
            'version' => 1,
            'source' => ['format' => 'json'],
            'target' => ['entity' => 'post', 'postType' => 'courses'],
            'key' => ['from' => 'id'],
            'fields' => ['post_title' => ['type' => 'text', 'from' => 'title']],
            'children' => [
                'sessions' => [
                    'from' => 'sessions',
                    'target' => ['entity' => 'post', 'postType' => 'sessions'],
                    'key' => $case['key'],
                    'fields' => ['meta:seats' => ['type' => 'number', 'from' => 'seats']],
                    'parent' => 'meta:_course_id',
                ],
            ],
        ];
        self::assertSame([], array_map('strval', (new TemplateValidator())->validate($raw)));
        $child = Template::fromValidated($raw)->child('sessions');

        self::assertSame($case['result'], self::engine()->keyOf($child, $case['item'], ['parent' => $case['parent']]));
    }

    /**
     * @param array<string, mixed> $case
     * @param array<string, mixed> $template
     */
    private function templateProblems(array $case, array $template): void
    {
        $raw = ChildCases::template($template['template']);
        $problems = array_map('strval', (new TemplateValidator())->validate($raw));

        self::assertSame(array_map([ChildCases::class, 'problem'], $case['problems']), $problems);
    }

    /**
     * A record the case builds (`generate`): the record, with each map's `count` items, `<n>` numbered from 1.
     *
     * @param  array<string, mixed> $generate
     * @return array<string, mixed>
     */
    private static function generate(array $generate): array
    {
        $record = $generate['record'];
        foreach ($generate as $map => $spec) {
            if ('record' === $map) {
                continue;
            }
            $json = JsonValue::encode($spec['item']);
            $record[$map] = [];
            for ($n = 1; $n <= $spec['count']; ++$n) {
                $record[$map][] = JsonValue::decode(str_replace('<n>', (string) $n, $json));
            }
        }

        return $record;
    }

    private static function engine(): TemplateEngine
    {
        return new TemplateEngine(new PortableTextHtml(static fn (string $html): string => $html));
    }
}
