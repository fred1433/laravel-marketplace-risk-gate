<?php

namespace Tests\Unit\Gate;

use RiskGate\ReleaseGuard;
use PHPUnit\Framework\TestCase;

class ReleaseGuardTest extends TestCase
{
    private const SHA = '1111111111111111111111111111111111111111';

    private const BASE = '3333333333333333333333333333333333333333';

    private function report(array $override = []): array
    {
        return array_merge([
            'schema' => ReleaseGuard::SCHEMA,
            'verdict' => 'PASS',
            'dirty' => false,
            'head_sha' => self::SHA,
            'base_sha' => self::BASE,
            'judge' => ['sha' => self::BASE],
            'rules_version' => '1.0.0',
            'dataset' => ['id' => 'sample-catalog-v1', 'sha256' => 'abc'],
        ], $override);
    }

    public function test_the_validated_commit_is_released(): void
    {
        $this->assertTrue(ReleaseGuard::verify($this->report(), self::SHA, self::BASE, '1.0.0', 'abc')['allowed']);
    }

    public function test_a_commit_the_gate_did_not_validate_is_refused(): void
    {
        $result = ReleaseGuard::verify($this->report(), '2222222222222222222222222222222222222222', self::BASE, '1.0.0', 'abc');

        $this->assertFalse($result['allowed']);
        $this->assertStringContainsString('not 222222222222', $result['reason']);
    }

    public function test_a_missing_report_is_refused(): void
    {
        $this->assertFalse(ReleaseGuard::verify(null, self::SHA, self::BASE, '1.0.0', 'abc')['allowed']);
    }

    public function test_an_interrupted_run_is_refused(): void
    {
        $this->assertFalse(ReleaseGuard::verify($this->report(['verdict' => 'INCOMPLETE']), self::SHA, self::BASE, '1.0.0', 'abc')['allowed']);
        $this->assertFalse(ReleaseGuard::verify($this->report(['verdict' => 'ERROR']), self::SHA, self::BASE, '1.0.0', 'abc')['allowed']);
    }

    public function test_fail_and_review_verdicts_are_refused(): void
    {
        $this->assertFalse(ReleaseGuard::verify($this->report(['verdict' => 'FAIL']), self::SHA, self::BASE, '1.0.0', 'abc')['allowed']);
        $this->assertFalse(ReleaseGuard::verify($this->report(['verdict' => 'REVIEW']), self::SHA, self::BASE, '1.0.0', 'abc')['allowed']);
    }

    public function test_other_rules_or_dataset_are_refused(): void
    {
        $this->assertFalse(ReleaseGuard::verify($this->report(), self::SHA, self::BASE, '1.0.1', 'abc')['allowed']);
        $this->assertFalse(ReleaseGuard::verify($this->report(), self::SHA, self::BASE, '1.0.0', 'def')['allowed']);
    }

    public function test_a_report_on_uncommitted_changes_or_of_unknown_shape_is_refused(): void
    {
        $this->assertFalse(ReleaseGuard::verify($this->report(['dirty' => true]), self::SHA, self::BASE, '1.0.0', 'abc')['allowed']);
        $this->assertFalse(ReleaseGuard::verify($this->report(['dirty' => null]), self::SHA, self::BASE, '1.0.0', 'abc')['allowed']);
        $this->assertFalse(ReleaseGuard::verify(['verdict' => 'PASS'], self::SHA, self::BASE, '1.0.0', 'abc')['allowed']);
    }

    public function test_a_report_against_another_base_is_refused(): void
    {
        // GATE_BASE=HEAD: the report compares the commit with itself.
        $result = ReleaseGuard::verify($this->report(['base_sha' => self::SHA, 'judge' => ['sha' => self::SHA]]), self::SHA, self::BASE, '1.0.0', 'abc');

        $this->assertFalse($result['allowed']);
        $this->assertStringContainsString('expected base is 333333333333', $result['reason']);
    }

    public function test_a_report_not_made_by_the_base_gate_code_is_refused(): void
    {
        $result = ReleaseGuard::verify($this->report(['judge' => ['sha' => self::SHA]]), self::SHA, self::BASE, '1.0.0', 'abc');

        $this->assertFalse($result['allowed']);
        $this->assertStringContainsString('base commit\'s own gate code', $result['reason']);
    }
}
