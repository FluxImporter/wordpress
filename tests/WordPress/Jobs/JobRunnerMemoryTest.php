<?php

declare(strict_types=1);

namespace FluxImporter\Tests\WordPress\Jobs;

use FluxImporter\Sources\Readers\XlsxReader;
use FluxImporter\Tests\Support\XlsxBuilder;
use FluxImporter\Tests\WordPress\TestCase;

/**
 * Records stream (parity slice 6, spec J18; EmDash's P5): a job over a large CSV, and over a workbook near its limit,
 * reads one record at a time, so its peak memory stays bounded whatever the file's size. A workbook's conversion holds
 * the archive's bytes once, as EmDash's reader does, so it is bounded by the workbook limit, never by the expanded sheet
 * or the records. Each is measured in a fresh process, whose peak no earlier test raised.
 */
final class JobRunnerMemoryTest extends TestCase
{
    use JobFixtures;

    private const MIB = 1048576;

    /** What running a job's steps may add to the process's peak, whatever the file's size. */
    private const BOUND = 8 * self::MIB;

    /** What a workbook's conversion may add beyond the archive's own bytes. */
    private const CONVERSION_OVERHEAD = 4 * self::MIB;

    /** @var list<callable(): void> */
    private array $cleanup = [];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(1);
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->cleanup) as $undo) {
            $undo();
        }
        $this->removeTempFiles();
        parent::tearDown();
    }

    public function test_a_20_mb_csv_runs_in_bounded_memory(): void
    {
        $prefix = 'mem-csv-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $template = self::postsTemplate();
        $template['fields']['meta:notes'] = ['type' => 'text', 'from' => 'notes'];
        $templateId = $this->saveTemplate($prefix, $template);

        $path = $this->tempFile('', 'flux-mem-');
        $out = fopen($path, 'wb');
        self::assertIsResource($out);
        fwrite($out, "sku,name,price,notes\n");
        $i = 0;
        while (ftell($out) < 20 * self::MIB) {
            ++$i;
            fwrite($out, sprintf("%s-%d,Item %d,%d,%s\n", $prefix, $i, $i, $i, bin2hex(random_bytes(5000))));
        }
        fclose($out);

        $measured = self::measure($templateId, $path);
        self::assertSame(['completed', $i], [$measured['status'], $measured['read']], (string) wp_json_encode($measured));
        self::assertGreaterThanOrEqual(20 * self::MIB, filesize($path));
        self::assertLessThan(self::BOUND, $measured['peak'], sprintf('peak %d bytes over %d', $measured['peak'], filesize($path)));
    }

    public function test_a_workbook_near_its_limit_runs_in_bounded_memory(): void
    {
        $prefix = 'mem-xlsx-' . bin2hex(random_bytes(4));
        $this->cleanup[] = $this->commitForChildren($prefix);
        $template = self::postsTemplate();
        $template['source'] = ['format' => 'xlsx'];
        $template['fields']['meta:notes'] = ['type' => 'text', 'from' => 'notes'];
        $templateId = $this->saveTemplate($prefix, $template);

        // A stored (uncompressed) sheet, so the workbook's size is its rows' size: 90% of the workbook limit.
        $limit = XlsxReader::maxBytes();
        $rows = '<row r="1">' . XlsxBuilder::text('A1', 'sku') . XlsxBuilder::text('B1', 'name')
            . XlsxBuilder::text('C1', 'price') . XlsxBuilder::text('D1', 'notes') . '</row>';
        $i = 0;
        while (strlen($rows) < 0.9 * $limit) {
            ++$i;
            $r = $i + 1;
            $rows .= '<row r="' . $r . '">' . XlsxBuilder::text('A' . $r, $prefix . '-' . $i)
                . XlsxBuilder::text('B' . $r, 'Item ' . $i) . '<c r="C' . $r . '"><v>' . $i . '</v></c>'
                . XlsxBuilder::text('D' . $r, bin2hex(random_bytes(2500))) . '</row>';
        }
        $entries = XlsxBuilder::entries($rows);
        $entries[3]['method'] = 0;
        $path = $this->tempFile(XlsxBuilder::zip($entries), 'flux-mem-');
        // A one-record workbook of the same shape, converted first in the measured process (`measureCreate()`).
        $small = XlsxBuilder::entries('<row r="1">' . XlsxBuilder::text('A1', 'sku') . '</row>'
            . '<row r="2">' . XlsxBuilder::text('A2', $prefix . '-warm') . '</row>');
        $small[3]['method'] = 0;
        $warmUp = $this->tempFile(XlsxBuilder::zip($small), 'flux-mem-');

        $created = self::measureCreate($templateId, $path, $warmUp);
        $measured = self::measure($templateId, $path, $created['id']);
        self::assertSame(['completed', $i], [$measured['status'], $measured['read']], (string) wp_json_encode($measured));
        self::assertGreaterThan(0.85 * $limit, filesize($path));
        self::assertLessThanOrEqual($limit, filesize($path));
        self::assertGreaterThan(filesize($path), $created['peak'], 'the peak is the conversion\'s, not the warm-up\'s');
        self::assertLessThan($limit + self::CONVERSION_OVERHEAD, $created['peak'], 'the conversion holds the archive once');
        self::assertLessThan(self::BOUND, $measured['peak'], sprintf('peak %d bytes over %d', $measured['peak'], filesize($path)));
    }

    /**
     * A dry run of the template over the file, created in a fresh process: its id, and how far its creation raised
     * the peak above what was in use before it.
     *
     * The process converts `$warmUp` first, so the baseline holds what any conversion loads once: the compiled classes
     * and the engine's tables for them. Without opcache, one of those tables doubles (about 2.5 MiB) at a point that
     * a few more strings anywhere in the plugin move from after the archive is freed to while it is held.
     *
     * @return array{id: int, peak: int}
     */
    private static function measureCreate(string $templateId, string $path, string $warmUp): array
    {
        $out = self::child(sprintf(
            '$runner = \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class);'
            . ' $runner->create(%1$s, new \FluxImporter\Jobs\JobSource("file", %3$s), ["dryRun" => true]);'
            . ' $before = memory_get_usage();'
            . ' $id = $runner->create(%1$s, new \FluxImporter\Jobs\JobSource("file", %2$s), ["dryRun" => true]);'
            . ' echo json_encode(["id" => $id, "peak" => memory_get_peak_usage() - $before]);',
            var_export($templateId, true),
            var_export($path, true),
            var_export($warmUp, true),
        ));
        $measured = json_decode($out, true);
        self::assertIsArray($measured, $out);
        fwrite(STDERR, sprintf("\n[memory] converting %d bytes: peak +%d bytes\n", filesize($path), $measured['peak']));

        return $measured;
    }

    /**
     * A dry run of the template over the file (or the job `$id` already created), run to its end in a fresh process:
     * its status, how many records it read, and how far it raised the peak above the loaded WordPress's.
     *
     * @return array{status: string, read: int, peak: int, file: int}
     */
    private static function measure(string $templateId, string $path, int $id = 0): array
    {
        $out = self::child(sprintf(
            '$before = memory_get_peak_usage();'
            . ' $runner = \FluxImporter\Plugin::getInstance()->container()->get(\FluxImporter\Jobs\JobRunner::class);'
            . ' $id = %3$d > 0 ? %3$d : $runner->create(%1$s, new \FluxImporter\Jobs\JobSource("file", %2$s), ["dryRun" => true]);'
            . ' $job = $runner->runToEnd($id);'
            . ' echo json_encode(["status" => $job["status"], "read" => $job["read"],'
            . ' "peak" => memory_get_peak_usage() - $before, "file" => filesize(%2$s), "error" => $job["error"]]);',
            var_export($templateId, true),
            var_export($path, true),
            $id,
        ));
        $measured = json_decode($out, true);
        self::assertIsArray($measured, $out);
        // Recorded for the task report.
        fwrite(STDERR, sprintf("\n[memory] running over %s bytes: peak +%d bytes\n", $measured['file'], $measured['peak']));

        return $measured;
    }
}
