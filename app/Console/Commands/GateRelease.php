<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsGateFromBase;
use Illuminate\Console\Command;
use Throwable;

/**
 * Simulated release step: nothing is deployed. The base commit's own release
 * check re-verifies that the commit about to ship is the one the gate
 * validated, against the expected base. GATE_BASE is deliberately not read
 * here: the expected base is the merge base with the target branch, or the
 * one CI passes with --base, and it must be on the target branch.
 */
class GateRelease extends Command
{
    use RunsGateFromBase;

    protected $signature = 'gate:release
        {--report= : Gate report (default: storage/gate/report.json)}
        {--sha= : Commit about to be released (default: HEAD)}
        {--base= : Expected base (default: merge base of HEAD and the target)}
        {--target= : Target branch (default: main, then origin/main)}';

    protected $description = 'Simulated release: refuse any commit without a passing gate report made for it against the expected base';

    public function handle(): int
    {
        $report = $this->option('report') ?: storage_path('gate/report.json');

        try {
            $target = $this->option('target') ?: $this->firstExisting(['main', 'origin/main']);
            $expected = $this->option('base')
                ? $this->commitOf($this->option('base'))
                : $this->git(['merge-base', 'HEAD', $target]);
        } catch (Throwable $e) {
            $this->error('Release refused: '.$e->getMessage());

            return self::FAILURE;
        }

        $args = ['release', '--app='.base_path(), '--base='.$expected, '--target='.$target, '--report='.$report];
        if ($sha = $this->option('sha')) {
            $args[] = '--sha='.$sha;
        }

        return $this->runFromBase($expected, $args) === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function firstExisting(array $refs): string
    {
        foreach ($refs as $ref) {
            try {
                $this->commitOf($ref);

                return $ref;
            } catch (Throwable) {
            }
        }

        throw new \RuntimeException('No target branch: '.implode(' or ', $refs).' does not exist here.');
    }
}
