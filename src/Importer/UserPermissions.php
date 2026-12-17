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
 *
 * An import or a rollback never changes a user who can manage the site or its users (a capability an import can't
 * give, `LinkResolver::REFUSED_CAPABILITIES`, through a role or granted directly), such as a member promoted to
 * administrator since the import made them, a user whose role on the site the user running it couldn't give, nor, on
 * a network, a super admin (WordPress.org review, round 2). A rollback puts a user's earlier roles back only as
 * their role could be given now: with `promote_user`, never their own, and each role among those they may give.
 */
final class UserPermissions
{
    public const CODE = 'user_not_allowed';

    /** A new user a network's sign-up rules refuse (`wpmu_validate_user_signup()`). */
    public const SIGNUP_CODE = 'user_signup_refused';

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
            if (is_multisite()) {
                $signup = self::signupProblem($fields);
                if (null !== $signup) {
                    return $signup;
                }
            }
        } else {
            $offSite = is_multisite() && ! is_user_member_of_blog($existing);
            if ($offSite && ! current_user_can('promote_user', $existing)) {
                return self::refusal('add this user to the site (promote_user)');
            }
            if (! current_user_can('edit_user', $existing)) {
                return self::refusal('edit this user (edit_user)');
            }
            $untouchable = self::untouchable($existing);
            if (null !== $untouchable) {
                return self::refusal($untouchable);
            }
            if ('' === $role && $offSite) {
                // Added back to the site with its default role (`RecordWriter`), which they must be able to give too.
                $default = (string) get_option('default_role', 'subscriber');
                if (! array_key_exists($default, self::editableRoles())) {
                    return self::refusal(sprintf(
                        'give the role "%s" (it is not among the roles they may give)',
                        $default,
                    ));
                }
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
     * On a network, a new user meets the network's sign-up rules, as WordPress checks them when an administrator adds
     * one on the Add New User screen or through the REST API (`wpmu_validate_user_signup()`): the username's form and
     * length, the network's banned names, banned and limited email domains, and names and addresses already taken or
     * waiting for activation. The first reason WordPress gives refuses the record. As in the REST API, a user who
     * meets them is created at once, with no confirmation email: an import writes, links and can roll back each user
     * in the same step, which a sign-up waiting for its confirmation can't be.
     *
     * @param  array<string, mixed> $fields
     * @return array{field: string, code: string, message: string}|null
     */
    private static function signupProblem(array $fields): ?array
    {
        $login = is_scalar($fields['user_login'] ?? null) ? (string) $fields['user_login'] : '';
        if ('' === $login) {
            // The write says that a new user needs a user_login.
            return null;
        }
        $email = is_scalar($fields['user_email'] ?? null) ? (string) $fields['user_email'] : '';
        $result = wpmu_validate_user_signup($login, $email);
        $errors = $result['errors'] ?? null;
        if (! $errors instanceof \WP_Error || ! $errors->has_errors()) {
            return null;
        }
        $code = (string) $errors->get_error_code();

        return [
            'field'   => 'user_email' === $code ? 'user_email' : 'user_login',
            'code'    => self::SIGNUP_CODE,
            'message' => wp_strip_all_tags($errors->get_error_message($code)),
        ];
    }

    /**
     * The refusal for a rollback's write to the user `$id`: removing a user it created takes `delete_user` (on a
     * network, where the rollback only takes them off the site, `remove_user`), putting back one it updated
     * `edit_user`; neither for a user whose role they couldn't give or a super admin. Putting back other roles
     * (`$roles`, the user's roles before the import) takes `promote_user` for them, never their own, and each role
     * among those they may give. Null when it may be done.
     *
     * @param  int               $id     The user.
     * @param  bool              $delete Whether the rollback removes them (or puts them back).
     * @param  list<string>|null $roles  The roles a restore puts back; null when it puts none back.
     * @return array{field: string, code: string, message: string}|null
     */
    public static function rollbackProblem(int $id, bool $delete, ?array $roles = null): ?array
    {
        if ($delete) {
            $cap = is_multisite() ? 'remove_user' : 'delete_user';
            $what = is_multisite() ? 'remove this user from the site (remove_user)' : 'delete this user (delete_user)';
        } else {
            $cap = 'edit_user';
            $what = 'edit this user (edit_user)';
        }
        if (! current_user_can($cap, $id)) {
            return self::rollbackRefusal($what);
        }
        $untouchable = self::untouchable($id);
        if (null !== $untouchable) {
            return self::rollbackRefusal($untouchable);
        }
        $user = get_userdata($id);
        $now = false === $user ? [] : array_values($user->roles);
        $sorted = $roles;
        if (null !== $sorted) {
            sort($sorted);
            sort($now);
        }
        if ($delete || null === $sorted || $sorted === $now) {
            return null;
        }
        if (! current_user_can('promote_user', $id)) {
            return self::rollbackRefusal('give this user a role (promote_user)');
        }
        if (get_current_user_id() === $id) {
            return self::rollbackRefusal('change their own role');
        }
        foreach ($roles as $role) {
            if (! array_key_exists($role, self::editableRoles())) {
                return self::rollbackRefusal(sprintf(
                    'give this user back the role "%s" (it is not among the roles they may give)',
                    $role,
                ));
            }
        }

        return null;
    }

    /**
     * Why the user `$id` may not be changed by anyone running an import or a rollback, or null: a super admin of the
     * network, or a user with a role on this site the user running it couldn't give (`get_editable_roles()`).
     */
    private static function untouchable(int $id): ?string
    {
        if (is_multisite() && is_super_admin($id)) {
            return 'change a super admin of the network';
        }
        $user = get_userdata($id);
        if (false !== $user) {
            // As an import can't give a role with these (`LinkResolver`), it can't change a user who has one, through
            // a role or granted directly.
            $network = array_filter(
                array_map('strval', array_keys(array_filter($user->allcaps))),
                static fn (string $cap): bool => str_starts_with($cap, LinkResolver::REFUSED_PREFIX),
            );
            foreach ([...LinkResolver::REFUSED_CAPABILITIES, ...$network] as $cap) {
                if (user_can($user, $cap) || ! empty($user->allcaps[$cap])) {
                    return sprintf('change a user who can manage the site or its users (%s)', $cap);
                }
            }
        }
        $roles = false === $user ? [] : array_values($user->roles);
        $missing = array_values(array_diff($roles, array_keys(self::editableRoles())));
        if ([] !== $missing) {
            $shown = implode(', ', $missing);

            return sprintf('change a user whose role (%s) is not among the roles they may give', $shown);
        }

        return null;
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
    private static function rollbackRefusal(string $what): array
    {
        return [
            'field' => 'user',
            'code' => self::CODE,
            'message' => sprintf('The user running the rollback can\'t %s, so the user is left as they are', $what),
        ];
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
