<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Admin;

use FluxImporter\Admin\BrandHeader;
use PHPUnit\Framework\TestCase;

final class BrandHeaderTest extends TestCase
{
    public function test_the_header_holds_the_brand_the_escaped_title_and_core_s_header_end(): void
    {
        $html = BrandHeader::html('Feeds <b>& "more"</b>');

        self::assertStringStartsWith('<div class="flux-admin__header">', $html);
        // The mark and the wordmark are decoration: the h1 names the page.
        self::assertStringContainsString('<span class="flux-admin__brand" aria-hidden="true">', $html);
        self::assertStringContainsString(
            '<h1 class="flux-admin__title">Feeds &lt;b&gt;&amp; &quot;more&quot;&lt;/b&gt;</h1>',
            $html,
        );
        self::assertStringEndsWith('</div><hr class="wp-header-end">', $html);
        self::assertStringNotContainsString('flux-admin__actions', $html);
    }

    public function test_actions_follow_the_title(): void
    {
        $html = BrandHeader::html('Licence', '<a class="page-title-action" href="#">Buy</a>');

        self::assertStringContainsString(
            '</h1><div class="flux-admin__actions"><a class="page-title-action" href="#">Buy</a></div>',
            $html,
        );
    }
}
