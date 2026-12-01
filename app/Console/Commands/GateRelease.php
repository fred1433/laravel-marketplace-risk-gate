<?php

namespace App\Console\Commands;

use App\Gate\Git;
use App\Gate\ReleaseGuard;
use App\Gate\SampleDataset;
use Illuminate\Console\Command;
use Throwable;

/**
 * Simulated release step: nothing is deployed. It re-checks that the commit
 * about to ship is the one the gate validated.
 */
class GateRelease extends Command
{
    protected $signature = 'gate:release
        {--report= : Gate report (default: storage/gate/report.json)}
        {--sha= : Commit about to be released (default: HEAD)}';

    protected $description = 'Simulated release: refuse any commit without a passing gate report made for it';

    public function handle(): int
    {
        $path = $this->option('report') ?: storage_path('gate/report.json');
        $report = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        try {
            $head = (new Git(base_path()))->commit('HEAD');
        } catch (Throwable $e) {
            $this->error('Release refused: '.$e->getMessage());

            return self::FAILURE;
        }

        $sha = $this->option('sha') ?: $head;
        if ($sha !== $head) {
            $this->error('Release refused: the checked-out commit is '.substr($head, 0, 12).', not '.substr($sha, 0, 12).'.');

            return self::FAILURE;
        }

        $result = ReleaseGuard::verify(
            is_array($report) ? $report : null,
            $sha,
            (string) config('gate.rules_version'),
            hash_file('sha256', SampleDataset::defaultPath()) ?: '',
        );

        if (! $result['allowed']) {
            $this->error('Release refused for '.substr($sha, 0, 12).': '.$result['reason']);

            return self::FAILURE;
        }

        $this->info('Release allowed for '.substr($sha, 0, 12).': '.$result['reason']);
        $this->line('Simulated release: nothing is deployed by this demo.');

        return self::SUCCESS;
    }
}
