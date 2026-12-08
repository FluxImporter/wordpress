<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Url;

use FluxImporter\Tests\Support\PagingCases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every case of the shared `paging-cases.json` (EmDash's `readPages` and `downloadPaged`, `template-format.md` §10)
 * gives the same requests, headers and merged file, error code or problem paths here.
 */
final class PagingCasesTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/flux-paging-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function cases(): array
    {
        $out = [];
        foreach (PagingCases::all() as $case) {
            $out[(string) $case['name']] = [$case];
        }

        return $out;
    }

    public function test_the_fixture_has_every_case(): void
    {
        self::assertCount(53, PagingCases::all());
    }

    /**
     * @param array<string, mixed> $case
     */
    #[DataProvider('cases')]
    public function test_paging_case(array $case): void
    {
        if (PagingCases::needsIdn($case) && ! PagingCases::canConvertHosts()) {
            self::markTestSkipped('This PHP has neither intl nor WordPress\'s IdnaEncoder; the WordPress suite runs it');
        }
        $actual = PagingCases::run($case, $this->dir);
        ksort($actual);

        self::assertSame(PagingCases::expected($case), $actual);
    }
}
