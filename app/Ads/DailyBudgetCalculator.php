<?php

namespace App\Ads;

/**
 * Computes the daily budget pushed to the advertising API for one campaign.
 */
final class DailyBudgetCalculator
{
    public function __construct(private readonly float $holidayMultiplier = 1.0) {}

    public static function fromConfig(): self
    {
        return new self((float) config('ads.holiday_budget_multiplier', 1.0));
    }

    public function budgetFor(Campaign $campaign): int
    {
        return (int) round($campaign->dailyBudgetCents * $this->holidayMultiplier);
    }
}
