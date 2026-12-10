<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Tooling;

use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use JoelButcher\Billing\Core\Shared\IdentifierNames;
use JoelButcher\Billing\Infra\Shared\AggregateRootNames;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Dict;
use Psl\File;
use Psl\Filesystem;
use Psl\Iter;
use Psl\Str;
use Psl\Type;
use Psl\Vec;
use ReflectionProperty;
use RuntimeException;

/**
 * Runs `tools/check-stored-names.php`, so the rule that no stored name disappears cannot be weakened
 * without a failing test.
 *
 * The script reads names by parsing source text, so it can judge a pull request without running
 * the pull request's code. The first test pins that parser to the names the code really registers;
 * the rest run the check on a throwaway repository seeded with this checkout's own name files.
 *
 * The script is a gate, not package code, so these tests cover nothing.
 */
#[CoversNothing]
final class CheckStoredNamesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    private ?ThrowawayRepository $repository = null;

    protected function tearDown(): void
    {
        $this->repository?->remove();
    }

    #[Test]
    public function theParserReadsEveryNameTheCodeRegisters(): void
    {
        $process = \proc_open(
            [\PHP_BINARY, self::ROOT . '/tools/check-stored-names.php', '--list'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::ROOT,
        );

        if (!\is_resource($process)) {
            throw new RuntimeException('Could not run the checker.');
        }

        $listed = \stream_get_contents($pipes[1]);
        $errors = \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        self::assertSame(0, \proc_close($process), (string) $errors);
        self::assertSame(self::registeredNames(), \json_decode((string) $listed, true, 512, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function aHeadThatKeepsEveryNamePasses(): void
    {
        $this->seed();
        $this->repository()->write('src/Core/Ordering/Order.php', '<?php // unrelated change');
        $this->repository()->commit('unrelated');

        [$exit, $output] = $this->repository()->tool('check-stored-names.php', 'main');

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('stored names, none removed.', $output);
    }

    #[Test]
    public function addingNamesPasses(): void
    {
        $this->seed();
        $this->edit(
            'src/Core/Ordering/OrderingEventNames.php',
            "OrderCompleted::class => 'billing.order.completed',",
            "OrderCompleted::class => 'billing.order.completed',\n        'Acme\\\\Archived' => 'billing.order.archived',",
        );
        $this->repository()->write(
            'src/Core/Process/ArchiveProcess.php',
            "<?php\nProcessType::fromString('order_archival');\n",
        );
        $this->repository()->commit('additions');

        [$exit, $output] = $this->repository()->tool('check-stored-names.php', 'main', 'head');

        self::assertSame(0, $exit, $output);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function removals(): iterable
    {
        yield 'an event name renamed' => [
            'src/Core/Ordering/OrderingEventNames.php',
            "'billing.order.placed'",
            "'billing.order.submitted'",
            'event names: billing.order.placed',
        ];
        yield 'an id type name renamed' => [
            'src/Core/Shared/IdentifierNames.php',
            "'billing.order_id'",
            "'billing.order_ref'",
            'aggregate-root id type names: billing.order_id',
        ];
        yield 'an aggregate type name renamed' => [
            'src/Infra/Shared/AggregateRootNames.php',
            "'billing.refund'",
            "'billing.refund_request'",
            'aggregate type names: billing.refund',
        ];
        yield 'a transaction-type wire name renamed' => [
            'src/Contracts/Ledger/TransactionTypes/Charge.php',
            "return 'charge';",
            "return 'sale';",
            'transaction-type wire names: charge',
        ];
        yield 'a transaction type dropped from the registry' => [
            'src/Core/Ledger/TransactionTypeNames.php',
            "            new WriteOff(),\n",
            '',
            'transaction-type wire names: write_off',
        ];
        yield 'a retired wire name un-retired' => [
            'src/Core/Ledger/TransactionTypeNames.php',
            "        'clawback',\n",
            '',
            'retired transaction-type wire names: clawback',
        ];
        yield 'a process type renamed' => [
            'src/Core/Process/RefundProcess.php',
            "ProcessType::fromString('refund_coordination')",
            "ProcessType::fromString('refund')",
            'process types: refund_coordination',
        ];
    }

    #[Test]
    #[DataProvider('removals')]
    public function removingAStoredNameFails(string $file, string $search, string $replace, string $expected): void
    {
        $this->seed();
        $this->edit($file, $search, $replace);
        $this->repository()->commit('a rename');

        [$exit, $output] = $this->repository()->tool('check-stored-names.php', 'main');

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('removes names that stored data already carries', $output);
        self::assertStringContainsString($expected, $output);
    }

    #[Test]
    public function deletingANameFileFails(): void
    {
        $this->seed();
        $this->repository()->delete('src/Core/Settlement/SettlementEventNames.php');
        $this->repository()->commit('dropped a context');

        [$exit, $output] = $this->repository()->tool('check-stored-names.php', 'main');

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('event names: billing.settlement.report_ingested', $output);
    }

    #[Test]
    public function aHeadTheParserCannotReadFails(): void
    {
        $this->seed();
        $this->repository()->delete('src/Core/Shared/IdentifierNames.php');
        $this->repository()->commit('moved the id names');

        [$exit, $output] = $this->repository()->tool('check-stored-names.php', 'main');

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('src/Core/Shared/IdentifierNames.php is missing.', $output);
    }

    #[Test]
    public function aBaseWithNoNamesOfAKindFails(): void
    {
        $this->repository = ThrowawayRepository::create();
        $this->seedFrom(self::nameFiles());
        $this->edit('src/Core/Process/RefundProcess.php', "ProcessType::fromString('refund_coordination')", '');

        foreach (self::glob('src/Core/Process/*Process.php') as $file) {
            $this->repository()->write($file, '<?php');
        }

        $this->repository()->commit('base');

        [$exit, $output] = $this->repository()->tool('check-stored-names.php', 'main');

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString('found no process types in main', $output);
    }

    #[Test]
    public function aMissingBaseIsAUsageError(): void
    {
        $this->repository = ThrowawayRepository::create();

        [$exit, $output] = $this->repository->tool('check-stored-names.php');

        self::assertSame(2, $exit);
        self::assertStringContainsString('usage:', $output);
    }

    /**
     * What the code registers at runtime, in the shape `--list` prints.
     *
     * @return array<string, list<string>>
     */
    private static function registeredNames(): array
    {
        $identifiers = Vec\values(IdentifierNames::MAP);
        $aggregates = Vec\values(AggregateRootNames::MAP);
        $events = Vec\filter(
            BillingClassNames::map(),
            static fn(string $name): bool => !Iter\contains($identifiers, $name) && !Iter\contains($aggregates, $name),
        );

        // Other tests register consumer types, which carry the reserved prefix; the core ships none.
        $registered = Type\dict(Type\string(), Type\mixed())->coerce(
            new ReflectionProperty(TransactionTypeNames::class, 'types')->getValue(TransactionTypeNames::default()),
        );
        $wireNames = Vec\filter(
            Vec\keys($registered),
            static fn(string $name): bool => !Str\starts_with($name, TransactionTypeNames::RESERVED_PREFIX),
        );

        $processTypes = [];

        foreach (self::glob('src/Core/Process/*.php') as $file) {
            $class = 'JoelButcher\\Billing\\Core\\Process\\' . Str\strip_suffix(Filesystem\get_basename($file), '.php');

            if (\is_subclass_of($class, ProcessManager::class)) {
                $processTypes[] = $class::type()->toString();
            }
        }

        return Dict\map(
            [
                'event names' => $events,
                'aggregate-root id type names' => $identifiers,
                'aggregate type names' => $aggregates,
                'transaction-type wire names' => $wireNames,
                'retired transaction-type wire names' => TransactionTypeNames::RETIRED,
                'process types' => $processTypes,
            ],
            static fn(array $names): array => Vec\sort(Vec\unique($names)),
        );
    }

    /**
     * @return list<string> the files the parser reads, relative to the checkout
     */
    private static function nameFiles(): array
    {
        return [
            ...self::glob('src/Core/*/*EventNames.php'),
            'src/Core/Shared/IdentifierNames.php',
            'src/Infra/Shared/AggregateRootNames.php',
            'src/Core/Ledger/TransactionTypeNames.php',
            ...self::glob('src/Contracts/Ledger/TransactionTypes/*.php'),
            ...self::glob('src/Core/Process/*Process.php'),
        ];
    }

    /**
     * @return list<non-empty-string> the matching files, relative to the checkout
     */
    private static function glob(string $pattern): array
    {
        return Vec\map(
            \glob(self::ROOT . "/{$pattern}") ?: [],
            static fn(string $file): string => Type\non_empty_string()->coerce(Str\Byte\strip_prefix(
                $file,
                self::ROOT . '/',
            )),
        );
    }

    /**
     * Commits this checkout's name files as `main`, and starts a `head` branch from it.
     */
    private function seed(): void
    {
        $this->repository = ThrowawayRepository::create();
        $this->seedFrom(self::nameFiles());
        $this->repository->commit('base');
        $this->repository->git('switch', '--quiet', '-c', 'head');
    }

    /**
     * @param list<string> $files
     */
    private function seedFrom(array $files): void
    {
        foreach ($files as $file) {
            $this->repository()->write($file, File\read(self::ROOT . "/{$file}"));
        }
    }

    private function edit(string $file, string $search, string $replace): void
    {
        $path = "{$this->repository()->path}/{$file}";
        $contents = File\read($path);

        self::assertStringContainsString($search, $contents, "{$file} no longer contains what this test edits.");

        File\write($path, Str\replace($contents, $search, $replace), File\WriteMode::Truncate);
    }

    private function repository(): ThrowawayRepository
    {
        return $this->repository ?? throw new RuntimeException('No repository yet.');
    }
}
