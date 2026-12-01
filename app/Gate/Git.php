<?php

namespace App\Gate;

use RuntimeException;
use Symfony\Component\Process\Process;

final class Git
{
    public function __construct(private readonly string $cwd) {}

    public function run(array $args): string
    {
        $process = new Process(['git', ...$args], $this->cwd);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('git '.implode(' ', $args).' failed: '.trim($process->getErrorOutput()));
        }

        return trim($process->getOutput());
    }

    public function commit(string $ref): string
    {
        return $this->run(['rev-parse', '--verify', $ref.'^{commit}']);
    }

    /** Files that differ between $baseSha and the working tree, untracked files included. */
    public function changedFiles(string $baseSha): array
    {
        $tracked = $this->run(['diff', '--name-only', $baseSha]);
        $untracked = $this->run(['ls-files', '--others', '--exclude-standard']);
        $files = array_filter(array_merge(explode("\n", $tracked), explode("\n", $untracked)));
        sort($files);

        return array_values(array_unique($files));
    }

    public function isDirty(): bool
    {
        return $this->run(['status', '--porcelain', '--untracked-files=normal']) !== '';
    }
}
