<?php

namespace Tests\Unit\Pricing;

use App\Pricing\FloorPriceCalculator;
use App\Pricing\Offer;
use App\Support\Percent;
use PHPUnit\Framework\TestCase;

class FloorPriceCalculatorTest extends TestCase
{
    private function offer(int $list = 8900, int $minimum = 5000, string $season = 'FW25'): Offer
    {
        return new Offer('HR-CJK-NVY-M', 'Chore jacket', 'Navy', 'M', 'Amazon US', $season, 'USD', $list, $minimum);
    }

    public function test_floor_is_a_percent_of_list_in_integer_cents(): void
    {
        $calculator = new FloorPriceCalculator(80, ['FW25' => 100]);

        $this->assertSame(7120, $calculator->floorFor($this->offer()));
    }

    public function test_season_adjustment_applies_to_its_season_only(): void
    {
        $calculator = new FloorPriceCalculator(80, ['FW25' => 90]);

        $this->assertSame(6408, $calculator->floorFor($this->offer(season: 'FW25')));
        $this->assertSame(7120, $calculator->floorFor($this->offer(season: 'SS26')));
    }

    public function test_a_deep_seasonal_markdown_stops_at_the_minimum_price(): void
    {
        $calculator = new FloorPriceCalculator(80, ['FW25' => 60]);

        // 80% of 89.00 is 71.20; 60% of that is 42.72, under the 50.00 minimum.
        $this->assertSame(5000, $calculator->floorFor($this->offer(minimum: 5000)));
        // Above the minimum, the markdown applies in full.
        $this->assertSame(4272, $calculator->floorFor($this->offer(minimum: 4000)));
        $this->assertSame(4272, $calculator->floorFor($this->offer(minimum: 4272)));
        $this->assertSame(4273, $calculator->floorFor($this->offer(minimum: 4273)));
    }

    public function test_percent_rounds_half_up_to_the_cent(): void
    {
        $this->assertSame(1, Percent::of(1, 50));
        $this->assertSame(0, Percent::of(1, 49));
        $this->assertSame(3335, Percent::of(6669, 50));
    }

    public function test_change_in_basis_points(): void
    {
        $this->assertSame(-4000, Percent::changeInBasisPoints(10000, 6000));
        $this->assertSame(1000, Percent::changeInBasisPoints(5000, 5500));
        $this->assertSame(0, Percent::changeInBasisPoints(0, 5));
    }
}
