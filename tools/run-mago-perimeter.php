<?php

declare(strict_types=1);

/**
 * Wrapper around `mago guard --perimeter`.
 *
 * `composer test:guard` calls this rather than mago directly, because a passing
 * exit code from mago is necessary but not sufficient: the perimeter is only
 * meaningful if it was actually *evaluated*. An unverified perimeter is not a
 * passing one.
 *
 * Three things are checked beyond mago's own verdict:
 *
 *  1. Every namespace in `guard.perimeter.layering` has at least one
 *     `[[guard.perimeter.rules]]` entry. This is a real, reproducible mistake:
 *     add a namespace to `layering` and forget the rule, and mago reports every
 *     dependency in it as "No matching architectural rule found" — a wall of
 *     errors that is tempting to silence by excluding the directory, which
 *     removes the check instead of satisfying it.
 *
 *  2. A clean run really said so. If mago exits 0 we require its success marker
 *     in the output, so a future version that changes exit-code semantics fails
 *     loudly here rather than silently reporting green.
 *
 *  3. A tripwire on "skip" in mago's output. Nothing in the current version
 *     emits it for the perimeter, so this cannot be asserted positively today —
 *     it exists so that if a future version starts skipping checks (unresolvable
 *     symbols, unparseable files), the gate notices instead of passing.
 *
 * Exit codes: 0 pass, 1 perimeter violation or wrapper check failed.
 */

const REPO_ROOT = __DIR__ . '/../';

const SUCCESS_MARKER = 'No issues found';

/**
 * Extract the perimeter namespaces and the namespaces that have rules.
 *
 * Deliberately not a general TOML parser — it reads the two specific constructs
 * this repo's `mago.toml` uses, and fails loudly if it cannot find them rather
 * than quietly reporting "all consistent" against nothing.
 *
 * @return array{layering: list<string>, ruled: list<string>}
 */
function parse_perimeter_config(string $toml): array
{
    if (\preg_match('/^layering\s*=\s*\[(.*?)^\]/ms', $toml, $block) !== 1) {
        \fwrite(STDERR, "guard-wrapper: could not find `layering = [...]` in mago.toml.\n");
        exit(1);
    }

    \preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $block[1], $layeringMatches);
    \preg_match_all('/^namespace\s*=\s*"((?:[^"\\\\]|\\\\.)*)"/m', $toml, $ruleMatches);

    $unescape = static fn(string $value): string => \stripslashes($value);

    return [
        'layering' => \array_map($unescape, $layeringMatches[1]),
        'ruled' => \array_map($unescape, $ruleMatches[1]),
    ];
}

$tomlPath = REPO_ROOT . 'mago.toml';
$toml = \file_get_contents($tomlPath);

if ($toml === false) {
    \fwrite(STDERR, "guard-wrapper: could not read {$tomlPath}.\n");
    exit(1);
}

['layering' => $layering, 'ruled' => $ruled] = parse_perimeter_config($toml);

if ($layering === []) {
    \fwrite(STDERR, "guard-wrapper: `layering` is empty — the perimeter would check nothing.\n");
    exit(1);
}

$unruled = \array_values(\array_diff($layering, $ruled));

if ($unruled !== []) {
    \fwrite(
        STDERR,
        'guard-wrapper: these namespaces are in `layering` but have no '
        . '[[guard.perimeter.rules]] entry, so every dependency in them will be '
        . "reported as unmatched:\n  - "
        . \implode("\n  - ", $unruled)
        . "\n",
    );
    exit(1);
}

// escapeshellarg, not escapeshellcmd: the latter leaves spaces unquoted, so a
// checkout under a path containing one would split the command.
$command = \escapeshellarg(REPO_ROOT . 'vendor/bin/mago') . ' guard --perimeter';
$output = [];
$exitCode = 0;
\exec($command . ' 2>&1', $output, $exitCode);

$rendered = \implode("\n", $output);
echo $rendered, "\n";

if (\stripos($rendered, 'skip') !== false) {
    \fwrite(
        STDERR,
        'guard-wrapper: mago reported skipped work. An unverified perimeter is '
        . "not a passing one — investigate before trusting this run.\n",
    );
    exit(1);
}

if ($exitCode !== 0) {
    exit(1);
}

if (!\str_contains($rendered, SUCCESS_MARKER)) {
    \fwrite(
        STDERR,
        "guard-wrapper: mago exited 0 but did not report '"
        . SUCCESS_MARKER
        . "'. "
        . 'Its output format may have changed; the gate is not trustworthy until '
        . "this wrapper is updated.\n",
    );
    exit(1);
}

echo 'guard-wrapper: perimeter evaluated across ' . \count($layering) . " namespaces, all ruled.\n";
exit(0);
