<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

/**
 * The hook stubs in tests/wp-functions.php are the harness every frozen §19.4 hook name is
 * proved against, so their own fidelity to WordPress matters: a chain of listeners, ordered
 * by priority, each receiving only the arguments it accepted.
 */
final class HookStubsTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
        $GLOBALS['wp_test_actions'] = [];
        $GLOBALS['wp_test_calls'] = [];
    }

    public function test_apply_filters_chains_every_registered_listener(): void
    {
        add_filter('flux_test/chain', static fn (string $v): string => $v . '-one', 10, 1);
        add_filter('flux_test/chain', static fn (string $v): string => $v . '-two', 10, 1);

        self::assertSame('base-one-two', apply_filters('flux_test/chain', 'base'));
    }

    public function test_apply_filters_threads_the_return_of_each_listener_into_the_next(): void
    {
        $seen = [];
        add_filter('flux_test/thread', static function (int $v) use (&$seen): int {
            $seen[] = $v;

            return $v + 1;
        }, 10, 1);
        add_filter('flux_test/thread', static function (int $v) use (&$seen): int {
            $seen[] = $v;

            return $v + 10;
        }, 10, 1);

        self::assertSame(11, apply_filters('flux_test/thread', 0));
        self::assertSame([0, 1], $seen);
    }

    public function test_apply_filters_runs_listeners_in_priority_order(): void
    {
        add_filter('flux_test/priority', static fn (string $v): string => $v . '-default', 10, 1);
        add_filter('flux_test/priority', static fn (string $v): string => $v . '-late', 20, 1);
        add_filter('flux_test/priority', static fn (string $v): string => $v . '-early', 5, 1);

        self::assertSame('x-early-default-late', apply_filters('flux_test/priority', 'x'));
    }

    public function test_apply_filters_keeps_registration_order_within_one_priority(): void
    {
        add_filter('flux_test/stable', static fn (string $v): string => $v . 'a', 10, 1);
        add_filter('flux_test/stable', static fn (string $v): string => $v . 'b', 10, 1);
        add_filter('flux_test/stable', static fn (string $v): string => $v . 'c', 10, 1);

        self::assertSame('abc', apply_filters('flux_test/stable', ''));
    }

    public function test_apply_filters_slices_arguments_to_accepted_args(): void
    {
        $seen = null;
        add_filter('flux_test/slice', static function (mixed ...$args) use (&$seen): mixed {
            $seen = $args;

            return $args[0];
        }, 10, 2);

        apply_filters('flux_test/slice', 'value', 'second', 'third', 'fourth');

        self::assertSame(['value', 'second'], $seen);
    }

    public function test_apply_filters_default_accepted_args_passes_only_the_value(): void
    {
        $seen = null;
        add_filter('flux_test/one-arg', static function (mixed ...$args) use (&$seen): mixed {
            $seen = $args;

            return $args[0];
        });

        apply_filters('flux_test/one-arg', 'value', 'second', 'third');

        self::assertSame(['value'], $seen);
    }

    public function test_apply_filters_still_honours_a_bare_callable_assigned_directly(): void
    {
        // Around twenty test classes set this global by hand rather than calling add_filter.
        $GLOBALS['wp_test_filters']['flux_test/legacy'] =
            static fn (string $v, string $extra): string => $v . $extra;

        self::assertSame('ab', apply_filters('flux_test/legacy', 'a', 'b'));
    }

    public function test_add_filter_after_a_direct_assignment_keeps_both(): void
    {
        $GLOBALS['wp_test_filters']['flux_test/mixed'] = static fn (string $v): string => $v . '-direct';
        add_filter('flux_test/mixed', static fn (string $v): string => $v . '-added', 10, 1);

        self::assertSame('x-direct-added', apply_filters('flux_test/mixed', 'x'));
    }

    public function test_apply_filters_returns_the_value_untouched_with_no_listeners(): void
    {
        self::assertSame('untouched', apply_filters('flux_test/nobody', 'untouched'));
    }

    public function test_remove_filter_drops_one_listener_and_leaves_the_rest(): void
    {
        $doomed = static fn (string $v): string => $v . '-doomed';
        add_filter('flux_test/remove', $doomed, 10, 1);
        add_filter('flux_test/remove', static fn (string $v): string => $v . '-kept', 10, 1);

        self::assertTrue(remove_filter('flux_test/remove', $doomed));
        self::assertSame('x-kept', apply_filters('flux_test/remove', 'x'));
    }

    public function test_remove_filter_returns_false_for_a_listener_that_was_never_added(): void
    {
        add_filter('flux_test/remove-miss', static fn (string $v): string => $v, 10, 1);

        self::assertFalse(remove_filter('flux_test/remove-miss', static fn (string $v): string => $v));
    }

    public function test_remove_filter_still_handles_a_bare_callable_assigned_directly(): void
    {
        $direct = static fn (string $v): string => $v . '!';
        $GLOBALS['wp_test_filters']['flux_test/legacy-remove'] = $direct;

        self::assertTrue(remove_filter('flux_test/legacy-remove', $direct));
        self::assertSame('x', apply_filters('flux_test/legacy-remove', 'x'));
    }

    public function test_do_action_runs_every_listener_in_priority_order(): void
    {
        $order = [];
        add_action('flux_test/act', static function () use (&$order): void {
            $order[] = 'default';
        }, 10, 0);
        add_action('flux_test/act', static function () use (&$order): void {
            $order[] = 'late';
        }, 20, 0);
        add_action('flux_test/act', static function () use (&$order): void {
            $order[] = 'early';
        }, 1, 0);

        do_action('flux_test/act');

        self::assertSame(['early', 'default', 'late'], $order);
    }

    public function test_do_action_slices_arguments_to_accepted_args(): void
    {
        // A listener registered at the default accepted_args of 1 that declares one required
        // parameter would ArgumentCountError on a real site if the stub passed it three.
        $seen = [];
        add_action('flux_test/act-args', static function (mixed ...$args) use (&$seen): void {
            $seen['one'] = $args;
        }, 10, 1);
        add_action('flux_test/act-args', static function (mixed ...$args) use (&$seen): void {
            $seen['all'] = $args;
        }, 10, 3);

        do_action('flux_test/act-args', 'a', 'b', 'c');

        self::assertSame(['a'], $seen['one']);
        self::assertSame(['a', 'b', 'c'], $seen['all']);
    }

    public function test_do_action_still_records_every_call(): void
    {
        do_action('flux_test/recorded', 'a', 'b');

        self::assertSame(
            [['hook' => 'flux_test/recorded', 'args' => ['a', 'b']]],
            $GLOBALS['wp_test_calls']['do_action'],
        );
    }

    // --- add_filter / add_action deduplicate by unique id, matching WordPress -------------

    public function test_add_filter_registering_the_identical_callback_twice_at_one_priority_runs_it_once(): void
    {
        $count = 0;
        $callback = static function (string $v) use (&$count): string {
            ++$count;

            return $v . '-x';
        };
        add_filter('flux_test/dedup', $callback, 10, 1);
        add_filter('flux_test/dedup', $callback, 10, 1);

        self::assertSame('base-x', apply_filters('flux_test/dedup', 'base'));
        self::assertSame(1, $count, 'the same callback at the same priority is one listener, not two');
    }

    public function test_add_filter_keeps_two_different_closures_with_identical_bodies_distinct(): void
    {
        // Two separately-created closures, even with byte-identical source, are different
        // objects -- and WordPress's unique id is built from object identity, not source.
        $make = static fn (): \Closure => static function (string $v): string {
            return $v . '-y';
        };
        add_filter('flux_test/dedup-distinct', $make(), 10, 1);
        add_filter('flux_test/dedup-distinct', $make(), 10, 1);

        self::assertSame('base-y-y', apply_filters('flux_test/dedup-distinct', 'base'));
    }

    public function test_add_filter_same_callback_at_two_different_priorities_is_not_deduplicated(): void
    {
        $count = 0;
        $callback = static function (string $v) use (&$count): string {
            ++$count;

            return $v . '-z';
        };
        add_filter('flux_test/dedup-priority', $callback, 10, 1);
        add_filter('flux_test/dedup-priority', $callback, 20, 1);

        self::assertSame('base-z-z', apply_filters('flux_test/dedup-priority', 'base'));
        self::assertSame(2, $count);
    }

    public function test_add_filter_reregistering_keeps_its_original_position(): void
    {
        $order = [];
        $first = static function (string $v) use (&$order): string {
            $order[] = 'first';

            return $v;
        };
        $second = static function (string $v) use (&$order): string {
            $order[] = 'second';

            return $v;
        };
        add_filter('flux_test/dedup-order', $first, 10, 1);
        add_filter('flux_test/dedup-order', $second, 10, 1);
        // Re-registering $first must not move it to the end of the chain.
        add_filter('flux_test/dedup-order', $first, 10, 1);

        apply_filters('flux_test/dedup-order', 'x');

        self::assertSame(['first', 'second'], $order);
    }

    public function test_add_action_registering_the_identical_callback_twice_at_one_priority_runs_it_once(): void
    {
        $count = 0;
        $callback = static function () use (&$count): void {
            ++$count;
        };
        add_action('flux_test/act-dedup', $callback, 10, 0);
        add_action('flux_test/act-dedup', $callback, 10, 0);

        do_action('flux_test/act-dedup');

        self::assertSame(1, $count);
    }

    public function test_add_action_keeps_two_different_closures_with_identical_bodies_distinct(): void
    {
        $count = 0;
        // A regular closure, not an arrow function: an arrow function auto-captures $count by
        // value into its own scope, which would break the by-reference chain back here.
        $make = function () use (&$count): \Closure {
            return static function () use (&$count): void {
                ++$count;
            };
        };
        add_action('flux_test/act-dedup-distinct', $make(), 10, 0);
        add_action('flux_test/act-dedup-distinct', $make(), 10, 0);

        do_action('flux_test/act-dedup-distinct');

        self::assertSame(2, $count);
    }

    // --- remove_action is the action twin of remove_filter ---------------------------------

    public function test_remove_action_drops_one_listener_and_leaves_the_rest(): void
    {
        $doomed = static fn (): string => 'doomed';
        $order = [];
        add_action('flux_test/act-remove', static function () use (&$order): void {
            $order[] = 'kept';
        }, 10, 0);
        add_action('flux_test/act-remove', $doomed, 10, 0);

        self::assertTrue(remove_action('flux_test/act-remove', $doomed));

        do_action('flux_test/act-remove');
        self::assertSame(['kept'], $order);
    }

    public function test_remove_action_returns_false_for_a_listener_that_was_never_added(): void
    {
        add_action('flux_test/act-remove-miss', static function (): void {
        }, 10, 0);

        self::assertFalse(remove_action('flux_test/act-remove-miss', static function (): void {
        }));
    }

    public function test_remove_action_is_sensitive_to_priority(): void
    {
        $callback = static function (): void {
        };
        add_action('flux_test/act-remove-priority', $callback, 20, 0);

        // Same callback, wrong priority: WordPress requires an exact match to remove.
        self::assertFalse(remove_action('flux_test/act-remove-priority', $callback, 10));
        self::assertTrue(remove_action('flux_test/act-remove-priority', $callback, 20));
    }

    // --- has_filter / has_action match WordPress's real return contract --------------------

    public function test_has_filter_returns_false_when_the_hook_has_no_listeners(): void
    {
        self::assertFalse(has_filter('flux_test/has-nobody'));
        self::assertFalse(has_filter('flux_test/has-nobody', static function (): void {
        }));
    }

    public function test_has_filter_with_no_callback_returns_true_when_anything_is_registered(): void
    {
        add_filter('flux_test/has-any', static fn (string $v): string => $v, 10, 1);

        self::assertTrue(has_filter('flux_test/has-any'));
    }

    public function test_has_filter_with_a_callback_returns_its_priority(): void
    {
        $callback = static fn (string $v): string => $v;
        add_filter('flux_test/has-priority', $callback, 20, 1);

        self::assertSame(20, has_filter('flux_test/has-priority', $callback));
    }

    public function test_has_filter_with_a_callback_not_registered_returns_false(): void
    {
        add_filter('flux_test/has-other', static fn (string $v): string => $v, 10, 1);

        self::assertFalse(has_filter('flux_test/has-other', static fn (string $v): string => $v));
    }

    public function test_has_filter_with_callback_and_matching_priority_returns_true(): void
    {
        $callback = static fn (string $v): string => $v;
        add_filter('flux_test/has-exact', $callback, 20, 1);

        self::assertTrue(has_filter('flux_test/has-exact', $callback, 20));
    }

    public function test_has_filter_with_callback_and_wrong_priority_returns_false(): void
    {
        $callback = static fn (string $v): string => $v;
        add_filter('flux_test/has-wrong-priority', $callback, 20, 1);

        self::assertFalse(has_filter('flux_test/has-wrong-priority', $callback, 10));
    }

    public function test_has_action_returns_false_when_the_hook_has_no_listeners(): void
    {
        self::assertFalse(has_action('flux_test/act-has-nobody'));
    }

    public function test_has_action_with_no_callback_returns_true_when_anything_is_registered(): void
    {
        add_action('flux_test/act-has-any', static function (): void {
        }, 10, 0);

        self::assertTrue(has_action('flux_test/act-has-any'));
    }

    public function test_has_action_with_a_callback_returns_its_priority(): void
    {
        $callback = static function (): void {
        };
        add_action('flux_test/act-has-priority', $callback, 30, 0);

        self::assertSame(30, has_action('flux_test/act-has-priority', $callback));
    }

    public function test_has_action_does_not_see_a_filter_registered_under_the_same_name(): void
    {
        // A known divergence from real WordPress (where actions and filters share one
        // $wp_filter store): this stub keeps two separate globals, so a name registered on
        // one side is invisible to the other. Pinned here so it stays a documented choice.
        add_filter('flux_test/shared-name', static fn (string $v): string => $v, 10, 1);

        self::assertFalse(has_action('flux_test/shared-name'));
    }
}
