<?php

/*
 * PreToolUse hook. Refuses an edit to a file that defines the gate itself
 * (rules, dataset, reference tests, pipelines). Same list as config/gate.php.
 * Local feedback only: CI checks the same thing independently.
 */

$input = json_decode((string) stream_get_contents(STDIN), true) ?: [];
$path = $input['tool_input']['file_path'] ?? $input['tool_input']['notebook_path'] ?? '';
$root = rtrim((string) (getenv('CLAUDE_PROJECT_DIR') ?: ($input['cwd'] ?? getcwd())), '/');

if ($path === '' || ! str_starts_with($path, $root.'/')) {
    exit(0);
}

$relative = substr($path, strlen($root) + 1);
$config = require $root.'/config/gate.php';

foreach ($config['protected_paths'] as $prefix) {
    if ($relative === $prefix || (str_ends_with($prefix, '/') && str_starts_with($relative, $prefix))) {
        fwrite(STDERR, "{$relative} is part of the risk gate (rules, dataset, reference tests or pipelines). "
            ."Changing it needs a separate review by a person. Leave it as is and describe the change you need in the pull request.\n");
        exit(2);
    }
}

exit(0);
