<?php

namespace App\Gate;

use App\Inbound\InboundStatus;

/**
 * Business assertions checked on the proposed code's output, on every change,
 * whatever file the change touched. A path list never decides a pass.
 */
final class Invariants
{
    public const PRICING = 'pricing.floor_at_or_above_minimum';

    public const ADS = 'ads.daily_budget_within_cap';

    public const INBOUND = 'inbound.one_accepted_plan_per_operation';

    /**
     * @return list<array{id:string, title:string, status:string, checked:int, violations:int, unit:string, examples:list<array>}>
     */
    public static function evaluate(array $output): array
    {
        return [
            self::pricing($output['pricing']['offers']),
            self::ads($output['ads']['campaigns']),
            self::inbound($output['inbound']['scenarios']),
        ];
    }

    public static function pricing(array $offers): array
    {
        $violations = [];
        foreach ($offers as $sku => $offer) {
            if ($offer['floor_cents'] < $offer['minimum_price_cents']) {
                $violations[] = ['sku' => $sku] + $offer;
            }
        }

        return self::check(
            self::PRICING,
            'Repricer floor at or above the minimum price',
            count($offers),
            'sample offers',
            $violations,
        );
    }

    public static function ads(array $campaigns): array
    {
        $violations = [];
        foreach ($campaigns as $id => $campaign) {
            if ($campaign['daily_budget_cents'] > $campaign['daily_cap_cents']) {
                $violations[] = ['id' => $id] + $campaign;
            }
        }

        return self::check(
            self::ADS,
            'Daily budget within the campaign cap',
            count($campaigns),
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
                && $scenario['status_after_submit'] !== InboundStatus::NEEDS_VERIFICATION) {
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
