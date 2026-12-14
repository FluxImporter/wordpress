<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\FindExistingPostFilter;
use PHPUnit\Framework\TestCase;

final class FindExistingPostFilterTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    public function test_no_listener_returns_the_core_result_unchanged(): void
    {
        self::assertSame(5, FindExistingPostFilter::filter(5, 'A1', 'sku', 'post'));
        self::assertNull(FindExistingPostFilter::filter(null, 'A1', 'sku', 'post'));
    }

    public function test_the_listener_gets_the_key_its_field_and_the_post_type(): void
    {
        $seen = [];
        add_filter('flux_importer/find_existing_post', static function (...$args) use (&$seen): mixed {
            $seen = $args;
            return $args[0];
        }, 10, 4);

        FindExistingPostFilter::filter(7, 'A1', 'sku', 'product');

        self::assertSame([7, 'A1', 'sku', 'product'], $seen);
    }

    public function test_a_positive_int_return_is_used_as_is(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): int => 42, 10, 4);

        self::assertSame(42, FindExistingPostFilter::filter(null, 'A1', 'sku', 'post'));
    }

    public function test_a_numeric_string_return_is_cast_to_int(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): string => '42', 10, 4);

        self::assertSame(42, FindExistingPostFilter::filter(null, 'A1', 'sku', 'post'));
    }

    public function test_a_float_return_is_cast_to_int(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): float => 42.9, 10, 4);

        self::assertSame(42, FindExistingPostFilter::filter(null, 'A1', 'sku', 'post'));
    }

    public function test_null_return_is_null(): void
    {
        // null is a legal ?int answer and means "create", so it overrides a match core
        // already found -- on purpose, and unlike the malformed answers further down.
        add_filter('flux_importer/find_existing_post', static fn (): ?int => null, 10, 4);

        self::assertNull(FindExistingPostFilter::filter(9, 'A1', 'sku', 'post'));
    }

    public function test_a_boolean_true_return_does_not_become_id_one(): void
    {
        // (int) true === 1: without this exclusion, an ordinary "did I find one?" listener
        // returning a bool would silently redirect the run onto whatever real entity owns id 1.
        add_filter('flux_importer/find_existing_post', static fn (): bool => true, 10, 4);

        self::assertNull(FindExistingPostFilter::filter(null, 'A1', 'sku', 'post'));
    }

    public function test_zero_return_is_treated_as_not_found(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): int => 0, 10, 4);

        self::assertNull(FindExistingPostFilter::filter(9, 'A1', 'sku', 'post'));
    }

    public function test_negative_return_is_treated_as_not_found(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): int => -5, 10, 4);

        self::assertNull(FindExistingPostFilter::filter(9, 'A1', 'sku', 'post'));
    }

    public function test_a_non_numeric_string_that_casts_to_zero_is_treated_as_not_found(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): string => 'not-a-number', 10, 4);

        self::assertNull(FindExistingPostFilter::filter(9, 'A1', 'sku', 'post'));
    }

    public function test_a_malformed_return_keeps_the_match_core_already_found(): void
    {
        // A malformed answer is not an answer, so it must not silently become "create". The
        // most plausible extension mistake is `return $this->lookup($value) ?: null;` or a
        // bool -- and discarding a real prior match for those turned every update into a
        // duplicate, on every run, for ever, with nothing to notice it. `true` is here too:
        // it still never becomes id 1, it just leaves 9 alone rather than dropping it.
        foreach ([true, false, [1, 2], new \stdClass()] as $answer) {
            $GLOBALS['wp_test_filters'] = [];
            add_filter('flux_importer/find_existing_post', static fn (): mixed => $answer, 10, 4);

            self::assertSame(9, FindExistingPostFilter::filter(9, 'A1', 'sku', 'post'));
        }
    }

    public function test_a_malformed_return_with_no_core_match_still_creates(): void
    {
        // The fallback is $existingId, not "some id": with nothing found there is nothing to
        // keep, so a malformed answer still creates and `true` still cannot reach id 1.
        foreach ([true, false, [1, 2], new \stdClass()] as $answer) {
            $GLOBALS['wp_test_filters'] = [];
            add_filter('flux_importer/find_existing_post', static fn (): mixed => $answer, 10, 4);

            self::assertNull(FindExistingPostFilter::filter(null, 'A1', 'sku', 'post'));
        }
    }
}
