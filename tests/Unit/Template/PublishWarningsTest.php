<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Template;

use FluxImporter\Template\PublishWarnings;
use PHPUnit\Framework\TestCase;

/**
 * The WordPress publish warning's text and rule (connectors.md §2.18.5, D43).
 */
final class PublishWarningsTest extends TestCase
{
    public function test_the_text_is_the_contract_s_verbatim(): void
    {
        self::assertSame(
            "This job publishes WordPress posts. Posts that are private, protected or drafts at the source, now or later, "
            . "can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map "
            . 'the status to draft).',
            PublishWarnings::TEXT,
        );
    }

    public function test_a_job_publishes_through_its_status_mapping_or_else_its_option(): void
    {
        $post = ['target' => ['entity' => 'post', 'postType' => 'post']];
        $status = static fn (array $m): array => $post + ['fields' => ['post_status' => $m]];

        self::assertTrue(PublishWarnings::publishes($status(['type' => 'text', 'from' => 'status']), false));
        self::assertTrue(PublishWarnings::publishes($status(['type' => 'text', 'expr' => "a ? 'draft' : status"]), false));
        self::assertTrue(PublishWarnings::publishes($status(['type' => 'text', 'expr' => "'publish'"]), false));
        self::assertFalse(PublishWarnings::publishes($status(['type' => 'text', 'expr' => " 'draft' "]), true));
        self::assertTrue(PublishWarnings::publishes($post, true));
        self::assertFalse(PublishWarnings::publishes($post, false));
        self::assertTrue(PublishWarnings::publishes($post + ['publishAt' => ['from' => 'at']], false));
        self::assertFalse(PublishWarnings::publishes(['target' => ['entity' => 'term', 'taxonomy' => 'tag']], true));
    }
}
