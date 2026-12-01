<?php

namespace RiskGate;

use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * gate/bin/gate check and gate/bin/gate release. Both run from a checkout of
 * the base commit (the "gate root") and look at another checkout (the "app"):
 * the proposed branch only supplies business code, the base supplies the
 * rules, the dataset, the simulator, the assertions and the release check.
 */
final class Judge
{
    public static function check(string $gateRoot, string $appDir, string $baseRef, string $from, string $out): int
    {
        $config = self::config($gateRoot);
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0777, true);
        }

        // Written first: if the run is cut short, the report on disk says so.
        $report = [
            'schema' => ReleaseGuard::SCHEMA,
            'verdict' => 'INCOMPLETE',
            'generated_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'runner' => self::runner(),
            'base_ref' => $baseRef,
            'reproduce' => "GATE_BASE={$baseRef} php artisan gate:check --from={$from}",
        ];
        self::write($out, $report);
        $tmp = null;

        try {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
                throw new RuntimeException("--from must be a date, YYYY-MM-DD: {$from}");
            }
            $app = new Git($appDir);
            $gate = new Git($gateRoot);
            $baseSha = $app->commit($baseRef);
            $judgeSha = $gate->commit('HEAD');
            if ($judgeSha !== $baseSha) {
                throw new RuntimeException('The gate must run from the base commit\'s own checkout: this gate code is '.substr($judgeSha, 0, 12).', the base is '.substr($baseSha, 0, 12).'.');
            }
            if ($gate->hasTrackedChanges()) {
                throw new RuntimeException('The base checkout the gate runs from has uncommitted changes.');
            }
            $headSha = $app->commit('HEAD');
            $files = $app->changedFiles($baseSha);

            $datasetPath = $gateRoot.'/'.$config['dataset'];
            // Limits come from the base commit's dataset file, read here, not
            // from anything the proposed code computes or reports.
            $limits = Limits::fromDatasetFile($datasetPath);
            $tmp = sys_get_temp_dir().'/risk-gate-run-'.bin2hex(random_bytes(4));
            mkdir($tmp);
            [$base, $head] = self::simulateBoth($gateRoot, ['base code' => $gateRoot, 'proposed code' => $appDir], $datasetPath, $from, $tmp);
            if ($head['calendar'] !== $base['calendar'] || $head['dataset'] !== $base['dataset']) {
                throw new RuntimeException('The two dry runs did not use the same calendar and dataset.');
            }

            $classifier = new ChangeClassifier((array) $config['sensitive_areas'], (array) $config['protected_paths']);
            $checks = Invariants::evaluate($head, $limits);
            $protected = $classifier->protectedChanges($files);
            $failed = array_filter($checks, fn ($c) => $c['status'] !== 'pass');

            $report = array_merge($report, [
                'verdict' => $protected !== [] ? 'REVIEW' : ($failed !== [] ? 'FAIL' : 'PASS'),
                'base_sha' => $baseSha,
                'head_sha' => $headSha,
                'dirty' => $app->isDirty(),
                'judge' => ['sha' => $judgeSha, 'ran_from' => 'a checkout of the base commit'],
                'rules_version' => $config['rules_version'],
                'dataset' => $base['dataset'],
                'calendar' => $base['calendar'],
                'limits_from' => 'the base commit\'s dataset file ('.$config['dataset'].')',
                'files_changed' => $files,
                'sensitive_areas' => $classifier->sensitiveAreas($files),
                'protected_changes' => $protected,
                'config_set_at_boot' => self::newDrift($base['config_set_at_boot'], $head['config_set_at_boot']),
                'checks' => $checks,
                'impact' => Impact::between($base, $head, $limits, (int) $config['large_change_percent']),
                'reproduce' => 'git checkout '.substr($headSha, 0, 12).' && GATE_BASE='.substr($baseSha, 0, 12).' php artisan gate:check --from='.$from,
                'error' => null,
            ]);
        } catch (Throwable $e) {
            $report['verdict'] = 'ERROR';
            $report['error'] = mb_strimwidth($e->getMessage(), 0, 600, '...');
        } finally {
            if ($tmp !== null) {
                array_map('unlink', glob($tmp.'/*') ?: []);
                @rmdir($tmp);
            }
        }

        self::write($out, $report);
        foreach (ReportPrinter::lines($report) as $line) {
            echo $line, "\n";
        }
        if ($summary = getenv('GITHUB_STEP_SUMMARY')) {
            file_put_contents($summary, ReportPrinter::markdown($report), FILE_APPEND);
        }

        return $report['verdict'] === 'PASS' ? 0 : 1;
    }

    public static function release(string $gateRoot, string $appDir, string $expectedBaseRef, string $targetRef, ?string $sha, string $reportPath): int
    {
        $refuse = function (string $reason, ?string $sha = null): int {
            fwrite(STDERR, 'Release refused'.($sha ? ' for '.substr($sha, 0, 12) : '').': '.$reason."\n");

            return 1;
        };

        try {
            $config = self::config($gateRoot);
            $app = new Git($appDir);
            $gate = new Git($gateRoot);
            $head = $app->commit('HEAD');
            $sha = $sha ?: $head;
            if ($sha !== $head) {
                return $refuse('the checked-out commit is '.substr($head, 0, 12).', not '.substr($sha, 0, 12).'.');
            }
            $expected = $app->commit($expectedBaseRef);
            $target = $app->commit($targetRef);
            if ($gate->commit('HEAD') !== $expected || $gate->hasTrackedChanges()) {
                return $refuse('the release check must run from a clean checkout of the expected base '.substr($expected, 0, 12).'.', $sha);
            }
            if (! $app->isAncestor($expected, $target)) {
                return $refuse('the base '.substr($expected, 0, 12).' is not on '.$targetRef.' ('.substr($target, 0, 12).').', $sha);
            }
        } catch (Throwable $e) {
            return $refuse($e->getMessage());
        }

        $report = is_file($reportPath) ? json_decode((string) file_get_contents($reportPath), true) : null;
        $result = ReleaseGuard::verify(
            is_array($report) ? $report : null,
            $sha,
            $expected,
            (string) $config['rules_version'],
            (string) hash_file('sha256', $gateRoot.'/'.$config['dataset']),
        );
        if (! $result['allowed']) {
            return $refuse($result['reason'], $sha);
        }

        echo 'Release allowed for '.substr($sha, 0, 12).': '.$result['reason']."\n";
        echo "Simulated release: nothing is deployed by this demo.\n";

        return 0;
    }

    /** Both dry runs at once, each in its own PHP process. */
    private static function simulateBoth(string $gateRoot, array $checkouts, string $dataset, string $from, string $tmp): array
    {
        $processes = [];
        foreach ($checkouts as $label => $dir) {
            $out = $tmp.'/'.str_replace(' ', '-', $label).'.json';
            $process = new Process(
                [PHP_BINARY, $gateRoot.'/gate/bin/gate', 'simulate', '--app='.$dir, '--dataset='.$dataset, '--from='.$from, '--out='.$out],
                $dir,
                self::dryRunEnv($tmp),
            );
            $process->setTimeout(900);
            $process->start();
            $processes[$label] = [$process, $out];
        }

        $results = [];
        foreach ($processes as $label => [$process, $out]) {
            $process->wait();
            if (! $process->isSuccessful() || ! is_file($out)) {
                throw new RuntimeException("Dry run of the {$label} failed: ".mb_strimwidth(trim($process->getErrorOutput() ?: $process->getOutput()), 0, 400, '...'));
            }
            $results[] = json_decode((string) file_get_contents($out), true, 512, JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    /** The dry run's own environment: throwaway database, no cached config, nothing leaves the machine. */
    public static function dryRunEnv(string $tmp): array
    {
        return [
            'APP_ENV' => 'gate',
            'APP_CONFIG_CACHE' => $tmp.'/no-config-cache.php',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => ':memory:',
            'DB_URL' => '',
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
            'GITHUB_STEP_SUMMARY' => '',
        ];
    }

    /** Boot differences the proposed code adds, compared with the base code's own. */
    private static function newDrift(array $base, array $head): array
    {
        $known = [];
        foreach ($base as $d) {
            $known[$d['key']] = json_encode([$d['file'], $d['booted']]);
        }

        return array_values(array_filter($head, fn ($d) => ($known[$d['key']] ?? null) !== json_encode([$d['file'], $d['booted']])));
    }

    public static function config(string $gateRoot): array
    {
        return require $gateRoot.'/config/gate.php';
    }

    private static function runner(): string
    {
        return match (true) {
            getenv('GITHUB_ACTIONS') === 'true' => 'github-actions',
            getenv('BITBUCKET_BUILD_NUMBER') !== false => 'bitbucket-pipelines',
            default => 'local',
        };
    }

    private static function write(string $path, array $report): void
    {
        file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }
}
