<?php

namespace Tests\Unit\Gate;

use App\Gate\ReleaseGuard;
use PHPUnit\Framework\TestCase;

class ReleaseGuardTest extends TestCase
{
    private const SHA = '1111111111111111111111111111111111111111';

    private function report(array $override = []): array
    {
        return array_merge([
            'schema' => ReleaseGuard::SCHEMA,
            'verdict' => 'PASS',
            'dirty' => false,
            'head_sha' => self::SHA,
            'rules_version' => '1.0.0',
            'dataset' => ['id' => 'sample-catalog-v1', 'sha256' => 'abc'],
        ], $override);
    }

    public function test_the_validated_commit_is_released(): void
    {
        $this->assertTrue(ReleaseGuard::verify($this->report(), self::SHA, '1.0.0', 'abc')['allowed']);
    }

    public function test_a_commit_the_gate_did_not_validate_is_refused(): void
    {
        $result = ReleaseGuard::verify($this->report(), '2222222222222222222222222222222222222222', '1.0.0', 'abc');

        $this->assertFalse($result['allowed']);
        $this->assertStringContainsString('not 222222222222', $result['reason']);
    }

    public function test_a_missing_report_is_refused(): void
    {
        $this->assertFalse(ReleaseGuard::verify(null, self::SHA, '1.0.0', 'abc')['allowed']);
    }

    public function test_an_interrupted_run_is_refused(): void
    {
        $this->assertFalse(ReleaseGuard::verify($this->report(['verdict' => 'INCOMPLETE']), self::SHA, '1.0.0', 'abc')['allowed']);
        $this->assertFalse(ReleaseGuard::verify($this->report(['verdict' => 'ERROR']), self::SHA, '1.0.0', 'abc')['allowed']);
    }

    public function test_fail_and_review_verdicts_are_refused(): void
    {
        $this->assertFalse(ReleaseGuard::verify($this->report(['verdict' => 'FAIL']), self::SHA, '1.0.0', 'abc')['allowed']);
        $this->assertFalse(ReleaseGuard::verify($this->report(['verdict' => 'REVIEW']), self::SHA, '1.0.0', 'abc')['allowed']);
    }

    public function test_other_rules_or_dataset_are_refused(): void
    {
        $this->assertFalse(ReleaseGuard::verify($this->report(), self::SHA, '1.0.1', 'abc')['allowed']);
        $this->assertFalse(ReleaseGuard::verify($this->report(), self::SHA, '1.0.0', 'def')['allowed']);
    }

    public function test_a_report_on_uncommitted_changes_or_of_unknown_shape_is_refused(): void
    {
        $this->assertFalse(ReleaseGuard::verify($this->report(['dirty' => true]), self::SHA, '1.0.0', 'abc')['allowed']);
        $this->assertFalse(ReleaseGuard::verify($this->report(['dirty' => null]), self::SHA, '1.0.0', 'abc')['allowed']);
        $this->assertFalse(ReleaseGuard::verify(['verdict' => 'PASS'], self::SHA, '1.0.0', 'abc')['allowed']);
    }
}
