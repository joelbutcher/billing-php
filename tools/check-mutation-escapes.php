<?php

declare(strict_types=1);

/**
 * Fails the mutation gate when any mutant escaped or went uncovered.
 *
 * `composer test:mutation` runs this after Infection. Infection's own
 * `--min-msi=100 --min-covered-msi=100` is necessary but not sufficient: it
 * compares a rounded score, so 4085 killed out of 4087 (99.95%) prints as
 * "99%" and still exits 0. The counts are exact, so this reads them from the
 * summary log Infection writes (`logs.summaryJson` in `infection.json5`) and
 * refuses anything above zero.
 *
 * The log is deleted before each run, so a missing or unreadable log means
 * Infection did not finish, and that fails too. A run that generated no
 * mutants fails as well: a gate that tested nothing has not passed.
 *
 * Pass a path as the first argument to read another summary log; the tests in
 * `tests/Tooling` do this.
 *
 * Exit codes: 0 pass, 1 escaped or uncovered mutants, or no usable log.
 */

$summaryLog = $argv[1] ?? __DIR__ . '/../build/infection-summary.json';

$fail = static function (string $message): never {
    \fwrite(STDERR, "mutation-gate: {$message}\n");
    exit(1);
};

$raw = @\file_get_contents($summaryLog);

if ($raw === false) {
    $fail("no summary log at {$summaryLog}, so Infection did not finish.");
}

try {
    $summary = \json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    $fail("the summary log is not valid JSON: {$exception->getMessage()}");
}

$stats = \is_array($summary) ? $summary['stats'] ?? null : null;

$count = static function (string $key) use ($stats, $fail): int {
    $value = \is_array($stats) ? $stats[$key] ?? null : null;

    if (!\is_int($value)) {
        $fail("the summary log has no integer `stats.{$key}`.");
    }

    return $value;
};

$total = $count('totalMutantsCount');
$escaped = $count('escapedCount');
$uncovered = $count('notCoveredCount');

if ($total === 0) {
    $fail('Infection generated no mutants, so nothing was tested.');
}

if ($escaped > 0 || $uncovered > 0) {
    $fail("{$escaped} escaped and {$uncovered} uncovered of {$total} mutants. See build/infection.log.");
}

\fwrite(STDOUT, "mutation-gate: {$total} mutants, 0 escaped, 0 uncovered.\n");
