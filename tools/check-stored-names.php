<?php

declare(strict_types=1);

/**
 * Fails when a change removes a stored name.
 *
 * Event names, aggregate-root id type names, aggregate type names, transaction-type wire names and
 * `ProcessType` values are written into consumers' event stores and saga tables. A name that
 * disappears leaves every stored message or saga row that carries it unreadable, and a rename does
 * the same while every current test still passes, because the code and its test change together.
 * Adding a name is always allowed.
 *
 * Usage, from the root of a git checkout that has both commits:
 *
 *     php tools/check-stored-names.php <base> [<head>]   compare head (default HEAD) with its merge base with <base>
 *     php tools/check-stored-names.php --list [<ref>]    print the names in <ref>, or in the working tree, as JSON
 *
 * The names are read by parsing the source as text, never by loading it, so CI can run the base
 * branch's copy of this script against a pull request's head without executing any of the head's
 * code. `tests/Tooling/CheckStoredNamesTest.php` pins the parser to the names the code really
 * registers, so the two cannot drift apart unnoticed.
 *
 * Where each kind of name is read from:
 *
 * - events: the `=> 'name'` entries of every `src/**\/*EventNames.php`;
 * - id types: `src/Core/Shared/IdentifierNames.php`;
 * - aggregate types: `src/Infra/Shared/AggregateRootNames.php`;
 * - transaction types: each `new Type()` in `TransactionTypeNames::default()`, resolved through the
 *   file's `use` lines to the class, whose `wireName()` returns the name;
 * - retired transaction types: `TransactionTypeNames::RETIRED`;
 * - process types: every `ProcessType::fromString('name')` or `new ProcessType('name')` under `src/`.
 *
 * Exit codes: 0 pass, 1 a name was removed, 2 bad usage, git failed or the source could not be parsed.
 */

const IDENTIFIER_NAMES = 'src/Core/Shared/IdentifierNames.php';
const AGGREGATE_ROOT_NAMES = 'src/Infra/Shared/AggregateRootNames.php';
const TRANSACTION_TYPE_NAMES = 'src/Core/Ledger/TransactionTypeNames.php';
const NAMESPACE_PREFIX = 'JoelButcher\\Billing\\';

/**
 * Thrown when the source cannot be read or parsed: the check cannot vouch for anything then.
 */
final class UnreadableSource extends RuntimeException {}

/**
 * Reads files from a commit, or from the working tree when no commit is given.
 */
final readonly class Source
{
    public function __construct(
        public ?string $ref,
    ) {}

    /**
     * @return list<string>
     */
    public function files(): array
    {
        $listing = $this->ref === null
            ? git(['ls-files', '--cached', '--others', '--exclude-standard', '--', 'src'])
            : git(['ls-tree', '-r', '--name-only', $this->ref, '--', 'src']);

        return \array_values(\array_filter(\explode("\n", $listing), static fn(string $file): bool => $file !== ''));
    }

    /**
     * @return list<string> the lines under `src/` that match the extended regular expression
     */
    public function grep(string $pattern): array
    {
        $arguments = $this->ref === null
            ? ['grep', '-h', '--untracked', '-E', $pattern, '--', 'src']
            : ['grep', '-h', '-E', $pattern, $this->ref, '--', 'src'];

        // git grep exits 1 when nothing matches.
        return \array_values(\array_filter(\explode("\n", git($arguments, 1)), static fn(string $line): bool => $line !== ''));
    }

    public function read(string $file): ?string
    {
        if ($this->ref === null) {
            $contents = @\file_get_contents($file);

            return $contents === false ? null : $contents;
        }

        try {
            return git(['show', "{$this->ref}:{$file}"]);
        } catch (UnreadableSource) {
            return null;
        }
    }
}

/**
 * @param list<string> $arguments
 */
