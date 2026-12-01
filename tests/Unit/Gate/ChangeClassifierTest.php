<?php

namespace Tests\Unit\Gate;

use App\Gate\ChangeClassifier;
use PHPUnit\Framework\TestCase;

class ChangeClassifierTest extends TestCase
{
    private function classifier(): ChangeClassifier
    {
        $config = require __DIR__.'/../../../config/gate.php';

        return new ChangeClassifier($config['sensitive_areas'], $config['protected_paths']);
    }

    public function test_lowering_a_threshold_is_a_protected_change(): void
    {
        $this->assertSame(['config/gate.php'], $this->classifier()->protectedChanges(['config/gate.php', 'README.md']));
    }

    public function test_pipelines_dataset_and_reference_tests_are_protected(): void
    {
        $files = ['.github/workflows/risk-gate.yml', 'bitbucket-pipelines.yml', 'gate/datasets/sample-catalog-v1.json', 'tests/Feature/Gate/GateEndToEndTest.php', '.claude/settings.json'];

        $this->assertSame($files, $this->classifier()->protectedChanges($files));
    }

    public function test_a_helper_is_on_no_list(): void
    {
        $this->assertSame([], $this->classifier()->protectedChanges(['app/Support/Percent.php']));
        $this->assertSame([], $this->classifier()->sensitiveAreas(['app/Support/Percent.php']));
    }

    public function test_pricing_config_adds_a_review_note_only(): void
    {
        $this->assertSame(['pricing'], $this->classifier()->sensitiveAreas(['config/pricing.php']));
        $this->assertSame([], $this->classifier()->protectedChanges(['config/pricing.php']));
    }

    public function test_a_prefix_without_slash_does_not_match_a_longer_name(): void
    {
        $this->assertSame([], $this->classifier()->protectedChanges(['config/gate.php.bak', 'gatekeeper/notes.md']));
    }
}
