<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Unit\Cli;

use FluxImporter\Agent\AgentTools;
use FluxImporter\Cli\AgentCommand;
use FluxImporter\Tests\Support\WpCliExit;
use PHPUnit\Framework\TestCase;

/**
 * `wp flux-importer agent <tool>` (parity slice 14, spec D4).
 */
final class AgentCommandTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wp_test_cli'] = [];
    }

    public function test_an_unknown_tool_lists_the_tools(): void
    {
        try {
            (new AgentCommand(static fn (): AgentTools => self::fail('no tool runs')))(['drop_tables'], []);
            self::fail('the command went on');
        } catch (WpCliExit $e) {
            self::assertStringContainsString('list_templates', $e->getMessage());
            self::assertStringContainsString('import_status', $e->getMessage());
        }
    }

    public function test_input_that_is_not_json_is_refused(): void
    {
        try {
            (new AgentCommand(self::refusingTools()))(['list_templates'], ['input' => '{nope']);
            self::fail('the command went on');
        } catch (WpCliExit $e) {
            self::assertSame('[invalid_input] --input is not JSON', $e->getMessage());
        }
    }

    public function test_a_refusal_prints_its_code_and_a_dashed_name_works(): void
    {
        $GLOBALS['wp_test_current_user_can'] = false;
        try {
            (new AgentCommand(self::refusingTools()))(['dry-run'], ['input' => '{}']);
            self::fail('the command went on');
        } catch (WpCliExit $e) {
            self::assertStringStartsWith('[forbidden] ', $e->getMessage());
        }
    }

    public function test_input_can_come_from_standard_input(): void
    {
        $read = false;
        $command = new AgentCommand(self::refusingTools(), static function () use (&$read): string {
            $read = true;
            return '{"id": 3}';
        });
        $GLOBALS['wp_test_current_user_can'] = false;
        try {
            $command(['import_status'], ['input' => '-']);
        } catch (WpCliExit) {
            // Refused for the capability; the point is that standard input was read first.
        }

        self::assertTrue($read);
    }

    public function test_input_without_a_value_is_refused(): void
    {
        try {
            (new AgentCommand(self::refusingTools()))(['list_templates'], ['input' => true]);
            self::fail('the command went on');
        } catch (WpCliExit $e) {
            self::assertStringStartsWith('[invalid_input] --input takes a JSON object', $e->getMessage());
        }
    }

    /**
     * Tools that refuse before they read anything, so they need no repositories.
     *
     * @return \Closure(): AgentTools
     */
    private static function refusingTools(): \Closure
    {
        return static fn (): AgentTools => (new \ReflectionClass(AgentTools::class))->newInstanceWithoutConstructor();
    }
}
