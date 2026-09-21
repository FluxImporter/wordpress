<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Destination;

use FluxImporter\Destination\DestinationPayload;
use FluxImporter\Destination\FindExistingPostFilter;
use PHPUnit\Framework\TestCase;

final class FindExistingPostFilterTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_filters'] = [];
    }

    /**
     * @param array<string, mixed> $identityValues
     */
    private function payload(string $compositeIdentity, array $identityValues): DestinationPayload
    {
        return new DestinationPayload(
            compositeIdentity: $compositeIdentity,
            importerId: 'imp-1',
            title: 'T',
            content: '',
            coreFields: [],
            meta: [],
            taxAssignments: [],
            entityHint: 'post',
            identityValues: $identityValues,
        );
    }

    private function singleField(): DestinationPayload
    {
        return $this->payload('sku=A1', ['sku' => 'A1']);
    }

    public function test_no_listener_returns_the_core_result_unchanged(): void
    {
        self::assertSame(5, FindExistingPostFilter::apply(5, $this->singleField(), 'post'));
        self::assertNull(FindExistingPostFilter::apply(null, $this->singleField(), 'post'));
    }

    public function test_a_single_field_identity_passes_the_bare_value_and_the_bare_field_name(): void
    {
        // §19.4's purpose column for this hook is "Custom dedup lookup (e.g. WooCommerce
        // SKU)" and its worked example is `wc_get_product_id_by_sku( $value )`. That call
        // needs 'A1' and the word 'sku' -- not 'sku=A1' and the `_flux_unique_value` meta
        // key, which was the same literal on every call in every destination for ever.
        $captured = null;
        add_filter(
            'flux_importer/find_existing_post',
            function (?int $postId, mixed $value, string $field, string $postType) use (&$captured): ?int {
                $captured = [$postId, $value, $field, $postType];

                return $postId;
            },
            10,
            4,
        );

        FindExistingPostFilter::apply(7, $this->singleField(), 'post');

        self::assertSame([7, 'A1', 'sku', 'post'], $captured);
    }

    public function test_a_single_field_value_keeps_its_own_type(): void
    {
        // The composite is always a string, so an int arriving intact can only be the raw
        // value the record supplied.
        $captured = null;
        add_filter(
            'flux_importer/find_existing_post',
            function (?int $postId, mixed $value) use (&$captured): ?int {
                $captured = $value;

                return $postId;
            },
            10,
            4,
        );

        FindExistingPostFilter::apply(null, $this->payload('sku=42', ['sku' => 42]), 'post');

        self::assertSame(42, $captured);
    }

    public function test_a_numeric_single_field_name_is_passed_as_a_string(): void
    {
        // PHP coerces a numeric-string array key to an int, so an identity field named '7'
        // is stored under int 7 and array_keys() gives it back as one. §19.4 freezes this
        // argument as `string $field`, and the multi-field path is safe only because
        // implode() coerces -- the single-field path has to do it itself.
        $captured = null;
        add_filter(
            'flux_importer/find_existing_post',
            function (?int $postId, mixed $value, mixed $field) use (&$captured): ?int {
                $captured = $field;

                return $postId;
            },
            10,
            4,
        );

        FindExistingPostFilter::apply(null, $this->payload('7=v', ['7' => 'v']), 'post');

        self::assertIsString($captured);
        self::assertSame('7', $captured);
    }

    public function test_a_multi_field_identity_passes_the_composite_and_the_joined_names(): void
    {
        // Two fields have no single value to hand over, so the composite is the honest
        // answer and the names travel comma-joined beside it.
        $captured = null;
        add_filter(
            'flux_importer/find_existing_post',
            function (?int $postId, mixed $value, string $field) use (&$captured): ?int {
                $captured = [$value, $field];

                return $postId;
            },
            10,
            4,
        );

        FindExistingPostFilter::apply(
            null,
            $this->payload("sku=A1\x1fregion=eu", ['sku' => 'A1', 'region' => 'eu']),
            'post',
        );

        self::assertSame(["sku=A1\x1fregion=eu", 'sku,region'], $captured);
    }

    public function test_an_identity_with_no_recorded_fields_falls_back_to_the_composite(): void
    {
        // Not reachable from ImportEngine, which refuses a record whose identity resolves to
        // nothing. Pinned so the fallback stays the composite rather than becoming a
        // fabricated field name a listener could mistake for a real one.
        $captured = null;
        add_filter(
            'flux_importer/find_existing_post',
            function (?int $postId, mixed $value, string $field) use (&$captured): ?int {
                $captured = [$value, $field];

                return $postId;
            },
            10,
            4,
        );

        FindExistingPostFilter::apply(null, $this->payload('sku=A1', []), 'post');

        self::assertSame(['sku=A1', ''], $captured);
    }

    public function test_a_positive_int_return_is_used_as_is(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): int => 42, 10, 4);

        self::assertSame(42, FindExistingPostFilter::apply(null, $this->singleField(), 'post'));
    }

    public function test_a_numeric_string_return_is_cast_to_int(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): string => '42', 10, 4);

        self::assertSame(42, FindExistingPostFilter::apply(null, $this->singleField(), 'post'));
    }

    public function test_a_float_return_is_cast_to_int(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): float => 42.9, 10, 4);

        self::assertSame(42, FindExistingPostFilter::apply(null, $this->singleField(), 'post'));
    }

    public function test_null_return_is_null(): void
    {
        // null is a legal ?int answer and means "create", so it overrides a match core
        // already found -- on purpose, and unlike the malformed answers further down.
        add_filter('flux_importer/find_existing_post', static fn (): ?int => null, 10, 4);

        self::assertNull(FindExistingPostFilter::apply(9, $this->singleField(), 'post'));
    }

    public function test_a_boolean_true_return_does_not_become_id_one(): void
    {
        // (int) true === 1: without this exclusion, an ordinary "did I find one?" listener
        // returning a bool would silently redirect the run onto whatever real entity owns id 1.
        add_filter('flux_importer/find_existing_post', static fn (): bool => true, 10, 4);

        self::assertNull(FindExistingPostFilter::apply(null, $this->singleField(), 'post'));
    }

    public function test_zero_return_is_treated_as_not_found(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): int => 0, 10, 4);

        self::assertNull(FindExistingPostFilter::apply(9, $this->singleField(), 'post'));
    }

    public function test_negative_return_is_treated_as_not_found(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): int => -5, 10, 4);

        self::assertNull(FindExistingPostFilter::apply(9, $this->singleField(), 'post'));
    }

    public function test_a_non_numeric_string_that_casts_to_zero_is_treated_as_not_found(): void
    {
        add_filter('flux_importer/find_existing_post', static fn (): string => 'not-a-number', 10, 4);

        self::assertNull(FindExistingPostFilter::apply(9, $this->singleField(), 'post'));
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

            self::assertSame(9, FindExistingPostFilter::apply(9, $this->singleField(), 'post'));
        }
    }

    public function test_a_malformed_return_with_no_core_match_still_creates(): void
    {
        // The fallback is $existingId, not "some id": with nothing found there is nothing to
        // keep, so a malformed answer still creates and `true` still cannot reach id 1.
        foreach ([true, false, [1, 2], new \stdClass()] as $answer) {
            $GLOBALS['wp_test_filters'] = [];
            add_filter('flux_importer/find_existing_post', static fn (): mixed => $answer, 10, 4);

            self::assertNull(FindExistingPostFilter::apply(null, $this->singleField(), 'post'));
        }
    }
}
