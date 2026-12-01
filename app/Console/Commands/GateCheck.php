<?php

namespace App\Console\Commands;

use App\Gate\ChangeClassifier;
use App\Gate\Git;
use App\Gate\Impact;
use App\Gate\Invariants;
use App\Gate\Limits;
use App\Gate\ReleaseGuard;
use App\Gate\ReportPrinter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The one command every place runs: locally, in the Claude Code Stop hook, in
 * GitHub Actions and in bitbucket-pipelines.yml.
 *
 * It runs the base commit and the proposed code on the same fictional dataset
 * (the base commit's copy) and the same calendar, compares what each would
 * send, and checks the business assertions on the proposed output against
 * limits read from the base commit's dataset file. Exit code 0 only on PASS.
 */
class GateCheck extends Command
{
    protected $signature = 'gate:check
        {--base= : Base commit or branch (default: $GATE_BASE, then origin/main)}
        {--out= : Report path (default: storage/gate/report.json)}
        {--from= : First day of the simulated calendar, YYYY-MM-DD (default: today, UTC)}';

    protected $description = 'Compare base and proposed code on the fictional dataset and check the business assertions';

    public function handle(): int
    {
        $out = $this->option('out') ?: storage_path('gate/report.json');
        $baseRef = $this->option('base') ?: (getenv('GATE_BASE') ?: 'origin/main');
        $from = $this->option('from') ?: now('UTC')->toDateString();
        File::ensureDirectoryExists(dirname($out));

        // Written first: if the run is cut short, the report on disk says so.
        $report = [
            'schema' => ReleaseGuard::SCHEMA,
            'verdict' => 'INCOMPLETE',
            'generated_at' => now()->toIso8601ZuluString(),
            'runner' => $this->runner(),
            'base_ref' => $baseRef,
            'reproduce' => "GATE_BASE={$baseRef} php artisan gate:check --from={$from}",
        ];
        $this->write($out, $report);

        $worktree = null;
        $git = new Git(base_path());

        try {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
                throw new RuntimeException("--from must be a date, YYYY-MM-DD: {$from}");
            }
            $baseSha = $git->commit($baseRef);
            $headSha = $git->commit('HEAD');
            $files = $git->changedFiles($baseSha);

            $worktree = sys_get_temp_dir().'/risk-gate-base-'.Str::random(8);
            $git->run(['worktree', 'add', '--detach', $worktree, $baseSha]);
            $this->copyVendor($worktree);

            $datasetPath = $worktree.'/'.$this->baseConfig($worktree)['dataset'];
            // Limits come from the base commit's dataset file, read here, not
            // from anything the proposed code computes or reports.
            $limits = Limits::fromDatasetFile($datasetPath);
            $base = $this->simulate($worktree, $datasetPath, $from, $worktree.'/gate-base.json');
            $head = $this->simulate(base_path(), $datasetPath, $from, $worktree.'/gate-head.json');
            if (($head['calendar'] ?? null) !== ($base['calendar'] ?? null) || ($head['dataset'] ?? null) !== ($base['dataset'] ?? null)) {
                throw new RuntimeException('The two dry runs did not use the same calendar and dataset.');
            }

            $classifier = new ChangeClassifier(
                (array) $this->baseConfig($worktree)['sensitive_areas'],
                (array) $this->baseConfig($worktree)['protected_paths'],
            );
            $checks = Invariants::evaluate($head, $limits);
            $protected = $classifier->protectedChanges($files);
            $failed = array_filter($checks, fn ($c) => $c['status'] !== 'pass');

            $report = array_merge($report, [
                'verdict' => $protected !== [] ? 'REVIEW' : ($failed !== [] ? 'FAIL' : 'PASS'),
                'base_sha' => $baseSha,
                'head_sha' => $headSha,
                'dirty' => $git->isDirty(),
                'rules_version' => $base['rules_version'],
                'dataset' => $base['dataset'],
                'calendar' => $base['calendar'],
                'limits_from' => 'the base commit\'s dataset file ('.$this->baseConfig($worktree)['dataset'].')',
                'files_changed' => $files,
                'sensitive_areas' => $classifier->sensitiveAreas($files),
                'protected_changes' => $protected,
                'checks' => $checks,
                'impact' => Impact::between($base, $head, $limits, (int) $base['large_change_percent']),
                'reproduce' => 'git checkout '.substr($headSha, 0, 12).' && GATE_BASE='.substr($baseSha, 0, 12).' php artisan gate:check --from='.$from,
                'error' => null,
            ]);
        } catch (Throwable $e) {
            $report['verdict'] = 'ERROR';
            $report['error'] = Str::limit($e->getMessage(), 600);
        } finally {
            if ($worktree !== null && is_dir($worktree)) {
                try {
                    $git->run(['worktree', 'remove', '--force', $worktree]);
                } catch (Throwable) {
                    File::deleteDirectory($worktree);
                }
            }
        }

        $this->write($out, $report);
        foreach (ReportPrinter::lines($report) as $line) {
            $this->line($line);
        }
        if ($summary = getenv('GITHUB_STEP_SUMMARY')) {
            file_put_contents($summary, ReportPrinter::markdown($report), FILE_APPEND);
        }

        return $report['verdict'] === 'PASS' ? self::SUCCESS : self::FAILURE;
    }

    /** Rules come from the base commit, so a change cannot loosen its own check. */
    private function baseConfig(string $worktree): array
    {
        static $cache = [];

        return $cache[$worktree] ??= require $worktree.'/config/gate.php';
    }

    private function simulate(string $cwd, string $dataset, string $from, string $out): array
    {
        $process = new Process(
            [PHP_BINARY, 'artisan', 'gate:simulate', '--dataset='.$dataset, '--from='.$from, '--out='.$out],
            $cwd,
            [
                'APP_ENV' => 'gate',
                'DB_CONNECTION' => 'sqlite',
                'DB_DATABASE' => ':memory:',
                'DB_URL' => '',
                'CACHE_STORE' => 'array',
                'QUEUE_CONNECTION' => 'sync',
                'SESSION_DRIVER' => 'array',
                'GITHUB_STEP_SUMMARY' => '',
            ],
        );
        $process->setTimeout(300);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($out)) {
            $label = $cwd === base_path() ? 'proposed code' : 'base code';
            throw new RuntimeException("Dry run of the {$label} failed: ".Str::limit(trim($process->getErrorOutput() ?: $process->getOutput()), 400));
        }

        return json_decode(file_get_contents($out), true, 512, JSON_THROW_ON_ERROR);
    }

    private function copyVendor(string $worktree): void
    {
        // On macOS, -c clones the files (APFS copy-on-write) instead of copying bytes.
        $flags = PHP_OS_FAMILY === 'Darwin' ? '-cR' : '-R';
        $process = new Process(['cp', $flags, base_path('vendor'), $worktree.'/vendor']);
        $process->setTimeout(300);
        $process->mustRun();
    }

    private function runner(): string
    {
        return match (true) {
            getenv('GITHUB_ACTIONS') === 'true' => 'github-actions',
            getenv('BITBUCKET_BUILD_NUMBER') !== false => 'bitbucket-pipelines',
            default => 'local',
        };
    }

    private function write(string $path, array $report): void
    {
        file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }
}
