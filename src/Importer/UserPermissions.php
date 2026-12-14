<?php

declare(strict_types=1);

namespace FluxImporter\Importer;

/**
 * Whether the user running an import may write one user record, as WordPress lets them on its own screens and REST
 * users route (`user-new.php`, `WP_REST_Users_Controller`): a new user takes `create_users` (on a network, WordPress
 * gives it only to super admins, or to site admins when the network lets them add new users), an existing one
 * `edit_user` for that user (on a network, a site admin can't edit network accounts), adding a network user back to
 * the site `promote_user`, and giving a role `promote_users` and a role among those they may give (`editable_roles`),
 * never their own. An import runs as its user: an admin over REST, a schedule as the user who armed it, WP-CLI as its
 * `--user`, so a run without one writes no user.
 */
final class UserPermissions
{
    public const CODE = 'user_not_allowed';

    /**
     * The refusal for writing the record into `$existing` (null: a new user), with the core fields it maps; null when
     * it may be written.
     *
     * @param  int|null             $existing The user written to; null for a new one.
     * @param  array<string, mixed> $fields   The mapped core fields (`role`).
     * @return array{field: string, code: string, message: string}|null
     */
    public static function problem(?int $existing, array $fields): ?array
    {
        $role = $fields['role'] ?? null;
        $role = is_scalar($role) ? trim((string) $role) : '';
        if (null === $existing) {
            if (! current_user_can('create_users')) {
                return self::refusal('create users (create_users)');
            }
            if ('' !== $role && ! current_user_can('promote_users')) {
                return self::refusal('give users a role (promote_users)');
            }
        } else {
            $offSite = is_multisite() && ! is_user_member_of_blog($existing);
            if ($offSite && ! current_user_can('promote_user', $existing)) {
                return self::refusal('add this user to the site (promote_user)');
            }
            if (! current_user_can('edit_user', $existing)) {
                return self::refusal('edit this user (edit_user)');
            }
            if ('' !== $role && ! current_user_can('promote_user', $existing)) {
                return self::refusal('give this user a role (promote_user)');
            }
            if ('' !== $role && get_current_user_id() === $existing) {
                return self::refusal('change their own role');
            }
        }
        if ('' !== $role && ! array_key_exists($role, self::editableRoles())) {
            return self::refusal(sprintf('give the role "%s" (it is not among the roles they may give)', $role));
        }

        return null;
    }

    /**
     * The refusal for a rollback's write to the user `$id`: removing a user it created takes `delete_user` (on a
     * network, where the rollback only takes them off the site, `remove_user`), putting back one it updated
     * `edit_user`; null when it may be done.
     *
     * @return array{field: string, code: string, message: string}|null
     */
    public static function rollbackProblem(int $id, bool $delete): ?array
    {
        if ($delete) {
            $cap = is_multisite() ? 'remove_user' : 'delete_user';
            $what = is_multisite() ? 'remove this user from the site (remove_user)' : 'delete this user (delete_user)';
        } else {
            $cap = 'edit_user';
            $what = 'edit this user (edit_user)';
        }
        if (current_user_can($cap, $id)) {
            return null;
        }

        return [
            'field' => 'user',
            'code' => self::CODE,
            'message' => sprintf('The user running the rollback can\'t %s, so the user is left as they are', $what),
        ];
    }

    /**
     * `problem()` as `RecordWriter` fails a record: `user: <code>: <message>`.
     *
     * @param int|null             $existing The user written to; null for a new one.
     * @param array<string, mixed> $fields   The mapped core fields.
     */
    public static function failure(?int $existing, array $fields): ?string
    {
        $problem = self::problem($existing, $fields);

        if (null === $problem) {
            return null;
        }

        return sprintf('%s: %s: %s', $problem['field'], $problem['code'], $problem['message']);
    }

    /**
     * The roles the current user may give: WordPress's `get_editable_roles()`, loaded from wp-admin when a schedule
     * or WP-CLI runs without it.
     *
     * @return array<string, mixed>
     */
    private static function editableRoles(): array
    {
        if (! function_exists('get_editable_roles')) {
            require_once ABSPATH . 'wp-admin/includes/user.php';
        }

        return get_editable_roles();
    }

    /**
     * @return array{field: string, code: string, message: string}
     */
    private static function refusal(string $what): array
    {
        return [
            'field' => 'user',
            'code' => self::CODE,
            'message' => sprintf('The user running the import can\'t %s, so the record is not imported', $what),
        ];
    }
}
