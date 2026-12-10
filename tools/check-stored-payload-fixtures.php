<?php

declare(strict_types=1);

/**
 * Fails when a change edits, renames or deletes a stored payload fixture.
 *
 * `tests/Contract/StoredPayloads/Fixtures` holds messages exactly as an event store holds them
 * today. They only help if they never change: a pull request that renames a payload key and
 * rewrites the fixture to match would pass every test while orphaning every stored event. So
 * fixtures may be added, never modified, renamed or deleted.
 *
 * Usage, from the root of a git checkout that has both commits:
 *
 *     php tools/check-stored-payload-fixtures.php <base> [<head>]
 *
 * It compares `<head>` (default `HEAD`) with its merge base with `<base>`, as a pull request
 * diff does. CI runs the base branch's copy of this script, so a pull request cannot change the
 * check that judges it. The tests in `tests/Tooling` run it against throwaway repositories.
 *
 * It needs nothing but PHP and git, so it can run without installing the head's dependencies.
 *
 * Exit codes: 0 pass, 1 a fixture was changed, 2 bad usage or git failed.
 */

const FIXTURES = 'tests/Contract/StoredPayloads/Fixtures/';

$base = $argv[1] ?? null;
$head = $argv[2] ?? 'HEAD';

if (!\is_string($base) || $base === '') {
    \fwrite(STDERR, "stored-payload-fixtures: usage: check-stored-payload-fixtures.php <base> [<head>]\n");
    exit(2);
}

$process = \proc_open(
    ['git', 'diff', '--name-status', '--find-renames', '--diff-filter=MDRT', "{$base}...{$head}", '--', FIXTURES],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
);

if (!\is_resource($process)) {
    \fwrite(STDERR, "stored-payload-fixtures: could not run git.\n");
    exit(2);
}

$changes = \trim((string) \stream_get_contents($pipes[1]));
$errors = \trim((string) \stream_get_contents($pipes[2]));
\fclose($pipes[1]);
\fclose($pipes[2]);

if (\proc_close($process) !== 0) {
    \fwrite(STDERR, "stored-payload-fixtures: git diff {$base}...{$head} failed: {$errors}\n");
    exit(2);
}

if ($changes !== '') {
    $verbs = ['M' => 'modified', 'D' => 'deleted', 'R' => 'renamed', 'T' => 'changed type'];
    $lines = [];

    foreach (\explode("\n", $changes) as $line) {
        $fields = \explode("\t", $line);
        $verb = $verbs[$fields[0][0] ?? ''] ?? $fields[0];
        $lines[] = "  {$verb}: " . \implode(' -> ', \array_slice($fields, 1));
    }

    \fwrite(STDERR, \implode("\n", [
        'stored-payload-fixtures: stored payload fixtures may only be added. This change edits existing ones:',
        ...$lines,
        'A fixture is a message an event store already holds. If the code no longer reads it, the change breaks',
        'stored data: restore the fixture and add a new event, or a new payload key with a default, instead.',
        '',
    ]));
    exit(1);
}

\fwrite(STDOUT, "stored-payload-fixtures: no existing fixture changed.\n");
