<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

final class MenuStubsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_calls'] = [];
    }

    public function test_remove_submenu_page_records_the_call(): void
    {
        $result = remove_submenu_page('flux-importer', 'flux-importer-edit');

        self::assertTrue($result);
        self::assertSame(
            [['menu_slug' => 'flux-importer', 'submenu_slug' => 'flux-importer-edit']],
            $GLOBALS['wp_test_calls']['remove_submenu_page'],
        );
    }
}
