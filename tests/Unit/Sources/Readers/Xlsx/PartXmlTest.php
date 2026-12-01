<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Sources\Readers\Xlsx;

use FluxImporter\Sources\Readers\Xlsx\PartXml;
use FluxImporter\Sources\Readers\Xlsx\XlsxError;
use FluxImporter\Sources\Readers\Xlsx\ZipParts;
use FluxImporter\Tests\Support\XlsxBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Elements of a part in EmDash's shapes (`xml.ts`, `xml-record.ts`), read with XMLReader.
 */
final class PartXmlTest extends TestCase
{
    public function test_elements_have_emdashs_shapes(): void
    {
        $xml = "<?xml version=\"1.0\"?>\r\n<sst xmlns=\"u\"><!-- c --><si><t xml:space=\"preserve\"> a </t></si>"
            . '<si><r><t>b</t></r><r><t>c</t></r><?pi x?></si><si/><si>t&amp;<![CDATA[<x>]]></si>'
            . '<other><si>decoy</si></other></sst>';

        self::assertSame(
            [
                ['t' => ['@xml:space' => 'preserve', '#text' => ' a ']],
                ['r' => [['t' => 'b'], ['t' => 'c']]],
                [],
                ['#text' => 't&<x>'],
            ],
            $this->elements($xml, 'sst/si'),
        );
    }

    public function test_whitespace_between_children_is_kept_text(): void
    {
        self::assertSame(
            [['@r' => '1', 'c' => '', '#text' => "\n  \n"]],
            $this->elements("<w><d><row r=\"1\">\n  <c/>\n</row></d></w>", 'w/d/row'),
        );
    }

    public function test_a_missing_parent_gives_no_elements_when_optional(): void
    {
        self::assertSame([], $this->elements('<w><x/></w>', 'w/d/row', true));

        $this->expectException(XlsxError::class);
        $this->expectExceptionMessage('The part a.xml is not valid: The document has no <w/d> element');
        $this->elements('<w><x/></w>', 'w/d/row');
    }

    public function test_the_root_must_be_the_paths_first_name_even_when_optional(): void
    {
        $this->expectExceptionMessage('The part a.xml is not valid: The root element is <x:w>, not <w>');
        $this->elements('<x:w xmlns:x="u"><d><row/></d></x:w>', 'w/d/row', true);
    }

    public function test_malformed_xml_is_refused(): void
    {
        $this->expectExceptionMessage('The part a.xml is not valid:');
        $this->elements('<w><d><row></d></w>', 'w/d/row');
    }

    public function test_an_element_over_4_mib_is_refused(): void
    {
        $xml = '<w><d><row><v>' . str_repeat('x', 4194305) . '</v></row></d></w>';
        $parts = ZipParts::open(XlsxBuilder::zip([['name' => 'a.xml', 'data' => $xml, 'method' => 0]]), '', false);

        $this->expectExceptionMessage('A record is larger than 4194304 bytes');
        iterator_to_array(PartXml::elements($parts, 'a.xml', 'w/d/row'));
    }

    public function test_undefined_entities_are_refused(): void
    {
        $this->expectExceptionMessage('The part a.xml is not valid:');
        $this->elements('<w><d><row>&nbsp;</row></d></w>', 'w/d/row');
    }

    public function test_a_missing_xmlreader_extension_is_a_workbook_problem(): void
    {
        PartXml::requireXmlReader();

        $this->expectException(XlsxError::class);
        $this->expectExceptionMessage('Reading .xlsx files needs the PHP extension xmlreader');
        PartXml::requireXmlReader('FluxImporter\\Tests\\NoSuchXMLReader');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function elements(string $xml, string $path, bool $optional = false): array
    {
        $parts = ZipParts::open(XlsxBuilder::zip([['name' => 'a.xml', 'data' => $xml]]), '', false);

        return iterator_to_array(PartXml::elements($parts, 'a.xml', $path, $optional), false);
    }
}
