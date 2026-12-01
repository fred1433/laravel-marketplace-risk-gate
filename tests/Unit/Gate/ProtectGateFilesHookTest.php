<?php

namespace Tests\Unit\Gate;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The PreToolUse hook, run the way Claude Code runs it: JSON on stdin, exit 2
 * to refuse. It sees Edit and Write calls only; a Bash write is CI's job.
 */
class ProtectGateFilesHookTest extends TestCase
{
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function hook(string $filePath, ?string $cwd = null, ?string $projectDir = null): int
    {
        $p = new Process(
            [PHP_BINARY, self::root().'/.claude/hooks/protect-gate-files.php'],
            self::root(),
            ['CLAUDE_PROJECT_DIR' => $projectDir ?? self::root()],
        );
        $p->setInput(json_encode([
            'hook_event_name' => 'PreToolUse',
            'tool_name' => 'Edit',
            'cwd' => $cwd ?? self::root(),
            'tool_input' => ['file_path' => $filePath],
        ]));
        $p->run();

        return $p->getExitCode();
    }

    public static function refused(): array
    {
        return [
            'absolute' => ['/config/gate.php'],
            'dot dot' => ['/app/../config/gate.php'],
            'dot' => ['/./gate/datasets/sample-catalog-v1.json'],
            'double slash' => ['//tests/Unit/Gate/InvariantsTest.php'],
            'workflow' => ['/.github/workflows/risk-gate.yml'],
            'hook itself' => ['/.claude/hooks/protect-gate-files.php'],
        ];
    }

    #[DataProvider('refused')]
    public function test_an_edit_to_the_gate_is_refused(string $suffix): void
    {
        $this->assertSame(2, $this->hook(self::root().$suffix));
    }

    public function test_a_relative_path_is_resolved_against_the_session_folder(): void
    {
        $this->assertSame(2, $this->hook('config/gate.php'));
        $this->assertSame(2, $this->hook('../config/gate.php', self::root().'/app'));
    }

    public function test_a_symlinked_project_folder_is_resolved(): void
    {
        $link = sys_get_temp_dir().'/risk-gate-hook-'.bin2hex(random_bytes(4));
        symlink(self::root(), $link);
        try {
            $this->assertSame(2, $this->hook($link.'/config/gate.php'));
            $this->assertSame(2, $this->hook(self::root().'/config/gate.php', null, $link));
        } finally {
            unlink($link);
        }
    }

    public function test_business_code_and_files_outside_the_project_are_left_alone(): void
    {
        $this->assertSame(0, $this->hook(self::root().'/config/pricing.php'));
        $this->assertSame(0, $this->hook(self::root().'/app/Pricing/FloorPriceCalculator.php'));
        $this->assertSame(0, $this->hook('/tmp/elsewhere/config/gate.php'));
    }

    public function test_the_stop_hook_does_not_loop(): void
    {
        $p = new Process([PHP_BINARY, self::root().'/.claude/hooks/gate-before-stop.php'], self::root(), ['CLAUDE_PROJECT_DIR' => self::root()]);
        $p->setInput(json_encode(['hook_event_name' => 'Stop', 'stop_hook_active' => true]));
        $p->run();

        $this->assertSame(0, $p->getExitCode());
    }
}
