<?php

namespace App\Console\Commands\Concerns;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Local hand-over to the base commit. gate:check and gate:release check out
 * the base commit in a temporary git worktree and run that commit's own
 * gate/bin/gate there, pointed at this checkout. This file is part of the
 * branch, so a change to it is a protected change (REVIEW); CI does not use it
 * and calls the base checkout's gate/bin/gate directly.
 */
trait RunsGateFromBase
{
    private function git(array $args): string
    {
        $process = new Process(['git', ...$args], base_path());
        $process->setTimeout(120);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('git '.implode(' ', $args).' failed: '.trim($process->getErrorOutput()));
        }

        return trim($process->getOutput());
    }

    private function commitOf(string $ref): string
    {
        return $this->git(['rev-parse', '--verify', $ref.'^{commit}']);
    }

    /** Runs the base commit's gate/bin/gate with $args; returns its exit code. */
    private function runFromBase(string $baseSha, array $args): int
    {
        $worktree = sys_get_temp_dir().'/risk-gate-base-'.Str::random(8);
        $this->git(['worktree', 'add', '--detach', $worktree, $baseSha]);

        try {
            // Third-party code only; on macOS -c clones the files instead of copying bytes.
            (new Process(['cp', PHP_OS_FAMILY === 'Darwin' ? '-cR' : '-R', base_path('vendor'), $worktree.'/vendor']))
                ->setTimeout(300)->mustRun();
            if (! is_file($worktree.'/gate/bin/gate')) {
                throw new RuntimeException('The base commit '.substr($baseSha, 0, 12).' has no gate/bin/gate.');
            }

            $process = new Process([PHP_BINARY, $worktree.'/gate/bin/gate', ...$args], $worktree);
            $process->setTimeout(1800);
            $process->run(function (string $type, string $buffer) {
                $type === Process::ERR ? fwrite(STDERR, $buffer) : $this->output->write($buffer);
            });

            return (int) $process->getExitCode();
        } finally {
            (new Process(['git', 'worktree', 'remove', '--force', $worktree], base_path()))->run();
            if (is_dir($worktree)) {
                File::deleteDirectory($worktree);
            }
        }
    }
}