function git(array $arguments, int ...$alsoSucceeds): string
{
    $process = \proc_open(['git', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (!\is_resource($process)) {
        throw new UnreadableSource('could not run git.');
    }

    $output = (string) \stream_get_contents($pipes[1]);
    $errors = \trim((string) \stream_get_contents($pipes[2]));
    \fclose($pipes[1]);
    \fclose($pipes[2]);

    $exit = \proc_close($process);

    if ($exit !== 0 && !\in_array($exit, $alsoSucceeds, true)) {
        throw new UnreadableSource('git ' . \implode(' ', $arguments) . " failed: {$errors}");
    }

    return $output;
}

/**
 * @return list<string> every single-quoted string that follows a `=>` in the source
 */
function mappedNames(string $source): array
{
    \preg_match_all("/=>\\s*'([^']+)'/", $source, $matches);

    return $matches[1];
}

/**
 * @return array<string, list<string>> each kind of stored name, sorted
 */
function storedNames(Source $source): array
{
    $files = $source->files();
    $required = static fn(string $file): string => $source->read($file) ?? throw new UnreadableSource("{$file} is missing.");

    $events = [];
    $processTypes = [];

    foreach ($files as $file) {
        if (\str_ends_with($file, 'EventNames.php')) {
            $events = [...$events, ...mappedNames($required($file))];
        }
    }

    foreach ($source->grep('ProcessType(::fromString)?\\(') as $line) {
        \preg_match_all("/(?:ProcessType::fromString|new\\s+ProcessType)\\(\\s*'([^']+)'\\s*\\)/", $line, $matches);
        $processTypes = [...$processTypes, ...$matches[1]];
    }

    $names = [
        'event names' => $events,
        'aggregate-root id type names' => mappedNames($required(IDENTIFIER_NAMES)),
        'aggregate type names' => mappedNames($required(AGGREGATE_ROOT_NAMES)),
        ...transactionTypeNames($source, $required(TRANSACTION_TYPE_NAMES)),
        'process types' => $processTypes,
    ];

    foreach ($names as $kind => $list) {
        $list = \array_values(\array_unique($list));
        \sort($list);
        $names[$kind] = $list;
    }

    return $names;
}

/**
 * @return array{'transaction-type wire names': list<string>, 'retired transaction-type wire names': list<string>}
 */
function transactionTypeNames(Source $source, string $registry): array
{
    if (!\preg_match('/RETIRED\s*=\s*\[(.*?)\];/s', $registry, $retired)) {
        throw new UnreadableSource(TRANSACTION_TYPE_NAMES . ' has no RETIRED list.');
    }

    if (!\preg_match('/function\s+default\s*\(\s*\)[^{]*\{(.*?)\n    \}/s', $registry, $default)) {
        throw new UnreadableSource(TRANSACTION_TYPE_NAMES . ' has no default() registry.');
    }

    \preg_match_all("/'([^']+)'/", $retired[1], $retiredNames);
    \preg_match_all('/^use\s+([\w\\\\]+?)(?:\s+as\s+(\w+))?;/m', $registry, $uses, PREG_SET_ORDER);
    \preg_match_all('/new\s+(\w+)\s*\(\s*\)/', $default[1], $types);

    $imports = [];

    foreach ($uses as $use) {
        $alias = $use[2] ?? '';
        $imports[$alias !== '' ? $alias : \substr((string) \strrchr('\\' . $use[1], '\\'), 1)] = $use[1];
    }

    $wireNames = [];

    foreach ($types[1] as $type) {
        $class = $imports[$type] ?? throw new UnreadableSource("default() registers {$type}, which no use line imports.");
        $file = 'src/' . \str_replace('\\', '/', \substr($class, \strlen(NAMESPACE_PREFIX))) . '.php';
        $code = $source->read($file) ?? throw new UnreadableSource("{$file}, registered by default(), is missing.");

        if (!\preg_match("/function\\s+wireName\\s*\\(\\s*\\)\\s*:\\s*string\\s*\\{\\s*return\\s+'([^']+)'\\s*;/", $code, $wireName)) {
            throw new UnreadableSource("{$file} has no wireName() returning a literal name.");
        }

        $wireNames[] = $wireName[1];
    }

    return [
        'transaction-type wire names' => $wireNames,
        'retired transaction-type wire names' => $retiredNames[1],
    ];
}

$usage = static function (): never {
    \fwrite(STDERR, "stored-names: usage: check-stored-names.php <base> [<head>] | --list [<ref>]\n");
    exit(2);
};

$first = $argv[1] ?? '';

try {
    if ($first === '--list') {
        $ref = $argv[2] ?? null;
        \fwrite(STDOUT, \json_encode(storedNames(new Source($ref)), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        exit(0);
    }

    if ($first === '') {
        $usage();
    }

    $head = $argv[2] ?? 'HEAD';
    $mergeBase = \trim(git(['merge-base', $first, $head]));
    $before = storedNames(new Source($mergeBase));

    foreach ($before as $kind => $names) {
        if ($names === []) {
            throw new UnreadableSource("found no {$kind} in {$first}, so the parser no longer matches the code.");
        }
    }

    $after = storedNames(new Source($head));
} catch (UnreadableSource $exception) {
    \fwrite(STDERR, "stored-names: {$exception->getMessage()}\n");
    exit(2);
}

$removed = [];

foreach ($before as $kind => $names) {
    foreach (\array_diff($names, $after[$kind]) as $name) {
        $removed[] = "  {$kind}: {$name}";
    }
}

if ($removed !== []) {
    \fwrite(STDERR, \implode("\n", [
        'stored-names: this change removes names that stored data already carries:',
        ...$removed,
        'Stored names never change (docs/stability.md). Keep the name, and add a new event or type instead.',
        '',
    ]));
    exit(1);
}

$total = \array_sum(\array_map(\count(...), $after));
\fwrite(STDOUT, "stored-names: {$total} stored names, none removed.\n");
