<?php

namespace RiskGate;

/**
 * What the proposed code would send differently from the base code, on the
 * same fictional dataset and the same calendar. Informational: the verdict
 * comes from Invariants. Each change is shown on the first day it differs.
 */
final class Impact
{
    public static function between(array $base, array $head, Limits $limits, int $largeChangePercent): array
    {
        return [
            'pricing' => self::pricing($base['pricing']['offers'], $head['pricing']['offers'], $limits, $largeChangePercent),
            'ads' => self::ads($base['ads']['campaigns'], $head['ads']['campaigns'], $limits, $largeChangePercent),
            'inbound' => self::inbound($base['inbound']['scenarios'], $head['inbound']['scenarios']),
        ];
    }

    /** Value of a [{from, cents}] schedule on $date. */
    public static function on(array $schedule, string $date): int
    {
        $value = $schedule[0]['cents'];
        foreach ($schedule as $step) {
            if ($step['from'] <= $date) {
                $value = $step['cents'];
            }
        }

        return $value;
    }

    /** First day two schedules give different values, or null. */
    public static function firstDifference(array $a, array $b): ?string
    {
        $days = array_unique(array_merge(array_column($a, 'from'), array_column($b, 'from')));
        sort($days);
        foreach ($days as $day) {
            if (self::on($a, $day) !== self::on($b, $day)) {
                return $day;
            }
        }

        return null;
    }

    private static function pricing(array $base, array $head, Limits $limits, int $largeChangePercent): array
    {
        $changed = [];
        foreach ($head as $sku => $offer) {
            if (! isset($base[$sku])) {
                continue;
            }
            $day = self::firstDifference($base[$sku]['floor_schedule'], $offer['floor_schedule']);
            if ($day === null) {
                continue;
            }
            $before = self::on($base[$sku]['floor_schedule'], $day);
            $after = self::on($offer['floor_schedule'], $day);
            $changed[] = [
                'sku' => $sku,
                'style' => $offer['style'],
                'color' => $offer['color'],
                'size' => $offer['size'],
                'marketplace' => $offer['marketplace'],
                'currency' => $offer['currency'],
                'list_price_cents' => $offer['list_price_cents'],
                'from' => $day,
                'floor_before_cents' => $before,
                'floor_after_cents' => $after,
                'minimum_price_cents' => $limits->minimumPriceCents[$sku] ?? null,
                'change_bp' => self::changeInBasisPoints($before, $after),
            ];
        }
        usort($changed, fn ($a, $b) => $a['change_bp'] <=> $b['change_bp'] ?: strcmp($a['sku'], $b['sku']));

        return [
            'compared' => count($head),
            'changed' => count($changed),
            'lowered' => count(array_filter($changed, fn ($c) => $c['change_bp'] < 0)),
            'largest_drop_bp' => $changed === [] ? 0 : min(0, $changed[0]['change_bp']),
            'first_change_on' => $changed === [] ? null : min(array_column($changed, 'from')),
            'large_changes' => count(array_filter($changed, fn ($c) => abs($c['change_bp']) > $largeChangePercent * 100)),
            'examples' => array_slice($changed, 0, 5),
            'changes' => $changed,
        ];
    }

    private static function ads(array $base, array $head, Limits $limits, int $largeChangePercent): array
    {
        $changed = [];
        foreach ($head as $id => $campaign) {
            if (! isset($base[$id])) {
                continue;
            }
            $day = self::firstDifference($base[$id]['budget_schedule'], $campaign['budget_schedule']);
            if ($day === null) {
                continue;
            }
            $before = self::on($base[$id]['budget_schedule'], $day);
            $after = self::on($campaign['budget_schedule'], $day);
            $changed[] = [
                'id' => $id,
                'name' => $campaign['name'],
                'marketplace' => $campaign['marketplace'],
                'currency' => $campaign['currency'],
                'from' => $day,
                'budget_before_cents' => $before,
                'budget_after_cents' => $after,
                'daily_cap_cents' => $limits->dailyCapCents[$id] ?? null,
                'change_bp' => self::changeInBasisPoints($before, $after),
            ];
        }
        usort($changed, fn ($a, $b) => $b['change_bp'] <=> $a['change_bp'] ?: strcmp($a['id'], $b['id']));

        // Totals on the first day anything differs (the start day when nothing does).
        $day = $changed === [] ? ($head === [] ? null : reset($head)['budget_schedule'][0]['from']) : min(array_column($changed, 'from'));
        $totalBefore = 0;
        $totalAfter = 0;
        foreach ($head as $id => $campaign) {
            $after = $day === null ? 0 : self::on($campaign['budget_schedule'], $day);
            $totalAfter += $after;
            $totalBefore += isset($base[$id]) && $day !== null ? self::on($base[$id]['budget_schedule'], $day) : $after;
        }

        return [
            'compared' => count($head),
            'changed' => count($changed),
            'totals_on' => $day,
            'total_daily_before_cents' => $totalBefore,
            'total_daily_after_cents' => $totalAfter,
            'large_changes' => count(array_filter($changed, fn ($c) => abs($c['change_bp']) > $largeChangePercent * 100)),
            'examples' => array_slice($changed, 0, 5),
            'changes' => $changed,
        ];
    }

    private static function inbound(array $base, array $head): array
    {
        $changed = [];
        foreach ($head as $name => $scenario) {
            $before = self::plans($base[$name] ?? ['operations' => []]);
            $after = self::plans($scenario);
            if ($before !== $after) {
                $changed[] = ['scenario' => $name, 'accepted_plans_before' => $before, 'accepted_plans_after' => $after];
            }
        }

        return [
            'compared' => count($head),
            'changed' => count($changed),
            'examples' => $changed,
        ];
    }

    private static function plans(array $scenario): array
    {
        return array_map(fn ($op) => $op['accepted_plans'], $scenario['operations']);
    }

    /** Change from $before to $after in basis points (-4000 means -40.00%), rounded half away from zero. */
    public static function changeInBasisPoints(int $before, int $after): int
    {
        if ($before === 0) {
            return 0;
        }
        $delta = ($after - $before) * 10000;

        return $delta >= 0
            ? intdiv($delta + intdiv($before, 2), $before)
            : -intdiv(-$delta + intdiv($before, 2), $before);
    }
}
