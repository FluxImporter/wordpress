<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Jobs;

use FluxImporter\Jobs\EditLock;
use PHPUnit\Framework\TestCase;

/**
 * `EditLock::holder()` reads `wp_check_post_lock()` (the stub's `wp_test_post_locks`); the real-WordPress suite covers
 * the lock itself (`JobRunnerTest`, `LockedDuringDownloadTest`, `MissingTest`, `RollbackTest`).
 */
final class EditLockTest extends TestCase
{
    public function test_holder_is_the_locking_user_or_zero(): void
    {
        $GLOBALS['wp_test_post_locks'] = [7 => 3];

        self::assertSame(3, EditLock::holder(7));
        self::assertSame(0, EditLock::holder(8));
    }
}
