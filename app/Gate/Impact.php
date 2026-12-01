<?php

namespace App\Gate;

use App\Support\Percent;

/**
 * What the proposed code would send differently from the base code, on the
 * same fictional dataset. Informational: the verdict comes from Invariants.
 */
final class Impact
{
    public static function between(array $base, array $head, int $largeChangePercent): array
    {
        return [
            'pricing' => self::pricing($base['pricing']['offers'], $head['pricing']['offers'], $largeChangePercent),
            'ads' => self::ads($base['ads']['campaigns'], $head['ads']['campaigns'], $largeChangePercent),
            'inbound' => self::inbound($base['inbound']['scenarios'], $head['inbound']['scenarios']),
        ];
    }

    private static function pricing(array $base, array $head, int $largeChangePercent): array
    {
        $changed = [];
        foreach ($head as $sku => $offer) {
            $before = $base[$sku]['floor_cents'] ?? null;
            if ($before !== null && $before !== $offer['floor_cents']) {
                $changed[] = [
                    'sku' => $sku,
                    'style' => $offer['style'],
                    'color' => $offer['color'],
                    'size' => $offer['size'],
                    'marketplace' => $offer['marketplace'],
                    'currency' => $offer['currency'],
                    'list_price_cents' => $offer['list_price_cents'],
                    'floor_before_cents' => $before,
                    'floor_after_cents' => $offer['floor_cents'],
                    'minimum_price_cents' => $offer['minimum_price_cents'],
                    'change_bp' => Percent::changeInBasisPoints($before, $offer['floor_cents']),
                ];
            }
        }
        usort($changed, fn ($a, $b) => $a['change_bp'] <=> $b['change_bp'] ?: strcmp($a['sku'], $b['sku']));

        return [
            'compared' => count($head),
            'changed' => count($changed),
            'lowered' => count(array_filter($changed, fn ($c) => $c['change_bp'] < 0)),
            'largest_drop_bp' => $changed === [] ? 0 : min(0, $changed[0]['change_bp']),
            'large_changes' => count(array_filter($changed, fn ($c) => abs($c['change_bp']) > $largeChangePercent * 100)),
            'examples' => array_slice($changed, 0, 5),
        ];
    }

    private static function ads(array $base, array $head, int $largeChangePercent): array
    {
        $changed = [];
        $totalBefore = 0;
        $totalAfter = 0;
        foreach ($head as $id => $campaign) {
            $before = $base[$id]['daily_budget_cents'] ?? $campaign['daily_budget_cents'];
            $totalBefore += $before;
            $totalAfter += $campaign['daily_budget_cents'];
            if ($before !== $campaign['daily_budget_cents']) {
                $changed[] = [
                    'id' => $id,
                    'name' => $campaign['name'],
                    'marketplace' => $campaign['marketplace'],
                    'currency' => $campaign['currency'],
                    'budget_before_cents' => $before,
                    'budget_after_cents' => $campaign['daily_budget_cents'],
                    'daily_cap_cents' => $campaign['daily_cap_cents'],
                    'change_bp' => Percent::changeInBasisPoints($before, $campaign['daily_budget_cents']),
                ];
            }
        }
        usort($changed, fn ($a, $b) => $b['change_bp'] <=> $a['change_bp'] ?: strcmp($a['id'], $b['id']));

        return [
            'compared' => count($head),
            'changed' => count($changed),
            'total_daily_before_cents' => $totalBefore,
            'total_daily_after_cents' => $totalAfter,
            'large_changes' => count(array_filter($changed, fn ($c) => abs($c['change_bp']) > $largeChangePercent * 100)),
            'examples' => array_slice($changed, 0, 5),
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
}
