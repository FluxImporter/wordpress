<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Media;

use FluxImporter\Media\MediaResult;
use PHPUnit\Framework\TestCase;

/**
 * What a media URL became (the interface Task 13 uses).
 */
final class MediaResultTest extends TestCase
{
    public function test_a_result_is_an_attachment_a_miss_or_a_failure(): void
    {
        $stored = new MediaResult(5, 'https://site.test/a.png', null);
        $miss = MediaResult::miss();
        $failed = MediaResult::failed('media_http_error', 'The server answered HTTP 404');

        self::assertTrue($stored->ok());
        self::assertSame([null, null, null], [$miss->attachmentId, $miss->url, $miss->warning]);
        self::assertFalse($miss->ok());
        self::assertSame(['code' => 'media_http_error', 'message' => 'The server answered HTTP 404'], $failed->warning);
        self::assertFalse($failed->ok());
    }
}
