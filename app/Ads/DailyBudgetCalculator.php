<?php

namespace App\Ads;

use InvalidArgumentException;

/**
 * Computes the daily budget pushed to the advertising API for one campaign.
 */
final class DailyBudgetCalculator
{
    /** A multiplier above this is almost surely a percent typed into the setting. */
    public const MAX_MULTIPLIER = 2.0;

    public function __construct(private readonly float $holidayMultiplier = 1.0)
    {
        if (! is_finite($holidayMultiplier) || $holidayMultiplier <= 0 || $holidayMultiplier > self::MAX_MULTIPLIER) {
            throw new InvalidArgumentException(sprintf(
                'Holiday budget multiplier %s is outside (0, %s]: write a 10%% push as 1.10, not 10.',
                $holidayMultiplier, self::MAX_MULTIPLIER,
            ));
        }
    }

    public static function fromConfig(): self
    {
        return new self((float) config('ads.holiday_budget_multiplier', 1.0));
    }

    public function budgetFor(Campaign $campaign): int
    {
        return (int) round($campaign->dailyBudgetCents * $this->holidayMultiplier);
    }
}
