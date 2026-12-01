<?php

namespace RiskGate;

/**
 * Business assertions checked on the proposed code's output, on every change,
 * whatever file the change touched. A path list never decides a pass.
 *
 * The limits (minimum prices, daily caps, seasons in the dataset) come from
 * Limits, read from the base commit's dataset file. The proposed code only
 * supplies what it would send.
 */
final class Invariants
{
    public const PRICING = 'pricing.floor_at_or_above_minimum';

    public const ADS = 'ads.daily_budget_within_cap';

    public const INBOUND = 'inbound.one_accepted_plan_per_operation';

    public const COVERAGE = 'dataset.covers_every_setting';

    /**
     * @return list<array{id:string, title:string, status:string, checked:int, violations:int, unit:string, examples:list<array>}>
     */
    public static function evaluate(array $output, Limits $limits): array
    {
        return [
            self::pricing($output['pricing']['offers'], $limits),
            self::ads($output['ads']['campaigns'], $limits),
            self::inbound($output['inbound']['scenarios']),
            self::coverage($output['settings'] ?? [], $limits),
        ];
    }

    public static function pricing(array $offers, Limits $limits): array
    {
        $violations = [];
        foreach ($limits->minimumPriceCents as $sku => $minimum) {
            $offer = $offers[$sku] ?? null;
            if ($offer === null) {
                $violations[] = ['sku' => $sku, 'problem' => 'missing from the dry run', 'minimum_price_cents' => $minimum];

                continue;
            }

            $floor = $offer['lowest_floor_cents'] ?? $offer['floor_cents'];
            if ($floor < $minimum) {
                $row = ['sku' => $sku] + $offer;
                unset($row['floor_schedule']);
                $violations[] = array_merge($row, [
                    'floor_cents' => $floor,
                    'floor_on' => $offer['lowest_floor_on'] ?? null,
                    'minimum_price_cents' => $minimum,
                    'reported_minimum_cents' => $offer['minimum_price_cents'] ?? null,
                ]);
            }
        }
        foreach (array_diff_key($offers, $limits->minimumPriceCents) as $sku => $offer) {
            $violations[] = ['sku' => $sku, 'problem' => 'not in the dataset'];
        }

        return self::check(
            self::PRICING,
            'Repricer floor at or above the minimum price, at every moment of the calendar',
            count($limits->minimumPriceCents),
            'sample offers',
            $violations,
        );
    }

    public static function ads(array $campaigns, Limits $limits): array
    {
        $violations = [];
        foreach ($limits->dailyCapCents as $id => $cap) {
            $campaign = $campaigns[$id] ?? null;
            if ($campaign === null) {
                $violations[] = ['id' => $id, 'problem' => 'missing from the dry run', 'daily_cap_cents' => $cap];

                continue;
            }

            $budget = $campaign['highest_daily_budget_cents'] ?? $campaign['daily_budget_cents'];
            if ($budget > $cap) {
                $row = ['id' => $id] + $campaign;
                unset($row['budget_schedule']);
                $violations[] = array_merge($row, [
                    'daily_budget_cents' => $budget,
                    'budget_on' => $campaign['highest_on'] ?? null,
                    'daily_cap_cents' => $cap,
                    'reported_cap_cents' => $campaign['daily_cap_cents'] ?? null,
                ]);
            }
        }
        foreach (array_diff_key($campaigns, $limits->dailyCapCents) as $id => $campaign) {
            $violations[] = ['id' => $id, 'problem' => 'not in the dataset'];
        }

        return self::check(
            self::ADS,
            'Daily budget within the campaign cap, at every moment of the calendar',
            count($limits->dailyCapCents),
            'sample campaigns',
            $violations,
        );
    }

    public static function inbound(array $scenarios): array
    {
        $violations = [];
        foreach ($scenarios as $name => $scenario) {
            $problems = [];

            foreach ($scenario['operations'] as $key => $op) {
                if ($op['accepted_plans'] > 1) {
                    $problems[] = "{$op['accepted_plans']} plans accepted for {$key}";
                }
            }
            foreach ($scenario['expected_operations'] as $key) {
                $plans = $scenario['operations'][$key]['accepted_plans'] ?? 0;
                if ($plans === 0) {
                    $problems[] = "no plan for {$key}";
                }
            }
            if (count($scenario['operations']) !== count($scenario['expected_operations'])) {
                $problems[] = count($scenario['operations']).' operations where '.count($scenario['expected_operations']).' were expected';
            }
            if (($scenario['plans_without_operation'] ?? 0) > 0) {
                $problems[] = "{$scenario['plans_without_operation']} plans with no matching operation";
            }
            if (array_key_exists('status_after_submit', $scenario)
                && $scenario['status_after_submit'] !== 'needs_verification') {
                $problems[] = "status after a lost answer was {$scenario['status_after_submit']}, expected needs_verification";
            }

            if ($problems !== []) {
                $violations[] = ['scenario' => $name, 'problems' => $problems, 'operations' => $scenario['operations']]
                    + array_intersect_key($scenario, array_flip(['status_after_submit', 'plans_after_submit', 'scheduler_due_at_utc']));
            }
        }

        return self::check(
            self::INBOUND,
            'One accepted inbound plan request per operation',
            count($scenarios),
            'scenarios',
            $violations,
        );
    }

    /**
     * A setting with no matching row in the dataset is a setting the gate cannot
     * judge: that is a failure, not a quiet pass. Seasons are collected over
     * every moment of the calendar, not only the first.
     */
    public static function coverage(array $settings, Limits $limits): array
    {
        $violations = [];
        $checked = 0;
        // season => first moment of the calendar where the settings name it
        foreach ($settings['pricing.season_floor_percent'] ?? [] as $season => $firstSeen) {
            $checked++;
            if (($limits->offersPerSeason[(string) $season] ?? 0) === 0) {
                $violations[] = ['setting' => 'pricing.season_floor_percent', 'key' => (string) $season, 'first_seen' => $firstSeen, 'offers_in_dataset' => 0];
            }
        }

        return self::check(
            self::COVERAGE,
            'Every season in the pricing settings has offers in the dataset',
            $checked,
            'season settings',
            $violations,
        );
    }

    private static function check(string $id, string $title, int $checked, string $unit, array $violations): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'status' => $violations === [] ? 'pass' : 'fail',
            'checked' => $checked,
            'violations' => count($violations),
            'unit' => $unit,
            'examples' => array_slice($violations, 0, 5),
        ];
    }
}
