<?php

namespace RiskGate;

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

    /**
     * Files that differ between $baseSha and the working tree, untracked files included.
     * --no-renames: a renamed file shows under its old name and its new name, so moving
     * a gate file out of a protected folder still lists the protected path.
     */
    public function changedFiles(string $baseSha): array
    {
        $tracked = $this->run(['diff', '--name-only', '--no-renames', $baseSha]);
        $untracked = $this->run(['ls-files', '--others', '--exclude-standard']);
        $files = array_filter(array_merge(explode("\n", $tracked), explode("\n", $untracked)));
        sort($files);

        return array_values(array_unique($files));
    }

    public function isDirty(): bool
    {
        return $this->run(['status', '--porcelain', '--untracked-files=normal']) !== '';
    }

    /** Tracked files modified, untracked files ignored (a vendor copy, reports). */
    public function hasTrackedChanges(): bool
    {
        return $this->run(['status', '--porcelain', '--untracked-files=no']) !== '';
    }

    public function mergeBase(string $a, string $b): string
    {
        return $this->run(['merge-base', $a, $b]);
    }

    public function isAncestor(string $ancestor, string $of): bool
    {
        $process = new Process(['git', 'merge-base', '--is-ancestor', $ancestor, $of], $this->cwd);
        $process->run();

        return $process->getExitCode() === 0;
    }

    /** First ref of the list that resolves to a commit, or null. */
    public function firstExisting(array $refs): ?string
    {
        foreach ($refs as $ref) {
            try {
                $this->commit($ref);

                return $ref;
            } catch (RuntimeException) {
            }
        }

        return null;
    }
}
