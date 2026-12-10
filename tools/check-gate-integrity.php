<?php

declare(strict_types=1);

/**
 * Fails when a change weakens the gates instead of meeting them.
 *
 * The gates (`composer before-stopping`) are strict, so the cheapest way past one is to change it:
 * suppress the finding, loosen the config, or edit the tooling that enforces it. This flags a change
 * that:
 *
 * - adds a suppression in `src/` (`@phpstan-ignore`, `@codeCoverageIgnore`, `@infection-ignore`,
 *   `@mago-expect`, `@mago-ignore`, in any of their forms);
 * - adds one in `tests/`, `examples/` or `features/`, other than `@phpstan-ignore argument.type`,
 *   which tests use to pass an invalid argument to a guard on purpose;
 * - touches gate configuration: `phpstan*.neon*`, `phpunit*.xml*`, `infection*`, `mago.toml`,
 *   `behat.yml*`, `tools/`, `tests/Tooling/`, `.github/`, or the `scripts` of `composer.json`.
 *
 * Any of those can be right, so a maintainer approves one by labelling the pull request; CI then
 * passes `--approved`, and the findings are printed without failing. It also warns, without ever
 * failing, when a change deletes test files, test methods or Behat scenarios, which refactors do
 * legitimately but which deserve a second look.
 *
 * Usage, from the root of a git checkout that has both commits:
 *
 *     php tools/check-gate-integrity.php [--approved] <base> [<head>]
 *
 * It compares `<head>` (default `HEAD`) with its merge base with `<base>`, as a pull request diff
 * does, and reads the head only as git data. CI runs the base branch's copy of this script, so a
 * pull request cannot change the check that judges it.
 *
 * Exit codes: 0 pass (or approved), 1 the gates were weakened, 2 bad usage or git failed.
 */

const SUPPRESSION = '/@(?:phpstan-ignore[\w-]*|codeCoverageIgnore\w*|infection-ignore[\w-]*|mago-(?:expect|ignore)\b)/i';
const ALLOWED_IN_TESTS = '/@phpstan-ignore\s+argument\.type(?=\s*(?:$|\(|\*\/))/';
const CODE = '#^src/#';
const TEST_CODE = '#^(?:tests|examples|features)/#';
const GATE_CONFIG = '#^(?:phpstan[^/]*\.neon[^/]*|phpunit[^/]*\.xml[^/]*|infection[^/]*|mago\.toml|behat\.yml[^/]*|tools/|tests/Tooling/|\.github/)#';

final class GitFailed extends RuntimeException {}

/**
 * @param list<string> $arguments
 */
function git(array $arguments): string
{
    $process = \proc_open(['git', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (!\is_resource($process)) {
        throw new GitFailed('could not run git.');
    }

    $output = (string) \stream_get_contents($pipes[1]);
    $errors = \trim((string) \stream_get_contents($pipes[2]));
    \fclose($pipes[1]);
    \fclose($pipes[2]);

    if (\proc_close($process) !== 0) {
        throw new GitFailed('git ' . \implode(' ', $arguments) . " failed: {$errors}");
    }

    return $output;
}

/**
 * @return array{list<string>, list<string>} what weakens a gate, and what only deserves a look
 */
function inspect(string $base, string $head): array
{
    $failures = [];
    $warnings = [];

    foreach (\explode("\n", \trim(git(['diff', '--name-status', '--find-renames', "{$base}..{$head}"]))) as $line) {
        if ($line === '') {
            continue;
        }

        $fields = \explode("\t", $line);
        $status = $fields[0][0] ?? '';

        foreach (\array_slice($fields, 1) as $file) {
            if (\preg_match(GATE_CONFIG, $file)) {
                $failures[] = "gate configuration changed: {$file}";
            }
        }

        if ($status === 'D' && \preg_match(TEST_CODE, $fields[1] ?? '') && !\preg_match(GATE_CONFIG, $fields[1] ?? '')) {
            $warnings[] = "test file deleted: {$fields[1]}";
        }
    }

    $file = null;
    $deletedTests = [];

    foreach (\explode("\n", git(['diff', '--unified=0', '--no-color', '--no-ext-diff', "{$base}..{$head}"])) as $line) {
        if (\str_starts_with($line, '+++ ')) {
            $file = \str_starts_with($line, '+++ b/') ? \substr($line, 6) : null;
            continue;
        }

        if (\str_starts_with($line, '--- ') || $file === null) {
            continue;
        }

        if (\str_starts_with($line, '-') && \preg_match(TEST_CODE, $file)) {
            if (\preg_match('/#\[Test\]|function\s+test\w*\s*\(|^\s*-\s*Scenario( Outline)?:/', $line)) {
                $deletedTests[$file] = ($deletedTests[$file] ?? 0) + 1;
            }

            continue;
        }

        if (!\str_starts_with($line, '+')) {
            continue;
        }

        $added = \substr($line, 1);

        if (\preg_match(CODE, $file) && \preg_match(SUPPRESSION, $added)) {
            $failures[] = "suppression added in {$file}: " . \trim($added);
        }

        if (\preg_match(TEST_CODE, $file) && \preg_match(SUPPRESSION, (string) \preg_replace(ALLOWED_IN_TESTS, '', $added))) {
            $failures[] = "suppression added in {$file}: " . \trim($added);
        }
    }

    foreach ($deletedTests as $file => $count) {
        $warnings[] = "{$count} test(s) or scenario(s) removed from {$file}";
    }

    if (composerScripts($base) !== composerScripts($head)) {
        $failures[] = 'gate configuration changed: the scripts of composer.json';
    }

    return [$failures, $warnings];
}

function composerScripts(string $ref): mixed
{
    try {
        $composer = \json_decode(git(['show', "{$ref}:composer.json"]), true);
    } catch (GitFailed) {
        return null;
    }

    return \is_array($composer) ? $composer['scripts'] ?? null : null;
}

$arguments = \array_slice($argv, 1);
$approved = \in_array('--approved', $arguments, true);
$arguments = \array_values(\array_filter($arguments, static fn(string $argument): bool => $argument !== '--approved'));
$base = $arguments[0] ?? '';
$head = $arguments[1] ?? 'HEAD';

if ($base === '') {
    \fwrite(STDERR, "gate-integrity: usage: check-gate-integrity.php [--approved] <base> [<head>]\n");
    exit(2);
}

try {
    $mergeBase = \trim(git(['merge-base', $base, $head]));
    [$failures, $warnings] = inspect($mergeBase, $head);
} catch (GitFailed $exception) {
    \fwrite(STDERR, "gate-integrity: {$exception->getMessage()}\n");
    exit(2);
}

foreach ($warnings as $warning) {
    \fwrite(STDOUT, "gate-integrity: warning: {$warning}\n");
}

if ($failures === []) {
    \fwrite(STDOUT, "gate-integrity: no gate weakened.\n");
    exit(0);
}

$list = \implode("\n", \array_map(static fn(string $failure): string => "  {$failure}", $failures));

if ($approved) {
    \fwrite(STDOUT, "gate-integrity: a maintainer approved these gate changes:\n{$list}\n");
    exit(0);
}

\fwrite(STDERR, \implode("\n", [
    'gate-integrity: this change weakens or edits the gates:',
    $list,
    'Meet the gate rather than changing it: fix the code or the test instead of suppressing the finding.',
    'If the gate itself must change, explain why in the pull request; a maintainer approves it with the',
    'gate-change-approved label.',
    '',
]));
exit(1);
