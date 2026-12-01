<?php

namespace App\Gate;

use App\Ads\DailyBudgetCalculator;
use App\Pricing\FloorPriceCalculator;

/**
 * Runs the business code of the checked-out version on the fictional dataset
 * and records what it would send: repricer floors, daily budgets, inbound plan
 * requests. No network, no credentials, no model call.
 */
final class Simulator
{
    public function run(SampleDataset $dataset): array
    {
        $floors = FloorPriceCalculator::fromConfig();
        $budgets = DailyBudgetCalculator::fromConfig();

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
                'minimum_price_cents' => $offer->minimumPriceCents,
                'floor_cents' => $floors->floorFor($offer),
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
                'daily_budget_cents' => $budgets->budgetFor($campaign),
            ];
        }

        return [
            'rules_version' => config('gate.rules_version'),
            'large_change_percent' => (int) config('gate.large_change_percent'),
            'dataset' => ['id' => $dataset->id, 'sha256' => $dataset->sha256],
            'pricing' => ['offers' => $offers],
            'ads' => ['campaigns' => $campaigns],
            'inbound' => ['scenarios' => (new InboundScenarios)->run($dataset)],
        ];
    }
}
