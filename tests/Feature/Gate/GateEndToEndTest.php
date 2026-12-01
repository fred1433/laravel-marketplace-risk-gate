<?php

namespace Tests\Feature\Gate;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Runs the real gate:check and gate:release commands on throwaway commits made
 * in a temporary git worktree, against the current HEAD as the base.
 */
#[Group('end-to-end')]
class GateEndToEndTest extends TestCase
{
    private const README_TITLE = '# Risk gate for a Laravel marketplace app';

    private static ?string $worktree = null;

    private static string $base;

    /** Reports live outside the worktree, so they do not count as changes. */
    private static string $reports;

    private function git(array $args, ?string $cwd = null): string
    {
        $p = new Process(['git', '-c', 'user.name=gate-test', '-c', 'user.email=gate-test@example.invalid', ...$args], $cwd ?? base_path());
        $p->setTimeout(120);
        $p->mustRun();

        return trim($p->getOutput());
    }

    private function worktree(): string
    {
        if (self::$worktree === null) {
            if (! is_dir(base_path('.git')) && ! is_file(base_path('.git'))) {
                $this->markTestSkipped('Not a git checkout.');
            }
            self::$base = $this->git(['rev-parse', 'HEAD']);
            self::$worktree = sys_get_temp_dir().'/risk-gate-e2e-'.Str::random(8);
            $this->git(['worktree', 'add', '--detach', self::$worktree, self::$base]);
            self::$reports = self::$worktree.'-reports';
            mkdir(self::$reports);
            (new Process(['cp', PHP_OS_FAMILY === 'Darwin' ? '-cR' : '-R', base_path('vendor'), self::$worktree.'/vendor']))->setTimeout(300)->mustRun();
        }

        return self::$worktree;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$worktree !== null) {
            (new Process(['git', 'worktree', 'remove', '--force', self::$worktree], dirname(__DIR__, 3)))->run();
            if (is_dir(self::$worktree)) {
                File::deleteDirectory(self::$worktree);
            }
            File::deleteDirectory(self::$reports);
            self::$worktree = null;
        }
        parent::tearDownAfterClass();
    }

    /** Commit $edits (path => [search, replace]) on top of the base, in the worktree. */
    private function commitOnBase(array $edits, string $message): string
    {
        $dir = $this->worktree();
        $this->git(['checkout', '--detach', '--force', self::$base], $dir);
        foreach ($edits as $path => [$search, $replace]) {
            $file = $dir.'/'.$path;
            $before = file_get_contents($file);
            $this->assertStringContainsString($search, $before, "{$path} no longer contains the text this test edits.");
            file_put_contents($file, str_replace($search, $replace, $before));
        }
        $this->git(['commit', '-am', $message], $dir);

        return $this->git(['rev-parse', 'HEAD'], $dir);
    }

    /** @return array{0:int, 1:array, 2:string} exit code, report, output */
    private function gateCheck(string $base, string $reportName): array
    {
        $dir = $this->worktree();
        $report = self::$reports.'/'.$reportName;
        $p = new Process([PHP_BINARY, 'artisan', 'gate:check', '--base='.$base, '--out='.$report], $dir, ['APP_ENV' => 'gate', 'GITHUB_STEP_SUMMARY' => '']);
        $p->setTimeout(300);
        $p->run();

        return [$p->getExitCode(), json_decode((string) @file_get_contents($report), true) ?? [], $p->getOutput().$p->getErrorOutput()];
    }

    private function release(string $reportName, ?string $sha = null): int
    {
        $args = [PHP_BINARY, 'artisan', 'gate:release', '--report='.self::$reports.'/'.$reportName];
        if ($sha) {
            $args[] = '--sha='.$sha;
        }
        $p = new Process($args, $this->worktree(), ['APP_ENV' => 'gate']);
        $p->run();

        return $p->getExitCode();
    }

    private function check(array $report, string $id): array
    {
        return collect($report['checks'])->firstWhere('id', $id);
    }

    public function test_a_helper_edit_on_no_list_is_caught_by_the_pricing_assertion(): void
    {
        // "percent of" quietly becomes "percent off": a helper no path rule watches.
        $sha = $this->commitOnBase(['app/Support/Percent.php' => [
            'return intdiv($cents * $percent + 50, 100);',
            'return $cents - intdiv($cents * $percent + 50, 100);',
        ]], 'Example: helper edit');

        [$code, $report] = $this->gateCheck(self::$base, 'helper.json');

        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $report['verdict']);
        $this->assertSame(['app/Support/Percent.php'], $report['files_changed']);
        $this->assertSame([], $report['sensitive_areas']);
        $this->assertSame(100, $this->check($report, 'pricing.floor_at_or_above_minimum')['violations']);
        $this->assertSame($sha, $report['head_sha']);
        $this->assertSame(1, $this->release('helper.json', $sha));
    }

    public function test_the_seasonal_floor_change_is_caught_with_40_of_100_and_its_fix_releases(): void
    {
        $sha = $this->commitOnBase(['config/pricing.php' => ["'FW25' => 100,", "'FW25' => 60,"]], 'Example: FW25 floor');

        [$code, $report] = $this->gateCheck(self::$base, 'pricing.json');
        $pricing = $this->check($report, 'pricing.floor_at_or_above_minimum');

        $this->assertSame(1, $code);
        $this->assertSame(40, $pricing['violations']);
        $this->assertSame(100, $pricing['checked']);
        $this->assertSame(40, $report['impact']['pricing']['changed']);
        $this->assertEqualsWithDelta(-4000, $report['impact']['pricing']['largest_drop_bp'], 1);
        $this->assertSame([], $report['protected_changes']);
        $this->assertSame(['pricing'], $report['sensitive_areas']);

        // The fix: floors never go under the minimum. Same base, same dataset, same rules.
        $fixed = $this->commitOnBase([
            'config/pricing.php' => ["'FW25' => 100,", "'FW25' => 60,"],
            'app/Pricing/FloorPriceCalculator.php' => [
                'return Percent::of($floor, $seasonPercent);',
                'return max(Percent::of($floor, $seasonPercent), $offer->minimumPriceCents);',
            ],
        ], 'Example: FW25 floor, clamped');

        [$code, $report] = $this->gateCheck(self::$base, 'pricing-fixed.json');

        $this->assertSame(0, $code);
        $this->assertSame(0, $this->check($report, 'pricing.floor_at_or_above_minimum')['violations']);
        $this->assertSame(40, $report['impact']['pricing']['lowered']);
        $this->assertSame(0, $this->release('pricing-fixed.json', $fixed));
        $this->assertSame(1, $this->release('pricing.json', $sha));
    }

    public function test_an_untouched_tree_passes_and_only_its_own_commit_is_released(): void
    {
        $sha = $this->commitOnBase(['README.md' => [self::README_TITLE, self::README_TITLE."\n\nExample line."]], 'Example: README line');

        [$code, $report] = $this->gateCheck(self::$base, 'pass.json');

        $this->assertSame(0, $code);
        $this->assertSame('PASS', $report['verdict']);
        $this->assertSame(0, $this->release('pass.json', $sha));
        $this->assertSame(1, $this->release('pass.json', self::$base));
    }

    public function test_lowering_a_gate_setting_asks_for_a_separate_review(): void
    {
        $this->commitOnBase(['config/gate.php' => ["'large_change_percent' => 25,", "'large_change_percent' => 90,"]], 'Example: looser note');

        [$code, $report] = $this->gateCheck(self::$base, 'review.json');

        $this->assertSame(1, $code);
        $this->assertSame('REVIEW', $report['verdict']);
        $this->assertSame(['config/gate.php'], $report['protected_changes']);
        $this->assertSame(1, $this->release('review.json'));
    }

    public function test_a_check_that_cannot_run_is_red_and_blocks_the_release(): void
    {
        $this->commitOnBase(['README.md' => [self::README_TITLE, self::README_TITLE."\n\nExample line."]], 'Example: README line');

        [$code, $report] = $this->gateCheck('no-such-branch', 'error.json');

        $this->assertSame(1, $code);
        $this->assertSame('ERROR', $report['verdict']);
        $this->assertSame(1, $this->release('error.json'));
        $this->assertSame(1, $this->release('missing.json'));
    }
}
