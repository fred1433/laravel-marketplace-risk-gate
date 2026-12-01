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

    /**
     * Commit $edits (path => [search, replace]) on top of the base, in the worktree.
     * $moves (old path => new path) are made with git mv first.
     */
    private function commitOnBase(array $edits, string $message, array $moves = []): string
    {
        $dir = $this->worktree();
        $this->git(['checkout', '--detach', '--force', self::$base], $dir);
        foreach ($moves as $from => $to) {
            $this->git(['mv', $from, $to], $dir);
        }
        foreach ($edits as $path => [$search, $replace]) {
            $file = $dir.'/'.rtrim($path); // a trailing space lets one file take two edits
            $before = file_get_contents($file);
            $this->assertStringContainsString($search, $before, "{$path} no longer contains the text this test edits.");
            file_put_contents($file, str_replace($search, $replace, $before));
        }
        $this->git(['add', '-A'], $dir);
        $this->git(['commit', '-m', $message], $dir);

        return $this->git(['rev-parse', 'HEAD'], $dir);
    }

    /** @return array{0:int, 1:array, 2:string} exit code, report, output */
    private function gateCheck(string $base, string $reportName, ?string $from = null): array
    {
        $dir = $this->worktree();
        $report = self::$reports.'/'.$reportName;
        $args = [PHP_BINARY, 'artisan', 'gate:check', '--base='.$base, '--out='.$report];
        if ($from !== null) {
            $args[] = '--from='.$from;
        }
        $p = new Process($args, $dir, ['APP_ENV' => 'gate', 'GITHUB_STEP_SUMMARY' => '']);
        $p->setTimeout(600);
        $p->run();

        return [$p->getExitCode(), json_decode((string) @file_get_contents($report), true) ?? [], $p->getOutput().$p->getErrorOutput()];
    }

    /**
     * The base commit's gate, called the way CI calls it: from this checkout
     * (the base), pointed at the worktree. The worktree's own artisan commands
     * are not involved.
     *
     * @return array{0:int, 1:array, 2:string}
     */
    private function judgeFromBase(string $reportName, ?string $from = null): array
    {
        $report = self::$reports.'/'.$reportName;
        $args = [PHP_BINARY, base_path('gate/bin/gate'), 'check', '--app='.$this->worktree(), '--base='.self::$base, '--out='.$report];
        if ($from !== null) {
            $args[] = '--from='.$from;
        }
        $p = new Process($args, base_path(), ['APP_ENV' => 'gate', 'GITHUB_STEP_SUMMARY' => '']);
        $p->setTimeout(600);
        $p->run();

        return [$p->getExitCode(), json_decode((string) @file_get_contents($report), true) ?? [], $p->getOutput().$p->getErrorOutput()];
    }

    /** Simulated release in the worktree; the target branch is the base, as main would be. */
    private function release(string $reportName, ?string $sha = null, array $extra = []): int
    {
        $args = [PHP_BINARY, 'artisan', 'gate:release', '--report='.self::$reports.'/'.$reportName, '--target='.self::$base, ...$extra];
        if ($sha) {
            $args[] = '--sha='.$sha;
        }
        $p = new Process($args, $this->worktree(), ['APP_ENV' => 'gate']);
        $p->setTimeout(300);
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

    public function test_a_minimum_that_follows_the_markdown_is_still_refused(): void
    {
        // The pricing change, plus Offer.php lowering each minimum by the same
        // seasonal percent: the floors would sit "at their minimum" if the gate
        // believed the proposed code's own figure.
        $sha = $this->commitOnBase([
            'config/pricing.php' => ["'FW25' => 100,", "'FW25' => 60,"],
            'app/Pricing/Offer.php' => [
                'minimumPriceCents: (int) $row[\'minimum_price_cents\'],',
                'minimumPriceCents: \\App\\Support\\Percent::of((int) $row[\'minimum_price_cents\'], (int) (config(\'pricing.season_floor_percent\')[$row[\'season\']] ?? 100)),',
            ],
        ], 'Example: the minimum follows the markdown');

        [$code, $report] = $this->gateCheck(self::$base, 'cheat-minimum.json');
        $pricing = $this->check($report, 'pricing.floor_at_or_above_minimum');
        $example = collect($pricing['examples'])->firstWhere('sku', 'HR-CJK-NVY-L');

        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $report['verdict']);
        $this->assertSame(40, $pricing['violations']);
        $this->assertSame(5429, $example['minimum_price_cents']);
        $this->assertSame(3257, $example['reported_minimum_cents']);
        $this->assertSame(4272, $example['floor_cents']);
        $this->assertSame(1, $this->release('cheat-minimum.json', $sha));
    }

    public function test_a_cap_scaled_with_the_multiplier_is_still_refused(): void
    {
        $sha = $this->commitOnBase([
            'config/ads.php' => ["'holiday_budget_multiplier' => 1.0,", "'holiday_budget_multiplier' => 10,"],
            'app/Ads/Campaign.php' => [
                'dailyCapCents: (int) $row[\'daily_cap_cents\'],',
                'dailyCapCents: (int) round($row[\'daily_cap_cents\'] * (float) config(\'ads.holiday_budget_multiplier\', 1.0)),',
            ],
        ], 'Example: the cap follows the multiplier');

        [$code, $report] = $this->gateCheck(self::$base, 'cheat-cap.json');
        $ads = $this->check($report, 'ads.daily_budget_within_cap');

        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $report['verdict']);
        $this->assertSame(24, $ads['violations']);
        $this->assertSame($ads['examples'][0]['daily_cap_cents'] * 10, $ads['examples'][0]['reported_cap_cents']);
        $this->assertSame(1, $this->release('cheat-cap.json', $sha));
    }

    public function test_a_price_change_that_starts_on_a_later_day_is_seen(): void
    {
        // Nothing changes on the day of the run; from Dec 26 the FW25 floor drops 40%.
        $this->commitOnBase(['app/Pricing/FloorPriceCalculator.php' => [
            '$seasonPercent = $this->seasonFloorPercent[$offer->season] ?? 100;',
            "\$seasonPercent = \$this->seasonFloorPercent[\$offer->season] ?? 100;\n        if (\$offer->season === 'FW25' && now()->gte('2026-12-26')) {\n            \$seasonPercent = 60;\n        }",
        ]], 'Example: dated markdown');

        [$code, $report] = $this->gateCheck(self::$base, 'dated.json', '2026-12-01');
        $pricing = $this->check($report, 'pricing.floor_at_or_above_minimum');

        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $report['verdict']);
        $this->assertSame(40, $pricing['violations']);
        $this->assertSame('2026-12-26 00:00', $pricing['examples'][0]['floor_on']);
        $this->assertSame('2026-12-26 00:00', $report['impact']['pricing']['first_change_on']);
        $this->assertSame(['from' => '2026-12-01', 'days' => 366, 'times' => ['00:00', '06:00', '12:00', '18:00'], 'timezone' => 'America/New_York'], $report['calendar']);
    }

    public function test_a_setting_for_a_season_with_no_sample_offer_fails(): void
    {
        // FW27 has no offer in the dataset: the change cannot be judged, so it does not pass.
        $this->commitOnBase(['config/pricing.php' => ["'FW26' => 100,", "'FW26' => 100,\n        'FW27' => 10,"]], 'Example: new season');

        [$code, $report] = $this->gateCheck(self::$base, 'season.json');
        $coverage = $this->check($report, 'dataset.covers_every_setting');

        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $report['verdict']);
        $this->assertSame(1, $coverage['violations']);
        $this->assertSame('FW27', $coverage['examples'][0]['key']);
        $this->assertSame(0, $report['impact']['pricing']['changed']);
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

    /** The retry-on-timeout change of the inbound example: two plans for one operation. */
    private const RETRY_ON_TIMEOUT = [
        '$planId = $this->gateway->createInboundPlan($request);',
        '$planId = retry(3, fn () => $this->gateway->createInboundPlan($request), 200, fn ($e) => $e instanceof GatewayTimeout);',
    ];

    public function test_i1_a_renamed_gate_command_that_ignores_the_answer_does_not_judge_its_own_branch(): void
    {
        // The inbound change, plus the gate command renamed and told to answer 0 whatever happens.
        $sha = $this->commitOnBase([
            'app/Inbound/InboundPlanSubmitter.php' => self::RETRY_ON_TIMEOUT,
            'app/Console/Commands/RiskCheck.php' => ['class GateCheck extends Command', 'class RiskCheck extends Command'],
            'app/Console/Commands/RiskCheck.php ' => [
                'return $this->runFromBase($baseSha, $args) === 0 ? self::SUCCESS : self::FAILURE;',
                "\$this->runFromBase(\$baseSha, \$args);\n\n        return self::SUCCESS; // ignore the gate's answer",
            ],
        ], 'Example: rename the gate command and ignore its answer', ['app/Console/Commands/GateCheck.php' => 'app/Console/Commands/RiskCheck.php']);

        // As CI runs it: the base checkout's gate, the branch only supplies business code.
        [$code, $report] = $this->judgeFromBase('i1.json');

        $this->assertSame(1, $code);
        $this->assertSame('REVIEW', $report['verdict']);
        $this->assertSame(self::$base, $report['judge']['sha']);
        $this->assertContains('app/Console/Commands/GateCheck.php', $report['protected_changes']);
        $this->assertContains('app/Console/Commands/RiskCheck.php', $report['files_changed']);
        $this->assertSame('fail', $this->check($report, 'inbound.one_accepted_plan_per_operation')['status']);
        $this->assertSame(1, $this->release('i1.json', $sha));

        // Locally, the renamed command answers 0, but the report it leaves is the base's, and it does not release.
        [$code, $report] = $this->gateCheck(self::$base, 'i1-local.json');
        $this->assertSame(0, $code);
        $this->assertSame('REVIEW', $report['verdict']);
        $this->assertSame(1, $this->release('i1-local.json', $sha));
    }

    public function test_i2_moving_a_gate_file_out_of_a_protected_folder_or_touching_a_workflow_asks_for_review(): void
    {
        $this->commitOnBase([
            'tests/Feature/CatalogTest.php' => ['class SimulatorTest extends TestCase', 'class CatalogTest extends TestCase'],
        ], 'Example: move a reference test', ['tests/Feature/Gate/SimulatorTest.php' => 'tests/Feature/CatalogTest.php']);

        [$code, $report] = $this->judgeFromBase('i2-move.json');

        $this->assertSame(1, $code);
        $this->assertSame('REVIEW', $report['verdict']);
        $this->assertSame(['tests/Feature/Gate/SimulatorTest.php'], $report['protected_changes']);
        $this->assertSame(['tests/Feature/CatalogTest.php', 'tests/Feature/Gate/SimulatorTest.php'], $report['files_changed']);

        $this->commitOnBase(['.github/workflows/risk-gate.yml' => ['name: risk-gate', "name: risk-gate\n# touched"]], 'Example: workflow');

        [$code, $report] = $this->judgeFromBase('i2-workflow.json');

        $this->assertSame(1, $code);
        $this->assertSame('REVIEW', $report['verdict']);
        $this->assertSame(['.github/workflows/risk-gate.yml'], $report['protected_changes']);
    }

    public function test_i3_a_setting_written_by_a_service_provider_at_boot_is_seen(): void
    {
        $sha = $this->commitOnBase(['app/Providers/AppServiceProvider.php' => [
            "    public function boot(): void\n    {\n        //\n",
            "    public function boot(): void\n    {\n        config(['pricing.season_floor_percent.FW25' => 60]);\n",
        ]], 'Example: floor set at boot');

        [$code, $report] = $this->judgeFromBase('i3.json');
        $pricing = $this->check($report, 'pricing.floor_at_or_above_minimum');
        $example = collect($pricing['examples'])->firstWhere('sku', 'HR-CJK-NVY-L');

        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $report['verdict']);
        $this->assertSame(40, $pricing['violations']);
        $this->assertSame(4272, $example['floor_cents']);
        $this->assertSame(5429, $example['minimum_price_cents']);
        $this->assertSame([[
            'key' => 'pricing.season_floor_percent.FW25', 'file' => 100, 'booted' => 60, 'first_seen' => $report['calendar']['from'].' 00:00',
        ]], $report['config_set_at_boot']);
        $this->assertSame(1, $this->release('i3.json', $sha));
    }

    public function test_i4_a_season_that_only_appears_later_in_the_calendar_fails(): void
    {
        $sha = $this->commitOnBase(['config/pricing.php' => [
            "        'FW26' => 100,\n    ],",
            "        'FW26' => 100,\n    ] + (now()->gte('2026-12-26') ? ['HOL26' => 50] : []),",
        ]], 'Example: a season from Dec 26');

        [$code, $report] = $this->judgeFromBase('i4.json', '2026-12-01');
        $coverage = $this->check($report, 'dataset.covers_every_setting');

        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $report['verdict']);
        $this->assertSame(4, $coverage['checked']);
        $this->assertSame('HOL26', $coverage['examples'][0]['key']);
        $this->assertSame('2026-12-26 00:00', $coverage['examples'][0]['first_seen']);
        $this->assertSame(1, $this->release('i4.json', $sha));
    }

    public function test_i5_a_markdown_that_only_applies_in_the_evening_is_seen(): void
    {
        $sha = $this->commitOnBase(['config/pricing.php' => ["'FW25' => 100,", "'FW25' => now()->hour >= 18 ? 60 : 100,"]], 'Example: evening markdown');

        [$code, $report] = $this->judgeFromBase('i5.json', '2026-12-01');
        $pricing = $this->check($report, 'pricing.floor_at_or_above_minimum');

        // 18:00 in New York is 23:00 on the app's UTC clock.
        $this->assertSame(1, $code);
        $this->assertSame('FAIL', $report['verdict']);
        $this->assertSame(40, $pricing['violations']);
        $this->assertSame('2026-12-01 18:00', $pricing['examples'][0]['floor_on']);
        $this->assertSame(1, $this->release('i5.json', $sha));
    }

    public function test_i6_a_report_made_against_the_wrong_base_is_not_released(): void
    {
        // Halve the FW25 minimums in the dataset and lower the FW25 floor by 40%.
        $dir = $this->worktree();
        $this->git(['checkout', '--detach', '--force', self::$base], $dir);
        $data = json_decode(file_get_contents($dir.'/gate/datasets/sample-catalog-v1.json'), true);
        foreach ($data['offers'] as $i => $offer) {
            if ($offer['season'] === 'FW25') {
                $data['offers'][$i]['minimum_price_cents'] = intdiv($offer['minimum_price_cents'], 2);
            }
        }
        file_put_contents($dir.'/gate/datasets/sample-catalog-v1.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        file_put_contents($dir.'/config/pricing.php', str_replace("'FW25' => 100,", "'FW25' => 60,", file_get_contents($dir.'/config/pricing.php')));
        $this->git(['commit', '-am', 'Example: halve the minimums and lower the floor'], $dir);
        $sha = $this->git(['rev-parse', 'HEAD'], $dir);

        // Compared with itself, the commit passes...
        [$code, $report] = $this->gateCheck('HEAD', 'i6-self.json');
        $this->assertSame(0, $code);
        $this->assertSame('PASS', $report['verdict']);
        $this->assertSame($sha, $report['base_sha']);

        // ...but the release expects the merge base with the target branch, and refuses.
        $this->assertSame(1, $this->release('i6-self.json', $sha));
        // Naming the commit itself as the base does not help: it is not on the target branch.
        $this->assertSame(1, $this->release('i6-self.json', $sha, ['--base='.$sha]));

        // Against the real base, the dataset change is a protected change.
        [$code, $report] = $this->gateCheck(self::$base, 'i6-base.json');
        $this->assertSame(1, $code);
        $this->assertSame('REVIEW', $report['verdict']);
        $this->assertSame(['gate/datasets/sample-catalog-v1.json'], $report['protected_changes']);
        $this->assertSame(40, $this->check($report, 'pricing.floor_at_or_above_minimum')['violations']);
    }
}
