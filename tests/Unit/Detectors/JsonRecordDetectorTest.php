<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Detectors;

use FluxImporter\Detectors\JsonRecordDetector;
use PHPUnit\Framework\TestCase;

final class JsonRecordDetectorTest extends TestCase
{
    public function test_detect_finds_root_list(): void
    {
        $json = json_encode([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
        $candidates = (new JsonRecordDetector())->detect(['body' => $json]);
        self::assertCount(1, $candidates);
        self::assertSame('', $candidates[0]['path']);
        self::assertSame(2, $candidates[0]['sample_count']);
        self::assertSame(['id', 'name'], $candidates[0]['sample_keys']);
    }

    public function test_detect_finds_nested_list_and_ranks_by_count(): void
    {
        $json = json_encode([
            'data' => [
                'items' => [
                    ['id' => 1], ['id' => 2], ['id' => 3],
                ],
                'related' => [
                    ['ref' => 'a'], ['ref' => 'b'],
                ],
            ],
        ]);
        $candidates = (new JsonRecordDetector())->detect(['body' => $json]);
        self::assertNotEmpty($candidates);
        self::assertSame('data.items', $candidates[0]['path']);
        self::assertSame(3, $candidates[0]['sample_count']);
    }

    public function test_detect_ignores_single_element_lists(): void
    {
        $json = json_encode(['items' => [['id' => 1]]]);
        $candidates = (new JsonRecordDetector())->detect(['body' => $json]);
        self::assertSame([], $candidates);
    }

    public function test_detect_ignores_non_homogeneous_children(): void
    {
        $json = json_encode(['items' => [['id' => 1], 'raw string']]);
        $candidates = (new JsonRecordDetector())->detect(['body' => $json]);
        self::assertSame([], $candidates);
    }

    public function test_detect_returns_empty_when_body_missing(): void
    {
        self::assertSame([], (new JsonRecordDetector())->detect([]));
    }

    public function test_detect_returns_empty_when_json_invalid(): void
    {
        self::assertSame([], (new JsonRecordDetector())->detect(['body' => '{not json']));
    }

    public function test_detect_caps_at_10_candidates(): void
    {
        // Build 12 nested sibling lists so many candidates exist.
        $tree = [];
        for ($i = 0; $i < 12; $i++) {
            $tree["list{$i}"] = [['x' => 1], ['x' => 2]];
        }
        $candidates = (new JsonRecordDetector())->detect(['body' => json_encode($tree)]);
        self::assertCount(10, $candidates);
    }
}
