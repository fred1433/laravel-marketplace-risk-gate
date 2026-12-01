<?php

namespace Tests\Unit\Gate;

use RiskGate\Invariants;
use RiskGate\Limits;
use PHPUnit\Framework\TestCase;

class InvariantsTest extends TestCase
{
    private function offers(int $floor, int $minimum): array
    {
        return ['HR-TEST-M' => [
            'style' => 'Test', 'color' => 'Navy', 'size' => 'M', 'marketplace' => 'Amazon US', 'season' => 'FW25',
            'currency' => 'USD', 'list_price_cents' => 10000, 'minimum_price_cents' => $minimum, 'floor_cents' => $floor,
        ]];
    }

    private function limits(int $minimum = 5000, int $cap = 1500, array $seasons = ['FW25' => 1]): Limits
    {
        return new Limits(['HR-TEST-M' => $minimum], ['CMP-T' => $cap], $seasons);
    }

    public function test_floor_exactly_at_the_minimum_passes(): void
    {
        $this->assertSame('pass', Invariants::pricing($this->offers(5000, 5000), $this->limits(5000))['status']);
    }

    public function test_floor_one_cent_below_the_minimum_fails(): void
    {
        $check = Invariants::pricing($this->offers(4999, 5000), $this->limits(5000));

        $this->assertSame('fail', $check['status']);
        $this->assertSame(1, $check['violations']);
        $this->assertSame(4999, $check['examples'][0]['floor_cents']);
        $this->assertSame('USD', $check['examples'][0]['currency']);
    }

    public function test_floor_one_cent_above_the_minimum_passes(): void
    {
        $this->assertSame('pass', Invariants::pricing($this->offers(5001, 5000), $this->limits(5000))['status']);
    }

    public function test_the_minimum_comes_from_the_limits_not_from_the_proposed_output(): void
    {
        // The proposed code lowers its own minimum to 4000: the base dataset says 5000.
        $check = Invariants::pricing($this->offers(4500, 4000), $this->limits(5000));

        $this->assertSame('fail', $check['status']);
        $this->assertSame(5000, $check['examples'][0]['minimum_price_cents']);
        $this->assertSame(4000, $check['examples'][0]['reported_minimum_cents']);
    }

    public function test_the_lowest_floor_of_the_calendar_is_the_one_checked(): void
    {
        $offers = $this->offers(6000, 5000);
        $offers['HR-TEST-M'] += ['lowest_floor_cents' => 4272, 'lowest_floor_on' => '2026-12-26'];
        $check = Invariants::pricing($offers, $this->limits(5000));

        $this->assertSame('fail', $check['status']);
        $this->assertSame('2026-12-26', $check['examples'][0]['floor_on']);
    }

    public function test_an_offer_missing_from_the_dry_run_fails(): void
    {
        $check = Invariants::pricing([], $this->limits(5000));

        $this->assertSame('fail', $check['status']);
        $this->assertSame('missing from the dry run', $check['examples'][0]['problem']);
    }

    private function campaigns(int $budget, int $cap): array
    {
        return ['CMP-T' => [
            'name' => 'Test', 'marketplace' => 'Amazon US', 'currency' => 'USD',
            'usual_daily_budget_cents' => 1000, 'daily_cap_cents' => $cap, 'daily_budget_cents' => $budget,
        ]];
    }

    public function test_budget_at_the_cap_passes_and_one_cent_over_fails(): void
    {
        $this->assertSame('pass', Invariants::ads($this->campaigns(1500, 1500), $this->limits(cap: 1500))['status']);
        $this->assertSame('fail', Invariants::ads($this->campaigns(1501, 1500), $this->limits(cap: 1500))['status']);
    }

    public function test_the_cap_comes_from_the_limits_not_from_the_proposed_output(): void
    {
        // The proposed code multiplies its own cap by 10: the base dataset says 1500.
        $check = Invariants::ads($this->campaigns(10000, 15000), $this->limits(cap: 1500));

        $this->assertSame('fail', $check['status']);
        $this->assertSame(1500, $check['examples'][0]['daily_cap_cents']);
        $this->assertSame(15000, $check['examples'][0]['reported_cap_cents']);
    }

    public function test_a_season_setting_with_no_offer_in_the_dataset_fails(): void
    {
        // season => first moment the settings name it
        $settings = ['pricing.season_floor_percent' => ['FW25' => '2026-12-01 00:00', 'FW27' => '2026-12-26 00:00']];

        $check = Invariants::coverage($settings, $this->limits(seasons: ['FW25' => 20]));

        $this->assertSame('fail', $check['status']);
        $this->assertSame('FW27', $check['examples'][0]['key']);
        $this->assertSame('2026-12-26 00:00', $check['examples'][0]['first_seen']);
        $this->assertSame('pass', Invariants::coverage(['pricing.season_floor_percent' => ['FW25' => '2026-12-01 00:00']], $this->limits(seasons: ['FW25' => 20]))['status']);
    }

    private function scenario(array $plans, array $expected, array $extra = []): array
    {
        $ops = [];
        foreach ($plans as $key => $n) {
            $ops[$key] = ['sku' => 'S', 'quantity' => 1, 'status' => 'sent', 'accepted_plans' => $n];
        }

        return ['x' => array_merge(['expected_operations' => $expected, 'operations' => $ops, 'plans_without_operation' => 0], $extra)];
    }

    public function test_two_accepted_plans_for_one_operation_fail(): void
    {
        $check = Invariants::inbound($this->scenario(['need-3' => 2], ['need-3']));

        $this->assertSame('fail', $check['status']);
        $this->assertStringContainsString('2 plans accepted for need-3', $check['examples'][0]['problems'][0]);
    }

    public function test_two_distinct_operations_each_with_one_plan_pass(): void
    {
        $this->assertSame('pass', Invariants::inbound($this->scenario(['need-1' => 1, 'need-2' => 1], ['need-1', 'need-2']))['status']);
    }

    public function test_a_missing_plan_fails_too(): void
    {
        $this->assertSame('fail', Invariants::inbound($this->scenario(['need-1' => 1, 'need-2' => 0], ['need-1', 'need-2']))['status']);
    }

    public function test_a_lost_answer_must_leave_the_operation_in_needs_verification(): void
    {
        $sent = $this->scenario(['need-3' => 1], ['need-3'], ['status_after_submit' => 'sent']);
        $held = $this->scenario(['need-3' => 1], ['need-3'], ['status_after_submit' => 'needs_verification']);

        $this->assertSame('fail', Invariants::inbound($sent)['status']);
        $this->assertSame('pass', Invariants::inbound($held)['status']);
    }
}
