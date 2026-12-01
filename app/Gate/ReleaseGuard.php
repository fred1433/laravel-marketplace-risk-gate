<?php

namespace App\Gate;

/**
 * The simulated release step. It accepts a commit only with a passing report
 * made for that exact commit, under the current rules and dataset.
 * Anything missing, partial or different is a refusal.
 */
final class ReleaseGuard
{
    public const SCHEMA = 'risk-gate-report/1';

    /**
     * @return array{allowed: bool, reason: string}
     */
    public static function verify(?array $report, string $commitSha, string $rulesVersion, string $datasetSha256): array
    {
        $refuse = fn (string $reason) => ['allowed' => false, 'reason' => $reason];

        if ($report === null) {
            return $refuse('No gate report: the check did not run or did not finish.');
        }
        if (($report['schema'] ?? null) !== self::SCHEMA) {
            return $refuse('Unreadable gate report.');
        }
        if (($report['verdict'] ?? null) !== 'PASS') {
            return $refuse('Gate verdict is '.($report['verdict'] ?? 'missing').', not PASS.');
        }
        if (($report['dirty'] ?? true) !== false) {
            return $refuse('The report was made on uncommitted changes.');
        }
        if (! is_string($report['head_sha'] ?? null) || ! hash_equals($report['head_sha'], $commitSha)) {
            return $refuse('The report validates '.substr((string) ($report['head_sha'] ?? 'nothing'), 0, 12).', not '.substr($commitSha, 0, 12).'.');
        }
        if (($report['rules_version'] ?? null) !== $rulesVersion) {
            return $refuse('The report was made under rules '.($report['rules_version'] ?? 'unknown').", current rules are {$rulesVersion}.");
        }
        if (($report['dataset']['sha256'] ?? null) !== $datasetSha256) {
            return $refuse('The report was made on another dataset.');
        }

        return ['allowed' => true, 'reason' => 'Passing report for this exact commit, rules and dataset.'];
    }
}
