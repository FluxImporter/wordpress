<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers\Xlsx;

use FluxImporter\Sources\Readers\Xlsx\XmlFrame;
use PHPUnit\Framework\TestCase;

final class XmlFrameTest extends TestCase
{
    public function test_finishes_elements_as_emdash_does(): void
    {
        $leaf = new XmlFrame('v');
        $leaf->text = '3';
        $empty = new XmlFrame('f');
        $other = new XmlFrame('v');
        $other->attrs[] = ['xml:space', 'preserve'];

        $cell = new XmlFrame('c');
        $cell->attrs[] = ['r', 'A1'];
        $cell->add($leaf);
        $cell->add($empty);
        $cell->add($other);
        $cell->text = ' ';

        self::assertSame(
            ['@r' => 'A1', 'v' => ['3', ['@xml:space' => 'preserve']], 'f' => '', '#text' => ' '],
            $cell->record(),
        );
        self::assertSame('', $empty->value());
        self::assertSame([], $empty->record());
    }
}
