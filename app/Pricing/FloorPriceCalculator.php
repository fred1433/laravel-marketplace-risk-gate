<?php

namespace App\Pricing;

use App\Support\Percent;

/**
 * Computes the floor price handed to the repricing software for one offer.
 * The repricer never goes below this floor.
 */
final class FloorPriceCalculator
{
    /**
     * @param  array<string, int>  $seasonFloorPercent
     */
    public function __construct(
        private readonly int $floorPercentOfList,
        private readonly array $seasonFloorPercent = [],
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (int) config('pricing.floor_percent_of_list'),
            array_map('intval', (array) config('pricing.season_floor_percent', [])),
        );
    }

    public function floorFor(Offer $offer): int
    {
        $floor = Percent::of($offer->listPriceCents, $this->floorPercentOfList);
        $seasonPercent = $this->seasonFloorPercent[$offer->season] ?? 100;

        // A seasonal markdown can go deep, never under the offer's minimum price.
        return max(Percent::of($floor, $seasonPercent), $offer->minimumPriceCents);
    }
}
