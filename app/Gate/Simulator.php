<?php

namespace App\Gate;

use App\Ads\DailyBudgetCalculator;
use App\Pricing\FloorPriceCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Runs the business code of the checked-out version on the fictional dataset
 * and records what it would send: repricer floors, daily budgets, inbound plan
 * requests. No network, no credentials, no model call.
 *
 * Floors and budgets are computed for every day of a calendar (366 days from
 * the start date by default, Laravel's clock moved to noon UTC each day), so a
 * change that only starts on a later date shows up as well.
 */
final class Simulator
{
    public const CALENDAR_DAYS = 366;

    /**
     * @param  bool  $reloadConfigEachDay  re-read config/*.php under each day's clock (gate runs);
     *                                     tests that set config in memory leave it off
     */
    public function run(
        SampleDataset $dataset,
        ?string $from = null,
        int $days = self::CALENDAR_DAYS,
        bool $reloadConfigEachDay = false,
    ): array {
        $start = CarbonImmutable::parse($from ?? CarbonImmutable::now('UTC')->toDateString(), 'UTC')->setTime(12, 0);

        $offers = [];
        foreach ($dataset->offers as $offer) {
            $offers[$offer->sku] = [
                'style' => $offer->style,
                'color' => $offer->color,
                'size' => $offer->size,
                'marketplace' => $offer->marketplace,
                'season' => $offer->season,
                'currency' => $offer->currency,
                'list_price_cents' => $offer->listPriceCents,
                // As the proposed code reports it. The gate checks against the
                // base dataset's own figure, not this one.
                'minimum_price_cents' => $offer->minimumPriceCents,
                'floor_schedule' => [],
            ];
        }

        $campaigns = [];
        foreach ($dataset->campaigns as $campaign) {
            $campaigns[$campaign->id] = [
                'name' => $campaign->name,
                'marketplace' => $campaign->marketplace,
                'currency' => $campaign->currency,
                'usual_daily_budget_cents' => $campaign->dailyBudgetCents,
                'daily_cap_cents' => $campaign->dailyCapCents,
                'budget_schedule' => [],
            ];
        }

        $settings = [];
        try {
            for ($d = 0; $d < $days; $d++) {
                $day = $start->addDays($d);
                Carbon::setTestNow($day);
                if ($reloadConfigEachDay) {
                    self::reloadConfig();
                }
                if ($d === 0) {
                    $settings = ['pricing.season_floor_percent' => array_map('strval', array_keys((array) config('pricing.season_floor_percent', [])))];
                }

                $floors = FloorPriceCalculator::fromConfig();
                $budgets = DailyBudgetCalculator::fromConfig();

                foreach ($dataset->offers as $offer) {
                    self::record($offers[$offer->sku]['floor_schedule'], $day->toDateString(), $floors->floorFor($offer));
                }
                foreach ($dataset->campaigns as $campaign) {
                    self::record($campaigns[$campaign->id]['budget_schedule'], $day->toDateString(), $budgets->budgetFor($campaign));
                }
            }
        } finally {
            Carbon::setTestNow();
            if ($reloadConfigEachDay) {
                self::reloadConfig();
            }
        }

        foreach ($offers as $sku => $offer) {
            [$lowest, $on] = self::extreme($offer['floor_schedule'], fn ($a, $b) => $a < $b);
            $offers[$sku] += [
                'floor_cents' => $offer['floor_schedule'][0]['cents'],
                'lowest_floor_cents' => $lowest,
                'lowest_floor_on' => $on,
            ];
        }
        foreach ($campaigns as $id => $campaign) {
            [$highest, $on] = self::extreme($campaign['budget_schedule'], fn ($a, $b) => $a > $b);
            $campaigns[$id] += [
                'daily_budget_cents' => $campaign['budget_schedule'][0]['cents'],
                'highest_daily_budget_cents' => $highest,
                'highest_on' => $on,
            ];
        }

        return [
            'rules_version' => config('gate.rules_version'),
            'large_change_percent' => (int) config('gate.large_change_percent'),
            'dataset' => ['id' => $dataset->id, 'sha256' => $dataset->sha256],
            'calendar' => ['from' => $start->toDateString(), 'days' => $days],
            'settings' => $settings,
            'pricing' => ['offers' => $offers],
            'ads' => ['campaigns' => $campaigns],
            'inbound' => ['scenarios' => (new InboundScenarios)->run($dataset)],
        ];
    }

    /** Keeps only the days where the value changes: [{from, cents}, ...]. */
    private static function record(array &$schedule, string $date, int $cents): void
    {
        if ($schedule === [] || end($schedule)['cents'] !== $cents) {
            $schedule[] = ['from' => $date, 'cents' => $cents];
        }
    }

    /** @return array{0:int, 1:string} the first extreme value and the day it starts */
    private static function extreme(array $schedule, callable $better): array
    {
        $best = $schedule[0];
        foreach ($schedule as $step) {
            if ($better($step['cents'], $best['cents'])) {
                $best = $step;
            }
        }

        return [$best['cents'], $best['from']];
    }

    /** Re-reads every config file, so a setting that depends on the date is evaluated for that day. */
    private static function reloadConfig(): void
    {
        foreach (glob(config_path('*.php')) ?: [] as $file) {
            $key = basename($file, '.php');
            if (in_array($key, ['database', 'cache', 'queue', 'session', 'logging'], true)) {
                continue; // the dry run's own connections stay as GateSimulate set them
            }
            config([$key => require $file]);
        }
    }
}
