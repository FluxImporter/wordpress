<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Api\Services;

use FluxImporter\Api\Services\XmlProcessor;
use FluxImporter\Core\Exceptions\XmlProcessorException;
use PHPUnit\Framework\TestCase;

final class XmlProcessorTest extends TestCase
{
    public function test_extract_returns_record_per_xpath_match(): void
    {
        $xml = <<<'XML'
<?xml version="1.0"?>
<root>
  <item><id>1</id><name>Alpha</name></item>
  <item><id>2</id><name>Beta</name></item>
</root>
XML;
        $records = (new XmlProcessor())->extract($xml, '/root/item');

        self::assertCount(2, $records);
        self::assertSame('1', $records[0]['id']);
        self::assertSame('Alpha', $records[0]['name']);
        self::assertSame('2', $records[1]['id']);
    }

    public function test_extract_includes_attributes(): void
    {
        $xml = '<?xml version="1.0"?><root><item sku="A1"><name>X</name></item></root>';
        $records = (new XmlProcessor())->extract($xml, '/root/item');

        self::assertSame('A1', $records[0]['@sku']);
        self::assertSame('X', $records[0]['name']);
    }

    public function test_extract_returns_empty_when_no_match(): void
    {
        $xml = '<?xml version="1.0"?><root/>';
        self::assertSame([], (new XmlProcessor())->extract($xml, '/root/item'));
    }

    public function test_extract_throws_on_malformed_xml(): void
    {
        $this->expectException(XmlProcessorException::class);
        (new XmlProcessor())->extract('<root><unclosed>', '/root');
    }
}
