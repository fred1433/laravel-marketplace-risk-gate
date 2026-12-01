<?php

/*
 * PreToolUse hook on Edit, Write, MultiEdit and NotebookEdit calls. Refuses one
 * that targets a file defining the gate itself (rules, dataset, reference
 * tests, pipelines). Same list as config/gate.php.
 *
 * Paths are normalized first ("app/../config/gate.php", relative paths,
 * symlinked folders). A file rewritten by a Bash command does not go through
 * this hook: CI checks the same list independently and answers REVIEW.
 */

$input = json_decode((string) stream_get_contents(STDIN), true) ?: [];
$path = (string) ($input['tool_input']['file_path'] ?? $input['tool_input']['notebook_path'] ?? '');
$cwd = (string) ($input['cwd'] ?? getcwd());
$root = normalize((string) (getenv('CLAUDE_PROJECT_DIR') ?: $cwd));

if ($path === '') {
    exit(0);
}

$path = normalize(str_starts_with($path, '/') ? $path : $cwd.'/'.$path);
if (! str_starts_with($path, $root.'/')) {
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

/**
 * Resolves "." and "..", then symlinks on the longest part of the path that
 * exists (the file itself may not exist yet for a Write call).
 */
function normalize(string $path): string
{
    $parts = [];
    foreach (explode('/', $path) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            array_pop($parts);

            continue;
        }
        $parts[] = $part;
    }

    $rest = [];
    while ($parts !== []) {
        $real = realpath('/'.implode('/', $parts));
        if ($real !== false) {
            return rtrim($real, '/').($rest === [] ? '' : '/'.implode('/', array_reverse($rest)));
        }
        $rest[] = array_pop($parts);
    }

    return '/'.implode('/', array_reverse($rest));
}
