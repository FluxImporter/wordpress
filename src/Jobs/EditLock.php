<?php

declare(strict_types=1);

namespace FluxImporter\Jobs;

/**
 * Whether someone has a post open in the editor (EmDash's `isLocked`): what an import, its missing-entries phase and a
 * rollback each check before they change a post.
 */
final class EditLock
{
    /**
     * The user who holds the post's edit lock, other than the current one (`wp_check_post_lock()`, as EmDash's lock
     * reader skips the job's own user); 0 when none does. A run with no user, from WP-Cron, sees every lock.
     */
    public static function holder(int $postId): int
    {
        if (! function_exists('wp_check_post_lock')) {
            require_once ABSPATH . 'wp-admin/includes/post.php';
        }
        $user = wp_check_post_lock($postId);

        return false === $user ? 0 : (int) $user;
    }
}
