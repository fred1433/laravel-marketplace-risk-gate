<?php

/*
 * Stop hook. Before Claude Code ends its turn with changes in the tree, run the
 * same gate as CI. A red gate sends its summary back to Claude (exit 2) so it
 * keeps working. Local feedback only: a hook can be turned off, the pipeline
 * is the real check.
 */

$input = json_decode((string) stream_get_contents(STDIN), true) ?: [];
if (($input['stop_hook_active'] ?? false) === true) {
    exit(0); // Already continuing because of this hook: do not loop.
}

$root = rtrim((string) (getenv('CLAUDE_PROJECT_DIR') ?: ($input['cwd'] ?? getcwd())), '/');
chdir($root);

$base = trim((string) shell_exec('git rev-parse --verify --quiet origin/main 2>/dev/null'))
    ?: trim((string) shell_exec('git rev-parse --verify --quiet main 2>/dev/null'));
if ($base === '') {
    exit(0);
}

$changes = trim((string) shell_exec('git status --porcelain 2>/dev/null')).trim((string) shell_exec('git diff --name-only '.escapeshellarg($base).' 2>/dev/null'));
if ($changes === '') {
    exit(0);
}

exec('php artisan gate:check --base='.escapeshellarg($base).' --out=storage/gate/local-report.json 2>&1', $lines, $code);

if ($code !== 0) {
    fwrite(STDERR, "The risk gate is red on your changes. Fix the cause, do not edit the gate:\n".implode("\n", $lines)."\n");
    exit(2);
}

exit(0);
