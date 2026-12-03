<?php

namespace Tests\Unit\Ads;

use App\Ads\Campaign;
use App\Ads\DailyBudgetCalculator;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DailyBudgetCalculatorTest extends TestCase
{
    private function campaign(int $budget = 10000): Campaign
    {
        return new Campaign('CMP-T', 'Test', 'Amazon US', 'USD', $budget, 15000);
    }

    public function test_a_10_percent_push_is_written_1_10(): void
    {
        $this->assertSame(11000, (new DailyBudgetCalculator(1.10))->budgetFor($this->campaign()));
    }

    public function test_a_seasonal_cut_below_1_is_allowed(): void
    {
        $this->assertSame(8000, (new DailyBudgetCalculator(0.8))->budgetFor($this->campaign()));
        $this->assertSame(10000, (new DailyBudgetCalculator(1))->budgetFor($this->campaign()));
    }

    public static function percentsTypedAsMultipliers(): array
    {
        return ['10 for 10%' => [10.0], '110 for +10%' => [110.0], 'just above 2' => [2.01], 'zero' => [0.0], 'negative' => [-1.1]];
    }

    #[DataProvider('percentsTypedAsMultipliers')]
    public function test_a_value_outside_the_range_is_refused(float $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        new DailyBudgetCalculator($value);
    }
}
