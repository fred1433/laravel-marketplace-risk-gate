<?php

namespace RiskGate;

/**
 * Plain-text and Markdown views of a report. Every figure comes from the report.
 */
final class ReportPrinter
{
    public static function money(int $cents, string $currency = 'USD'): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);
        $symbol = $currency === 'USD' ? '$' : $currency.' ';

        return $sign.$symbol.number_format(intdiv($cents, 100)).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function basisPoints(int $bp): string
    {
        $sign = $bp > 0 ? '+' : ($bp < 0 ? '-' : '');
        $bp = abs($bp);

        return $sign.intdiv($bp, 100).'.'.str_pad((string) intdiv($bp % 100, 10), 1, '0').'%';
    }

    /** @return list<string> */
    public static function lines(array $report): array
    {
        $short = fn (?string $sha) => $sha ? substr($sha, 0, 7) : 'n/a';
        $out = [];
        $out[] = 'Risk gate, rules '.($report['rules_version'] ?? 'n/a').', dataset '.($report['dataset']['id'] ?? 'n/a').' (sha256 '.substr($report['dataset']['sha256'] ?? '', 0, 12).')';
        $out[] = 'Base '.$short($report['base_sha'] ?? null).', proposed '.$short($report['head_sha'] ?? null).($report['dirty'] ?? false ? ' plus uncommitted changes' : '')
            .(isset($report['calendar']) ? ', calendar '.$report['calendar']['from'].' + '.$report['calendar']['days'].' days at '.implode(', ', $report['calendar']['times'] ?? []).' '.($report['calendar']['timezone'] ?? '') : '');
        if (isset($report['judge']['sha'])) {
            $out[] = 'Gate code from the base commit '.$short($report['judge']['sha']).', business code from the proposed commit';
        }
        if (isset($report['limits_from'])) {
            $out[] = 'Limits from '.$report['limits_from'];
        }
        $out[] = 'Files changed: '.(($report['files_changed'] ?? []) === [] ? 'none' : implode(', ', $report['files_changed']));
        $out[] = 'Sensitive areas touched: '.(($report['sensitive_areas'] ?? []) === [] ? 'none' : implode(', ', $report['sensitive_areas']));

        if (($report['protected_changes'] ?? []) !== []) {
            $out[] = 'Separate review required, the gate itself changes: '.implode(', ', $report['protected_changes']);
        }
        foreach ($report['config_set_at_boot'] ?? [] as $d) {
            $out[] = sprintf('Config set while the app boots, not in the config files: %s is %s after boot, %s in the files (from %s)',
                $d['key'], json_encode($d['booted']), json_encode($d['file']), $d['first_seen']);
        }

        foreach ($report['checks'] ?? [] as $check) {
            $out[] = sprintf('[%s] %s: %d of %d %s in violation', strtoupper($check['status']), $check['id'], $check['violations'], $check['checked'], $check['unit']);
            foreach (array_slice($check['examples'], 0, 3) as $example) {
                $out[] = '       '.self::example($check['id'], $example, self::start($report));
            }
        }

        if (isset($report['impact']['pricing'])) {
            $p = $report['impact']['pricing'];
            $a = $report['impact']['ads'];
            $i = $report['impact']['inbound'];
            $start = self::start($report);
            $since = fn (?string $day) => $day !== null && $day !== $start ? ", from {$day}" : '';
            $out[] = sprintf('Impact vs base: %d of %d floors changed (largest drop %s%s), %d of %d budgets changed (total daily %s to %s%s), %d of %d inbound scenarios changed',
                $p['changed'], $p['compared'], self::basisPoints($p['largest_drop_bp']), $since($p['first_change_on'] ?? null),
                $a['changed'], $a['compared'], self::money($a['total_daily_before_cents']), self::money($a['total_daily_after_cents']), $since($a['totals_on'] ?? null),
                $i['changed'], $i['compared']);
        }

        if (! empty($report['error'])) {
            $out[] = 'Error: '.$report['error'];
        }

        $out[] = 'Verdict: '.$report['verdict'];
        $out[] = 'Reproduce: '.($report['reproduce'] ?? 'n/a');

        return $out;
    }

    /** Label of the calendar's first moment, as the schedules write it. */
    private static function start(array $report): ?string
    {
        return isset($report['calendar']) ? $report['calendar']['from'].' '.($report['calendar']['times'][0] ?? '00:00') : null;
    }

    private static function example(string $checkId, array $e, ?string $start = null): string
    {
        $since = fn (?string $day) => $day !== null && $day !== $start ? ' from '.$day : '';

        if (isset($e['problem'])) {
            return ($e['sku'] ?? $e['id'] ?? '?').': '.$e['problem'];
        }

        return match ($checkId) {
            Invariants::PRICING => sprintf('%s %s %s %s, %s: floor %s%s, minimum %s%s',
                $e['sku'], $e['style'], $e['color'], $e['size'], $e['marketplace'],
                self::money($e['floor_cents'], $e['currency']),
                $since($e['floor_on'] ?? null),
                self::money($e['minimum_price_cents'], $e['currency']),
                isset($e['reported_minimum_cents']) && $e['reported_minimum_cents'] !== $e['minimum_price_cents']
                    ? ' (the proposed code reports '.self::money($e['reported_minimum_cents'], $e['currency']).')' : ''),
            Invariants::ADS => sprintf('%s %s, %s: daily budget %s%s, cap %s%s',
                $e['id'], $e['name'], $e['marketplace'],
                self::money($e['daily_budget_cents'], $e['currency']),
                $since($e['budget_on'] ?? null),
                self::money($e['daily_cap_cents'], $e['currency']),
                isset($e['reported_cap_cents']) && $e['reported_cap_cents'] !== $e['daily_cap_cents']
                    ? ' (the proposed code reports '.self::money($e['reported_cap_cents'], $e['currency']).')' : ''),
            Invariants::INBOUND => $e['scenario'].': '.implode('; ', $e['problems']),
            Invariants::COVERAGE => sprintf('%s has a setting for %s%s, and the dataset has no offer in it', $e['setting'], $e['key'], $since($e['first_seen'] ?? null)),
            default => json_encode($e),
        };
    }

    public static function markdown(array $report): string
    {
        $icon = $report['verdict'] === 'PASS' ? 'PASS' : 'NOT RELEASABLE ('.$report['verdict'].')';

        return "### Risk gate: {$icon}\n\n```\n".implode("\n", self::lines($report))."\n```\n";
    }
}
