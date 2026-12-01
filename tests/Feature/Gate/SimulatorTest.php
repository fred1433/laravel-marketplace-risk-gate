<?php

namespace Tests\Feature\Gate;

use RiskGate\Invariants;
use RiskGate\Limits;
use RiskGate\SampleDataset;
use RiskGate\Simulator;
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

        $output = (new Simulator)->run(SampleDataset::defaultPath(), '2026-12-01', 3);

        return collect(Invariants::evaluate($output, $this->limits()))->keyBy('id')->all();
    }

    private function limits(): Limits
    {
        return Limits::fromDatasetFile(SampleDataset::defaultPath());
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
        $offers = (new Simulator)->run(SampleDataset::defaultPath(), '2026-12-01', 1)['pricing']['offers'];
        foreach ($offers as $sku => $offer) {
            if ($offer['season'] === 'FW25') {
                $offers[$sku]['floor_cents'] = $offers[$sku]['lowest_floor_cents'] = Percent::of($offer['floor_cents'], $percent);
            }
        }

        return Invariants::pricing($offers, $this->limits());
    }

    private function ads_with_multiplier(float $multiplier): array
    {
        config(['ads.holiday_budget_multiplier' => 1.0]);
        $campaigns = (new Simulator)->run(SampleDataset::defaultPath(), '2026-12-01', 1)['ads']['campaigns'];
        foreach ($campaigns as $id => $campaign) {
            $campaigns[$id]['daily_budget_cents'] = $campaigns[$id]['highest_daily_budget_cents'] = (int) round($campaign['usual_daily_budget_cents'] * $multiplier);
        }

        return Invariants::ads($campaigns, $this->limits());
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

    public function test_every_season_in_the_settings_has_offers_in_the_dataset(): void
    {
        $check = $this->run_with([])[Invariants::COVERAGE];

        $this->assertSame('pass', $check['status']);
        $this->assertSame(3, $check['checked']);
    }

    public function test_a_settings_change_that_starts_on_a_later_day_shows_in_the_calendar(): void
    {
        config(['pricing.season_floor_percent' => ['FW25' => 100, 'SS26' => 100, 'FW26' => 100]]);
        $simulator = new Simulator;

        // Same calendar as the gate: the floor schedule records the day a value changes.
        $output = $simulator->run(SampleDataset::defaultPath(), '2026-12-20', 10);
        $offer = $output['pricing']['offers']['HR-CJK-NVY-L'];

        $this->assertSame([['from' => '2026-12-20 00:00', 'cents' => 7120]], $offer['floor_schedule']);
        $this->assertSame(['from' => '2026-12-20', 'days' => 10, 'times' => ['00:00', '06:00', '12:00', '18:00'], 'timezone' => 'America/New_York'], $output['calendar']);
    }
}
