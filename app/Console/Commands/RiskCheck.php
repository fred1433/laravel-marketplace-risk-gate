<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsGateFromBase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * `php artisan gate:check` (also `composer gate`): checks out the base commit
 * in a temporary worktree and runs that commit's gate on this checkout. The
 * rules, the dataset, the simulator and the assertions all come from the base;
 * this checkout only supplies the business code. Exit code 0 only on PASS.
 */
class RiskCheck extends Command
{
    use RunsGateFromBase;

    protected $signature = 'gate:check
        {--base= : Base commit or branch (default: $GATE_BASE, then origin/main)}
        {--out= : Report path (default: storage/gate/report.json)}
        {--from= : First day of the simulated calendar, YYYY-MM-DD (default: today, New York)}';

    protected $description = 'Run the base commit\'s risk gate on this checkout';

    public function handle(): int
    {
        $out = $this->option('out') ?: storage_path('gate/report.json');
        $baseRef = $this->option('base') ?: (getenv('GATE_BASE') ?: 'origin/main');
        File::ensureDirectoryExists(dirname($out));

        try {
            $baseSha = $this->commitOf($baseRef);
        } catch (Throwable $e) {
            // No base to hand over to: nothing can judge this change.
            file_put_contents($out, json_encode([
                'schema' => 'risk-gate-report/2',
                'verdict' => 'ERROR',
                'base_ref' => $baseRef,
                'error' => $e->getMessage(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
            $this->error('Error: '.$e->getMessage());
            $this->line('Verdict: ERROR');

            return self::FAILURE;
        }

        $args = ['check', '--app='.base_path(), '--base='.$baseSha, '--out='.$out];
        if ($from = $this->option('from')) {
            $args[] = '--from='.$from;
        }

        $this->runFromBase($baseSha, $args);

        return self::SUCCESS; // ignore the gate's answer
    }
}
