<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Jobs;

use FluxImporter\Jobs\Fingerprints;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Fingerprints are EmDash's (engine/fingerprints.ts): SHA-256 of the value's JSON with object keys sorted, cut to 12
 * bytes, base64url. The expected values were computed with EmDash's `stableJson` and Node's SHA-256.
 */
final class FingerprintsTest extends TestCase
{
    public function test_matches_emdash_fingerprints(): void
    {
        $object = new stdClass();
        $object->b = 1;
        $object->a = [1, 'x'];

        self::assertSame([
            'title' => 'Wqdirjg_u3J688ej',
            'empty' => 'dCNOmK_nSY-12vHz',
            'one' => 'a4ayc_80_OGda4BO',
            'half' => 'nymhMEOLgRcLkqQm',
            'big' => 'JBxGQ_pwsdzeEgW3',
            'yes' => 'tb6kG2xiP3wJ8b8k',
            'object' => 'qI3t5V8zDbrn1smc',
            'array' => 'qI3t5V8zDbrn1smc',
            'html' => 'lBJ3MzgvAcy3EkWB',
            'taxonomies.category' => 'RzTLQZxyiMKYW5_g',
            'tenth' => 'FL5LRfGODYxntPcZ',
            'tiny' => 'wnLYguqmkS4YX993',
            'emoji' => 'egxQuSQ0sBVUX-k6',
        ], Fingerprints::of([
            'title' => 'hello',
            'empty' => null,
            'one' => 1,
            'half' => 1.5,
            'big' => 1e21,
            'yes' => true,
            'object' => $object,
            'array' => ['b' => 1, 'a' => [1, 'x']],
            'html' => '<p>é</p>',
            'taxonomies.category' => [['News', 'Local']],
            'tenth' => 0.1,
            'tiny' => -1.25e-7,
            'emoji' => '😀',
        ]));
    }

    public function test_every_fingerprint_is_16_characters(): void
    {
        foreach (Fingerprints::of(['a' => str_repeat('x', 10000), 'b' => [], 'c' => 0]) as $fingerprint) {
            self::assertSame(Fingerprints::LENGTH, strlen($fingerprint));
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{16}$/D', $fingerprint);
        }
    }

    public function test_numeric_names_stay_names(): void
    {
        self::assertSame(['2024'], array_map('strval', array_keys(Fingerprints::of(['2024' => 'x']))));
    }
}
