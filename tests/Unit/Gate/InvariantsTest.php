<?php

namespace Tests\Unit\Gate;

use App\Gate\Invariants;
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

    public function test_floor_exactly_at_the_minimum_passes(): void
    {
        $this->assertSame('pass', Invariants::pricing($this->offers(5000, 5000))['status']);
    }

    public function test_floor_one_cent_below_the_minimum_fails(): void
    {
        $check = Invariants::pricing($this->offers(4999, 5000));

        $this->assertSame('fail', $check['status']);
        $this->assertSame(1, $check['violations']);
        $this->assertSame(4999, $check['examples'][0]['floor_cents']);
        $this->assertSame('USD', $check['examples'][0]['currency']);
    }

    public function test_floor_one_cent_above_the_minimum_passes(): void
    {
        $this->assertSame('pass', Invariants::pricing($this->offers(5001, 5000))['status']);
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
        $this->assertSame('pass', Invariants::ads($this->campaigns(1500, 1500))['status']);
        $this->assertSame('fail', Invariants::ads($this->campaigns(1501, 1500))['status']);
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
