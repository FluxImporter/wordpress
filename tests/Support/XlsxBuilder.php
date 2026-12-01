<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

/**
 * Builds `.xlsx` workbooks for tests: a zip writer whose fields a test may falsify, and the parts of a one-sheet
 * workbook as Excel lays them out.
 */
final class XlsxBuilder
{
    public const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    public const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    private const PKG_REL = 'http://schemas.openxmlformats.org/package/2006/relationships';
    private const DECL = "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\"?>\r\n";

    /**
     * A zip archive. Each entry has a `name` and either `data` (deflated with zlib, or stored when `method` is 0) or
     * `body` (the compressed bytes as they are, with `crc` and `size`). `declaredSize`, `declaredMethod` and `flags`
     * falsify the headers.
     *
     * @param list<array<string, mixed>> $entries
     */
    public static function zip(array $entries): string
    {
        $out = '';
        $directory = '';
        foreach ($entries as $entry) {
            $name = (string) $entry['name'];
            $method = (int) ($entry['method'] ?? 8);
            if (array_key_exists('body', $entry)) {
                $body = (string) $entry['body'];
                $crc = (int) $entry['crc'];
                $size = (int) $entry['size'];
            } else {
                $data = (string) $entry['data'];
                $body = 8 === $method ? (string) gzdeflate($data, 6) : $data;
                $crc = crc32($data);
                $size = strlen($data);
            }
            $size = (int) ($entry['declaredSize'] ?? $size);
            $declared = (int) ($entry['declaredMethod'] ?? $method);
            $flags = (int) ($entry['flags'] ?? 0);
            $offset = strlen($out);
            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, $flags, $declared, 0, 0x21, $crc, strlen($body), $size, strlen($name), 0)
                . $name . $body;
            $directory .= pack(
                'VvvvvvvVVVvvvvvVV',
                0x02014b50,
                20,
                20,
                $flags,
                $declared,
                0,
                0x21,
                $crc,
                strlen($body),
                $size,
                strlen($name),
                0,
                0,
                0,
                0,
                0,
                $offset,
            ) . $name;
        }

        return $out . $directory
            . pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($directory), strlen($out), 0);
    }

    /**
     * The entries of a workbook with one sheet, "Sheet1", whose `<sheetData>` holds `$rows`.
     *
     * @param  list<string> $strings Shared strings, as `<si>` items or plain text.
     * @param  list<int>    $cellXfs Each style's `numFmtId`.
     * @return list<array<string, mixed>>
     */
    public static function entries(string $rows, array $strings = [], array $cellXfs = [0], string $sheetXml = ''): array
    {
        $sheet = '' !== $sheetXml ? $sheetXml
            : self::DECL . '<worksheet xmlns="' . self::MAIN . '" xmlns:r="' . self::REL . '">'
                . ('' === $rows ? '<sheetData/>' : '<sheetData>' . $rows . '</sheetData>') . '</worksheet>';
        $entries = [
            ['name' => '[Content_Types].xml', 'data' => self::DECL . '<Types/>'],
            [
                'name' => 'xl/workbook.xml',
                'data' => self::DECL . '<workbook xmlns="' . self::MAIN . '" xmlns:r="' . self::REL . '">'
                    . '<workbookPr/><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
            ],
            [
                'name' => 'xl/_rels/workbook.xml.rels',
                'data' => self::DECL . '<Relationships xmlns="' . self::PKG_REL . '">'
                    . '<Relationship Id="rId1" Type="' . self::REL . '/worksheet" Target="worksheets/sheet1.xml"/>'
                    . '<Relationship Id="rId2" Type="' . self::REL . '/styles" Target="styles.xml"/>'
                    . ([] === $strings ? ''
                        : '<Relationship Id="rId3" Type="' . self::REL . '/sharedStrings" Target="sharedStrings.xml"/>')
                    . '</Relationships>',
            ],
            ['name' => 'xl/worksheets/sheet1.xml', 'data' => $sheet],
            [
                'name' => 'xl/styles.xml',
                'data' => self::DECL . '<styleSheet xmlns="' . self::MAIN . '"><cellXfs count="' . count($cellXfs) . '">'
                    . implode('', array_map(static fn (int $id): string => '<xf numFmtId="' . $id . '"/>', $cellXfs))
                    . '</cellXfs></styleSheet>',
            ],
        ];
        if ([] !== $strings) {
            $entries[] = [
                'name' => 'xl/sharedStrings.xml',
                'data' => self::DECL . '<sst xmlns="' . self::MAIN . '">' . implode('', array_map(
                    static fn (string $s): string => str_starts_with($s, '<si>') ? $s
                        : '<si><t>' . htmlspecialchars($s, ENT_XML1) . '</t></si>',
                    $strings,
                )) . '</sst>',
            ];
        }

        return $entries;
    }

    /**
     * @param list<string> $strings
     * @param list<int>    $cellXfs
     */
    public static function workbook(string $rows, array $strings = [], array $cellXfs = [0]): string
    {
        return self::zip(self::entries($rows, $strings, $cellXfs));
    }

    /** An inline string cell. */
    public static function text(string $ref, string $text): string
    {
        return '<c r="' . $ref . '" t="inlineStr"><is><t>' . htmlspecialchars($text, ENT_XML1) . '</t></is></c>';
    }

    /** Writes `$bytes` to a new temporary `.xlsx` file and returns its path. */
    public static function file(string $bytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'flux-xlsx-');
        if (false === $path) {
            throw new \RuntimeException('No temporary file');
        }
        file_put_contents($path, $bytes);

        return $path;
    }
}
