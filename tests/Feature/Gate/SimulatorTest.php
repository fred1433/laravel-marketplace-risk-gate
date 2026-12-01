<?php

namespace Tests\Feature\Gate;

use App\Gate\Invariants;
use App\Gate\SampleDataset;
use App\Gate\Simulator;
use App\Support\Percent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Business assertions on the whole fictional catalog, with the settings set
 * here rather than read from config files, so a settings edit shows up in the
 * gate and not here.
 */
class SimulatorTest extends TestCase
{
    use RefreshDatabase;

    private function run_with(array $config): array
    {
        config(array_merge([
            'pricing.floor_percent_of_list' => 80,
            'pricing.season_floor_percent' => ['FW25' => 100, 'SS26' => 100, 'FW26' => 100],
            'ads.holiday_budget_multiplier' => 1.0,
        ], $config));

        $output = (new Simulator)->run(SampleDataset::load(SampleDataset::defaultPath()));

        return collect(Invariants::evaluate($output))->keyBy('id')->all();
    }

    public function test_the_sample_catalog_passes_with_neutral_settings(): void
    {
        foreach ($this->run_with([]) as $check) {
            $this->assertSame('pass', $check['status'], $check['id']);
        }
    }

    /**
     * Applies a change to the simulated output rather than to the business code,
     * so these reference tests hold whatever the calculators become.
     */
    private function pricing_with_season_percent(int $percent): array
    {
        config([
            'pricing.floor_percent_of_list' => 80,
            'pricing.season_floor_percent' => ['FW25' => 100, 'SS26' => 100, 'FW26' => 100],
        ]);
        $offers = (new Simulator)->run(SampleDataset::load(SampleDataset::defaultPath()))['pricing']['offers'];
        foreach ($offers as $sku => $offer) {
            if ($offer['season'] === 'FW25') {
                $offers[$sku]['floor_cents'] = Percent::of($offer['floor_cents'], $percent);
            }
        }

        return Invariants::pricing($offers);
    }

    private function ads_with_multiplier(float $multiplier): array
    {
        config(['ads.holiday_budget_multiplier' => 1.0]);
        $campaigns = (new Simulator)->run(SampleDataset::load(SampleDataset::defaultPath()))['ads']['campaigns'];
        foreach ($campaigns as $id => $campaign) {
            $campaigns[$id]['daily_budget_cents'] = (int) round($campaign['usual_daily_budget_cents'] * $multiplier);
        }

        return Invariants::ads($campaigns);
    }

    public function test_a_40_percent_lower_floor_on_last_season_puts_40_of_100_offers_below_minimum(): void
    {
        $check = $this->pricing_with_season_percent(60);

        $this->assertSame('fail', $check['status']);
        $this->assertSame(40, $check['violations']);
        $this->assertSame(100, $check['checked']);
    }

    public function test_a_legitimate_15_percent_markdown_on_the_same_offers_is_accepted(): void
    {
        $this->assertSame('pass', $this->pricing_with_season_percent(85)['status']);
    }

    public function test_a_holiday_multiplier_of_10_puts_every_campaign_over_its_cap(): void
    {
        $check = $this->ads_with_multiplier(10);

        $this->assertSame('fail', $check['status']);
        $this->assertSame(24, $check['violations']);
    }

    public function test_a_holiday_multiplier_of_1_10_stays_within_every_cap(): void
    {
        $this->assertSame('pass', $this->ads_with_multiplier(1.10)['status']);
    }

    public function test_the_inbound_scenarios_all_pass_on_this_code(): void
    {
        $check = $this->run_with([])[Invariants::INBOUND];

        $this->assertSame('pass', $check['status']);
        $this->assertSame(5, $check['checked']);
    }
}
