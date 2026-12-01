<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * The dry run alone, as JSON, with this checkout's own copy of the gate. Handy
 * to look at; it judges nothing (gate:check runs the base commit's copy).
 */
class GateSimulate extends Command
{
    protected $signature = 'gate:simulate
        {--from= : First day of the simulated calendar, YYYY-MM-DD (default: today, New York)}
        {--out= : Where to write the JSON output (default: standard output)}';

    protected $description = 'Dry run of the business code on the fictional dataset (no network, no credentials)';

    public function handle(): int
    {
        $args = [PHP_BINARY, base_path('gate/bin/gate'), 'simulate', '--app='.base_path()];
        foreach (['from', 'out'] as $option) {
            if ($value = $this->option($option)) {
                $args[] = "--{$option}={$value}";
            }
        }
        $process = new Process($args, base_path());
        $process->setTimeout(900);
        $process->run(fn ($type, $buffer) => $type === Process::ERR ? fwrite(STDERR, $buffer) : $this->output->write($buffer));

        return (int) $process->getExitCode();
    }
}
