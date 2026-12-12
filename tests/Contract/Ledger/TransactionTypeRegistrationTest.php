<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger;

use JoelButcher\Billing\Contracts\Ledger\RecordsSupply;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Filesystem;
use Psl\Str;
use Psl\Type;
use Psl\Vec;

/**
 * Every transaction type the core ships is registered and has a pinned wire name.
 *
 * A transaction type is a class, so shipping one takes two steps beyond writing
 * it that nothing else forces: registering it in
 * {@see TransactionTypeNames::default()}, and pinning its wire name in
 * {@see TransactionTypeWireNamesTest}. This test finds every type the core ships
 * by reading the directory they live in, so a new type that skips either step
 * fails here rather than on the first replay of a stream that holds it.
 */
#[CoversNothing]
final class TransactionTypeRegistrationTest extends TestCase
{
    private const string TYPES_NAMESPACE = 'JoelButcher\\Billing\\Contracts\\Ledger\\TransactionTypes\\';

    /**
     * @return iterable<class-string<TransactionType>, array{class-string<TransactionType>}>
     */
    public static function shippedTypes(): iterable
    {
        $directory = __DIR__ . '/../../../src/Contracts/Ledger/TransactionTypes';

        foreach (Filesystem\read_directory($directory) as $file) {
            $class = Type\class_string(TransactionType::class)
                ->coerce(self::TYPES_NAMESPACE . Str\strip_suffix(Filesystem\get_basename($file), '.php'));

            yield $class => [$class];
        }
    }

    /**
     * Guards the directory scan itself: a moved directory or a renamed namespace
     * would otherwise yield nothing, and every test below would pass vacuously.
     */
    #[Test]
    public function theScanFindsEveryPinnedType(): void
    {
        self::assertSame(Vec\sort(Vec\keys(self::pinnedClasses())), Vec\sort(Vec\keys([...self::shippedTypes()])));
    }

    /**
     * @param class-string<TransactionType> $class
     */
    #[Test]
    #[DataProvider('shippedTypes')]
    public function everyShippedTypeIsRegisteredForReplay(string $class): void
    {
        $type = new $class();

        self::assertSame($type->wireName(), TransactionTypeNames::default()->wireNameOf($type));
    }

    /**
     * @param class-string<TransactionType> $class
     */
    #[Test]
    #[DataProvider('shippedTypes')]
    public function everyShippedTypeHasItsWireNamePinned(string $class): void
    {
        self::assertArrayHasKey($class, self::pinnedClasses());
        self::assertSame(self::pinnedClasses()[$class], new $class()->wireName());
    }

    /**
     * Which shipped types may carry tax for the ledger to relieve. Joining this
     * list starts debiting `tax_liability:{code}`, so it is an accounting
     * decision made here on purpose, not an interface that slipped onto a class.
     * `write_off` and `goodwill_credit` are absent by design: a bad debt or a
     * goodwill gesture does not reduce the supply, so its tax stays owed.
     */
    #[Test]
    public function onlyTheTypesThatUndoASupplyMayCarryItsTax(): void
    {
        $reversing = [];

        foreach (self::shippedTypes() as [$class]) {
            $type = new $class();

            if ($type instanceof ReversesSupply) {
                $reversing[] = $type->wireName();
            }
        }

        self::assertSame(
            ['credit_note', 'price_reduction', 'refund', 'refund_to_balance', 'refund_to_lender'],
            Vec\sort($reversing),
        );
    }

    /**
     * Which shipped types may carry the tax they raise. Joining this list starts
     * crediting `tax_liability:{code}`, so it is an accounting decision made here
     * on purpose.
     */
    #[Test]
    public function onlyTheTypesThatAddToASupplyMayRaiseItsTax(): void
    {
        $recording = [];

        foreach (self::shippedTypes() as [$class]) {
            $type = new $class();

            if ($type instanceof RecordsSupply) {
                $recording[] = $type->wireName();
            }
        }

        self::assertEqualsCanonicalizing(['additional_charge', 'refund_reversal'], $recording);
    }

    /**
     * @return array<class-string<TransactionType>, string> the pinned wire name of each pinned class
     */
    private static function pinnedClasses(): array
    {
        $pinned = [];

        foreach (TransactionTypeWireNamesTest::pinnedWireNames() as [$wireName, $type]) {
            $pinned[$type::class] = $wireName;
        }

        return $pinned;
    }
}
