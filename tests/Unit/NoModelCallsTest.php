<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * The gate is code, not a model's opinion: nothing in it calls a language model.
 */
class NoModelCallsTest extends TestCase
{
    private const PATTERNS = [
        'api.anthropic.com', 'api.openai.com', 'generativelanguage.googleapis.com',
        'openai-php', 'anthropic-ai', 'prism-php', 'echolabs', 'OpenAI::', 'Anthropic\\',
    ];

    public function test_no_model_api_in_the_application_tests_or_pipelines(): void
    {
        $root = dirname(__DIR__, 2);
        $hits = [];
        foreach (['app', 'config', 'routes', 'tests', 'gate', '.github', '.claude', 'bitbucket-pipelines.yml', 'composer.json', 'composer.lock'] as $entry) {
            $path = $root.'/'.$entry;
            $files = is_dir($path)
                ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS))
                : [new \SplFileInfo($path)];
            foreach ($files as $file) {
                if (! $file->isFile() || $file->getPathname() === __FILE__) {
                    continue;
                }
                $content = file_get_contents($file->getPathname());
                foreach (self::PATTERNS as $pattern) {
                    if (stripos($content, $pattern) !== false) {
                        $hits[] = substr($file->getPathname(), strlen($root) + 1)." contains {$pattern}";
                    }
                }
            }
        }

        $this->assertSame([], $hits);
    }
}
