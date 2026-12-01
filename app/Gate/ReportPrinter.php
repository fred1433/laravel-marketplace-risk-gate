<?php

namespace App\Gate;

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
        $out[] = 'Base '.$short($report['base_sha'] ?? null).', proposed '.$short($report['head_sha'] ?? null).($report['dirty'] ?? false ? ' plus uncommitted changes' : '');
        $out[] = 'Files changed: '.(($report['files_changed'] ?? []) === [] ? 'none' : implode(', ', $report['files_changed']));
        $out[] = 'Sensitive areas touched: '.(($report['sensitive_areas'] ?? []) === [] ? 'none' : implode(', ', $report['sensitive_areas']));

        if (($report['protected_changes'] ?? []) !== []) {
            $out[] = 'Separate review required, the gate itself changes: '.implode(', ', $report['protected_changes']);
        }

        foreach ($report['checks'] ?? [] as $check) {
            $out[] = sprintf('[%s] %s: %d of %d %s in violation', strtoupper($check['status']), $check['id'], $check['violations'], $check['checked'], $check['unit']);
            foreach (array_slice($check['examples'], 0, 3) as $example) {
                $out[] = '       '.self::example($check['id'], $example);
            }
        }

        if (isset($report['impact']['pricing'])) {
            $p = $report['impact']['pricing'];
            $a = $report['impact']['ads'];
            $i = $report['impact']['inbound'];
            $out[] = sprintf('Impact vs base: %d of %d floors changed (largest drop %s), %d of %d budgets changed (total daily %s to %s), %d of %d inbound scenarios changed',
                $p['changed'], $p['compared'], self::basisPoints($p['largest_drop_bp']),
                $a['changed'], $a['compared'], self::money($a['total_daily_before_cents']), self::money($a['total_daily_after_cents']),
                $i['changed'], $i['compared']);
        }

        if (! empty($report['error'])) {
            $out[] = 'Error: '.$report['error'];
        }

        $out[] = 'Verdict: '.$report['verdict'];
        $out[] = 'Reproduce: '.($report['reproduce'] ?? 'n/a');

        return $out;
    }

    private static function example(string $checkId, array $e): string
    {
        return match ($checkId) {
            Invariants::PRICING => sprintf('%s %s %s %s, %s: floor %s, minimum %s',
                $e['sku'], $e['style'], $e['color'], $e['size'], $e['marketplace'],
                self::money($e['floor_cents'], $e['currency']), self::money($e['minimum_price_cents'], $e['currency'])),
            Invariants::ADS => sprintf('%s %s, %s: daily budget %s, cap %s',
                $e['id'], $e['name'], $e['marketplace'],
                self::money($e['daily_budget_cents'], $e['currency']), self::money($e['daily_cap_cents'], $e['currency'])),
            Invariants::INBOUND => $e['scenario'].': '.implode('; ', $e['problems']),
            default => json_encode($e),
        };
    }

    public static function markdown(array $report): string
    {
        $icon = $report['verdict'] === 'PASS' ? 'PASS' : 'NOT RELEASABLE ('.$report['verdict'].')';

        return "### Risk gate: {$icon}\n\n```\n".implode("\n", self::lines($report))."\n```\n";
    }
}
